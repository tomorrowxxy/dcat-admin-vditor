<?php

namespace Ugeek\DcatAdminVditor\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * 外链图片与 Base64 图片安全抓取工具。
 * 提供生产级 SSRF 与 DoS 防护：
 * - 拒绝控制字符/反斜杠/用户信息，按 RFC 规则重构规范化 URL，消除 parse_url 与 libcurl 解析差异；
 * - 显式禁用 cURL 环境变量代理（CURLOPT_PROXY => '' / CURLOPT_NOPROXY => '*'），防止代理绕过 IP 绑定；
 * - 基于 inet_pton() 二进制前缀拦截全部 IPv4/IPv6 私有、回环、链路本地、云元数据、CGNAT、6to4、Teredo、NAT64 与映射地址；
 * - IPv4 优先并通过 CURLOPT_RESOLVE 绑定已校验公网 IP 列表防 DNS Rebinding，同时兼容 IPv6 字面量；
 * - 禁用自动跟随重定向，手工逐跳校验目标主机/IP（最多 3 跳），累计总超时预算并启用低速超时；
 * - 流式直写临时文件并硬限字节数，杜绝内存放大 OOM DoS。
 */
class RemoteImageFetcher
{
    /**
     * 默认总超时预算（秒）。
     */
    const DEFAULT_TIMEOUT = 15;

    /**
     * 最大重定向跳转次数。
     */
    const MAX_REDIRECTS = 3;

    /**
     * IPv4 禁止访问的 CIDR 列表（二进制前缀校验，不依赖不同 PHP 版本的 filter_var 差异）。
     *
     * @var array<int, array{0: string, 1: int}>
     */
    const BLOCKED_IPV4_CIDRS = [
        ['0.0.0.0', 8],          // Current network
        ['10.0.0.0', 8],         // Private RFC 1918
        ['100.64.0.0', 10],      // CGNAT RFC 6598
        ['127.0.0.0', 8],        // Loopback
        ['169.254.0.0', 16],     // Link-local / Cloud metadata
        ['172.16.0.0', 12],      // Private RFC 1918
        ['192.0.0.0', 24],       // IETF protocol assignments
        ['192.0.2.0', 24],       // TEST-NET-1
        ['192.168.0.0', 16],     // Private RFC 1918
        ['198.18.0.0', 15],      // Benchmarking
        ['198.51.100.0', 24],    // TEST-NET-2
        ['203.0.113.0', 24],     // TEST-NET-3
        ['224.0.0.0', 4],        // Multicast
        ['240.0.0.0', 4],        // Reserved / Broadcast
    ];

    /**
     * IPv6 禁止访问的 CIDR 列表（覆盖回环、未指定、链路本地、唯一本地、站点本地、多播、NAT64、6to4、Teredo、文档/保留段等）。
     *
     * @var array<int, array{0: string, 1: int}>
     */
    const BLOCKED_IPV6_CIDRS = [
        ['::', 96],              // Unspecified, loopback (::1), IPv4-compatible
        ['::ffff:0:0', 96],      // IPv4-mapped IPv6
        ['::ffff:0:0:0', 96],    // IPv4-translated IPv6
        ['64:ff9b::', 96],       // NAT64 well-known prefix
        ['64:ff9b:1::', 48],     // NAT64 local-use prefix
        ['100::', 64],           // Discard-Only
        ['2001::', 32],          // Teredo tunneling
        ['2001:10::', 28],       // ORCHID
        ['2001:20::', 28],       // ORCHIDv2
        ['2001:db8::', 32],      // Documentation
        ['2002::', 16],          // 6to4 tunneling (can embed private IPv4)
        ['fc00::', 7],           // Unique local (ULA)
        ['fe80::', 10],          // Link-local
        ['fec0::', 10],          // Deprecated site-local
        ['ff00::', 8],           // Multicast
    ];

    /**
     * 判断目标 URL 是否与当前存储 Disk 的 URL 同源（严格比对 scheme、规范化 host 与默认端口，拒绝含危险字符或 userinfo 的 URL）。
     *
     * @param  string  $url
     * @param  string  $diskUrl
     * @return bool
     */
    public static function isSameHostAsDisk(string $url, string $diskUrl): bool
    {
        $url = trim($url);
        $diskUrl = trim($diskUrl);
        if ($url === '' || $diskUrl === '') {
            return false;
        }

        // 拒绝包含 HTML/引号/空白/反斜杠/控制字符的 URL，防止直返给前端触发 DOM XSS
        if (preg_match('/[\x00-\x20\x7F<>"\'\\\\]/', $url)) {
            return false;
        }

        $parsedUrl = @parse_url($url);
        $parsedDisk = @parse_url($diskUrl);

        if (
            ! is_array($parsedUrl)
            || ! is_array($parsedDisk)
            || empty($parsedUrl['scheme'])
            || empty($parsedDisk['scheme'])
            || empty($parsedUrl['host'])
            || empty($parsedDisk['host'])
            || isset($parsedUrl['user'])
            || isset($parsedUrl['pass'])
        ) {
            return false;
        }

        $urlScheme = strtolower((string) $parsedUrl['scheme']);
        $diskScheme = strtolower((string) $parsedDisk['scheme']);
        if (! in_array($urlScheme, ['http', 'https'], true) || $urlScheme !== $diskScheme) {
            return false;
        }

        $urlHost = rtrim(strtolower((string) $parsedUrl['host']), '.');
        $diskHost = rtrim(strtolower((string) $parsedDisk['host']), '.');
        if ($urlHost === '' || $urlHost !== $diskHost) {
            return false;
        }

        $defaultPort = $urlScheme === 'https' ? 443 : 80;
        $urlPort = isset($parsedUrl['port']) ? (int) $parsedUrl['port'] : $defaultPort;
        $diskPort = isset($parsedDisk['port']) ? (int) $parsedDisk['port'] : $defaultPort;

        return $urlPort === $diskPort;
    }

    /**
     * 解码 data:image/...;base64,... 并直接写入临时文件，避免全量正则捕获导致内存放大 DoS。
     *
     * @param  string  $dataUri
     * @param  int  $maxBytes
     * @return array{tmp_path: string, mime: string}
     */
    public static function decodeBase64ToTempFile(string $dataUri, int $maxBytes): array
    {
        // 先检查总字符串长度上限（放宽少量前缀和换行开销），阻断超大载荷消耗内存
        $maxEncodedLen = (int) ceil($maxBytes * 4 / 3) + 1024;
        if (strlen($dataUri) > $maxEncodedLen) {
            $maxMb = round($maxBytes / 1024 / 1024, 2);
            throw new InvalidArgumentException("Image exceeds maximum allowed size ({$maxMb}MB).");
        }

        $trimmed = trim($dataUri);
        $markerPos = stripos($trimmed, ';base64,');
        if ($markerPos === false || stripos($trimmed, 'data:') !== 0) {
            throw new InvalidArgumentException('Invalid Base64 image data URI.');
        }

        $mime = strtolower(substr($trimmed, 5, $markerPos - 5));
        if (! preg_match('/^image\/[a-z0-9.+-]+\z/', $mime)) {
            throw new InvalidArgumentException('Invalid Base64 image MIME type.');
        }

        $rawBase64 = str_replace(["\r", "\n", ' ', "\t"], '', substr($trimmed, $markerPos + 8));
        if ($rawBase64 === '') {
            throw new InvalidArgumentException('Base64 image data is empty.');
        }

        $estimatedBytes = (int) floor(strlen($rawBase64) * 3 / 4);
        if ($estimatedBytes > $maxBytes + 4) {
            $maxMb = round($maxBytes / 1024 / 1024, 2);
            throw new InvalidArgumentException("Image exceeds maximum allowed size ({$maxMb}MB).");
        }

        $decoded = base64_decode($rawBase64, true);
        if ($decoded === false || $decoded === '') {
            throw new InvalidArgumentException('Failed to decode Base64 image data.');
        }

        if (strlen($decoded) > $maxBytes) {
            $maxMb = round($maxBytes / 1024 / 1024, 2);
            throw new InvalidArgumentException("Image exceeds maximum allowed size ({$maxMb}MB).");
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'vditor_b64_');
        if ($tmpPath === false || @file_put_contents($tmpPath, $decoded) === false) {
            if (is_string($tmpPath) && is_file($tmpPath)) {
                @unlink($tmpPath);
            }
            throw new RuntimeException('Failed to write decoded image to temporary file.');
        }

        return [
            'tmp_path' => $tmpPath,
            'mime'     => $mime,
        ];
    }

    /**
     * 兼容旧测试签名：解码 Base64 返回字节数组（内部先执行低内存上限校验）。
     *
     * @param  string  $dataUri
     * @param  int  $maxBytes
     * @return array{bytes: string, mime: string}
     */
    public static function decodeBase64Image(string $dataUri, int $maxBytes): array
    {
        $res = self::decodeBase64ToTempFile($dataUri, $maxBytes);
        try {
            $bytes = (string) file_get_contents($res['tmp_path']);

            return [
                'bytes' => $bytes,
                'mime'  => $res['mime'],
            ];
        } finally {
            if (is_file($res['tmp_path'])) {
                @unlink($res['tmp_path']);
            }
        }
    }

    /**
     * 严格校验 IP 是否为公网单播地址（纯二进制 CIDR 匹配，兼容 PHP 7.4~8.5 全部版本）。
     *
     * @param  string  $ip
     * @return bool
     */
    public static function validatePublicIp(string $ip): bool
    {
        $ip = trim($ip, " \t\n\r\0\x0B[]");
        if ($ip === '') {
            return false;
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        $len = strlen($packed);
        if ($len === 4) {
            foreach (self::BLOCKED_IPV4_CIDRS as [$network, $prefixLen]) {
                if (self::ipInCidr($packed, $network, $prefixLen)) {
                    return false;
                }
            }

            return true;
        }

        if ($len === 16) {
            foreach (self::BLOCKED_IPV6_CIDRS as [$network, $prefixLen]) {
                if (self::ipInCidr($packed, $network, $prefixLen)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * 二进制前缀 CIDR 匹配。
     *
     * @param  string  $packedIp
     * @param  string  $networkIp
     * @param  int  $prefixLen
     * @return bool
     */
    protected static function ipInCidr(string $packedIp, string $networkIp, int $prefixLen): bool
    {
        $packedNet = @inet_pton($networkIp);
        if ($packedNet === false || strlen($packedNet) !== strlen($packedIp)) {
            return false;
        }

        $fullBytes = intdiv($prefixLen, 8);
        $remainingBits = $prefixLen % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNet, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNet[$fullBytes]) & $mask);
    }

    /**
     * 解析域名并校验所有返回 IP 均为公网地址；返回按 IPv4 优先排序的安全 IP 列表。
     *
     * @param  string  $host
     * @param  callable|null  $dnsResolver
     * @return array{is_ip: bool, ips: string[]}
     */
    public static function resolveAndValidateHostIps(string $host, ?callable $dnsResolver = null): array
    {
        $host = rtrim(strtolower(trim($host, " \t\n\r\0\x0B[]")), '.');
        if (
            $host === ''
            || $host === 'localhost'
            || substr($host, -10) === '.localhost'
            || substr($host, -6) === '.local'
            || substr($host, -9) === '.internal'
        ) {
            throw new InvalidArgumentException('Remote host is not allowed.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! self::validatePublicIp($host)) {
                throw new InvalidArgumentException('Private or reserved IP addresses are not allowed.');
            }

            return ['is_ip' => true, 'ips' => [$host]];
        }

        // 严格限定 ASCII RFC 1123 域名字符，防止 Unicode/IDN/反斜杠/冒号造成解析器差异
        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host)) {
            throw new InvalidArgumentException('Remote host format is invalid.');
        }

        $rawIps = $dnsResolver !== null ? (array) $dnsResolver($host) : self::resolveDnsIps($host);
        if (empty($rawIps)) {
            throw new InvalidArgumentException('Failed to resolve remote image host.');
        }

        $ipv4 = [];
        $ipv6 = [];
        foreach ($rawIps as $ip) {
            if (! is_string($ip) || ! self::validatePublicIp($ip)) {
                throw new InvalidArgumentException('Remote host resolved to a private or reserved IP address.');
            }
            if (strpos($ip, ':') === false) {
                $ipv4[] = $ip;
            } else {
                $ipv6[] = $ip;
            }
        }

        // IPv4 优先，避免双栈 CDN 在无 IPv6 出口的服务器上连不通
        return [
            'is_ip' => false,
            'ips'   => array_values(array_unique(array_merge($ipv4, $ipv6))),
        ];
    }

    /**
     * 兼容辅助方法：解析并校验主机名，返回首选公网 IP（IPv4 优先）。
     *
     * @param  string  $host
     * @param  callable|null  $dnsResolver
     * @return string
     */
    public static function resolveAndValidateHost(string $host, ?callable $dnsResolver = null): string
    {
        $resolved = self::resolveAndValidateHostIps($host, $dnsResolver);

        return $resolved['ips'][0];
    }

    /**
     * 使用 ext-curl 安全流式下载外链图片至临时文件（防代理绕过、防 DNS Rebinding、防解析差异、逐跳防 SSRF、总超时预算）。
     *
     * @param  string  $url
     * @param  int  $maxBytes
     * @param  int  $timeout
     * @param  int  $maxRedirects
     * @param  callable|null  $dnsResolver
     * @return array{tmp_path: string, content_type: string, final_url: string}
     */
    public static function downloadToTempFile(
        string $url,
        int $maxBytes,
        int $timeout = self::DEFAULT_TIMEOUT,
        int $maxRedirects = self::MAX_REDIRECTS,
        ?callable $dnsResolver = null
    ): array {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('PHP curl extension is required to fetch remote images.');
        }

        $deadline = microtime(true) + max(1, $timeout);
        $currentUrl = trim($url);

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $remainingTimeout = (int) ceil($deadline - microtime(true));
            if ($remainingTimeout <= 0) {
                throw new InvalidArgumentException('Remote image request timed out.');
            }

            $normalized = self::parseAndNormalizeUrl($currentUrl);
            $resolved = self::resolveAndValidateHostIps($normalized['host'], $dnsResolver);

            $result = self::executeCurlHop(
                $normalized['url'],
                $normalized['host'],
                $normalized['port'],
                $resolved['is_ip'] ? [] : $resolved['ips'],
                $maxBytes,
                $remainingTimeout
            );

            if (in_array($result['status'], [301, 302, 303, 307, 308], true) && $result['location'] !== '') {
                if (is_file($result['tmp_path'])) {
                    @unlink($result['tmp_path']);
                }
                if ($hop >= $maxRedirects) {
                    throw new InvalidArgumentException('Too many redirects while fetching remote image.');
                }
                $currentUrl = self::resolveRedirectUrl($normalized['url'], $result['location']);
                continue;
            }

            if ($result['status'] < 200 || $result['status'] >= 300) {
                if (is_file($result['tmp_path'])) {
                    @unlink($result['tmp_path']);
                }
                throw new InvalidArgumentException("Failed to fetch remote image (HTTP {$result['status']}).");
            }

            if (! is_file($result['tmp_path']) || (int) filesize($result['tmp_path']) <= 0) {
                if (is_file($result['tmp_path'])) {
                    @unlink($result['tmp_path']);
                }
                throw new InvalidArgumentException('Remote image response is empty.');
            }

            return [
                'tmp_path'     => $result['tmp_path'],
                'content_type' => $result['content_type'],
                'final_url'    => $normalized['url'],
            ];
        }

        throw new InvalidArgumentException('Failed to fetch remote image.');
    }

    /**
     * 校验并规范化重组 HTTP(S) URL，彻底消除 PHP parse_url 与 libcurl 之间的 URL 解析差异。
     *
     * @param  string  $url
     * @return array{url: string, scheme: string, host: string, port: int}
     */
    public static function parseAndNormalizeUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\#]/', $url)) {
            throw new InvalidArgumentException('Invalid remote image URL.');
        }

        $parsed = @parse_url($url);
        if (! is_array($parsed)) {
            throw new InvalidArgumentException('Invalid remote image URL.');
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only http and https image URLs are allowed.');
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            throw new InvalidArgumentException('Credentials in remote image URL are not allowed.');
        }

        $rawHost = (string) ($parsed['host'] ?? '');
        $host = rtrim(strtolower(trim($rawHost, '[]')), '.');
        if ($host === '') {
            throw new InvalidArgumentException('Remote image URL host is missing.');
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = isset($parsed['port']) ? (int) $parsed['port'] : $defaultPort;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid port in remote image URL.');
        }

        $hostForUrl = strpos($host, ':') !== false ? '['.$host.']' : $host;
        $portPart = $port !== $defaultPort ? ':'.$port : '';
        $path = isset($parsed['path']) && $parsed['path'] !== '' ? (string) $parsed['path'] : '/';
        if ($path[0] !== '/') {
            $path = '/'.$path;
        }
        $queryPart = isset($parsed['query']) ? '?'.$parsed['query'] : '';

        return [
            'url'    => $scheme.'://'.$hostForUrl.$portPart.$path.$queryPart,
            'scheme' => $scheme,
            'host'   => $host,
            'port'   => $port,
        ];
    }

    /**
     * 执行单跳 cURL 请求，流式直写临时文件，禁用环境代理并绑定已校验公网 IP 列表。
     *
     * @param  string  $url
     * @param  string  $host
     * @param  int  $port
     * @param  string[]  $pinnedIps
     * @param  int  $maxBytes
     * @param  int  $timeout
     * @return array{status: int, tmp_path: string, location: string, content_type: string}
     */
    protected static function executeCurlHop(
        string $url,
        string $host,
        int $port,
        array $pinnedIps,
        int $maxBytes,
        int $timeout
    ): array {
        $tmpPath = tempnam(sys_get_temp_dir(), 'vditor_fetch_');
        if ($tmpPath === false) {
            throw new RuntimeException('Failed to create temporary file for remote image.');
        }

        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            @unlink($tmpPath);
            throw new RuntimeException('Failed to open temporary file for remote image.');
        }

        $ch = curl_init();
        if ($ch === false) {
            fclose($fp);
            @unlink($tmpPath);
            throw new RuntimeException('Failed to initialize cURL.');
        }

        $writtenBytes = 0;
        $sizeExceeded = false;
        $location = '';
        $contentType = '';

        $curlOptions = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY          => '',
            CURLOPT_NOPROXY        => '*',
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeout)),
            CURLOPT_LOW_SPEED_LIMIT => 1024,
            CURLOPT_LOW_SPEED_TIME => 5,
            CURLOPT_MAXFILESIZE    => $maxBytes,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; DcatAdminVditor/1.1)',
            CURLOPT_HTTPHEADER     => ['Accept: image/png,image/jpeg,image/gif,image/webp,image/bmp,image/*;q=0.8'],
            CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$location, &$contentType) {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $val = trim($parts[1]);
                    if ($name === 'location') {
                        $location = $val;
                    } elseif ($name === 'content-type') {
                        $contentType = $val;
                    }
                }

                return $len;
            },
            CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use ($fp, &$writtenBytes, &$sizeExceeded, $maxBytes) {
                $chunkLen = strlen($chunk);
                if ($writtenBytes + $chunkLen > $maxBytes) {
                    $sizeExceeded = true;

                    return 0;
                }
                $written = fwrite($fp, $chunk);
                if ($written === false) {
                    return 0;
                }
                $writtenBytes += $written;

                return $written;
            },
        ];

        // 兼容 libcurl 7.85+ 优先使用 CURLOPT_PROTOCOLS_STR，旧版回退 CURLOPT_PROTOCOLS
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $curlOptions[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $curlOptions[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
        } elseif (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        if (! empty($pinnedIps)) {
            $formattedIps = array_map(function (string $ip) {
                return strpos($ip, ':') !== false ? '['.$ip.']' : $ip;
            }, $pinnedIps);
            $curlOptions[CURLOPT_RESOLVE] = [$host.':'.$port.':'.implode(',', $formattedIps)];
        }

        curl_setopt_array($ch, $curlOptions);

        $ok = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        if (PHP_VERSION_ID < 80500) {
            curl_close($ch);
        }
        fclose($fp);

        if ($sizeExceeded) {
            @unlink($tmpPath);
            $maxMb = round($maxBytes / 1024 / 1024, 2);
            throw new InvalidArgumentException("Remote image exceeds maximum allowed size ({$maxMb}MB).");
        }

        if ($ok === false && $errno !== 0) {
            @unlink($tmpPath);
            throw new InvalidArgumentException('Failed to connect to remote image host.');
        }

        return [
            'status'       => $httpCode,
            'tmp_path'     => $tmpPath,
            'location'     => $location,
            'content_type' => $contentType,
        ];
    }

    /**
     * 按 RFC 3986 解析相对或绝对重定向 Location（正确处理末尾 / 目录与 ?query 重定向）。
     *
     * @param  string  $baseUrl
     * @param  string  $location
     * @return string
     */
    public static function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        $location = trim($location);
        if ($location === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $location)) {
            throw new InvalidArgumentException('Invalid redirect URL.');
        }

        // 剥离 fragment
        $hashPos = strpos($location, '#');
        if ($hashPos !== false) {
            $location = substr($location, 0, $hashPos);
        }

        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        // 拒绝非 http/https 协议（如 javascript:, file:, gopher:）
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $location)) {
            throw new InvalidArgumentException('Redirect to non-HTTP protocol is not allowed.');
        }

        $base = @parse_url($baseUrl);
        if (! is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            throw new InvalidArgumentException('Invalid redirect URL.');
        }

        if (strpos($location, '//') === 0) {
            return $base['scheme'].':'.$location;
        }

        $hostForUrl = strpos($base['host'], ':') !== false ? '['.trim($base['host'], '[]').']' : $base['host'];
        $origin = $base['scheme'].'://'.$hostForUrl.(isset($base['port']) ? ':'.$base['port'] : '');

        if ($location[0] === '/') {
            return $origin.$location;
        }

        $basePath = (string) ($base['path'] ?? '/');
        if ($location[0] === '?') {
            return $origin.($basePath !== '' ? $basePath : '/').$location;
        }

        // 保留末尾为 / 的目录路径，避免 dirname('/a/b/') 错误上移一层
        if (substr($basePath, -1) === '/') {
            $baseDir = rtrim($basePath, '/');
        } else {
            $baseDir = rtrim(dirname($basePath), '/');
        }

        return $origin.($baseDir !== '' ? $baseDir : '').'/'.$location;
    }

    /**
     * 解析主机名的全部 A / AAAA 记录。
     *
     * @param  string  $host
     * @return string[]
     */
    protected static function resolveDnsIps(string $host): array
    {
        $ips = [];

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (! empty($record['ip'])) {
                        $ips[] = $record['ip'];
                    } elseif (! empty($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        if (empty($ips)) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }

        return array_values(array_unique($ips));
    }
}
