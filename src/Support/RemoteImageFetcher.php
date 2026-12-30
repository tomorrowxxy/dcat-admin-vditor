<?php

namespace Ugeek\DcatAdminVditor\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * 外链图片与 Base64 图片安全抓取工具。
 * 提供严格的 SSRF 防护（IPv4/IPv6/IPv4-mapped IPv6 内网与保留段拦截、CURLOPT_RESOLVE 锁定公网 IP 防 DNS Rebinding、
 * 逐跳校验重定向、流式硬限响应体积与超时控制）。
 */
class RemoteImageFetcher
{
    /**
     * 默认超时时间（秒）。
     */
    const DEFAULT_TIMEOUT = 15;

    /**
     * 最大重定向跳转次数。
     */
    const MAX_REDIRECTS = 3;

    /**
     * 判断目标 URL 的 host（含端口）是否与当前存储 Disk 的 URL host 一致，一致时可直接跳过重复转存。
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

        $parsedUrl = @parse_url($url);
        $parsedDisk = @parse_url($diskUrl);

        if (
            ! is_array($parsedUrl)
            || ! is_array($parsedDisk)
            || empty($parsedUrl['host'])
            || empty($parsedDisk['host'])
        ) {
            return false;
        }

        if (strtolower((string) $parsedUrl['host']) !== strtolower((string) $parsedDisk['host'])) {
            return false;
        }

        $urlPort = $parsedUrl['port'] ?? null;
        $diskPort = $parsedDisk['port'] ?? null;

        return $urlPort === $diskPort;
    }

    /**
     * 解码 data:image/...;base64,... 数据并限制最大字节数。
     *
     * @param  string  $dataUri
     * @param  int  $maxBytes
     * @return array{bytes: string, mime: string}
     */
    public static function decodeBase64Image(string $dataUri, int $maxBytes): array
    {
        if (! preg_match('/^data:(image\/[a-z0-9.+-]+);base64,(.+)\z/is', trim($dataUri), $matches)) {
            throw new InvalidArgumentException('Invalid Base64 image data URI.');
        }

        $mime = strtolower($matches[1]);
        $rawBase64 = preg_replace('/\s+/', '', $matches[2]);
        if ($rawBase64 === '' || $rawBase64 === null) {
            throw new InvalidArgumentException('Base64 image data is empty.');
        }

        // 先基于 Base64 编码长度预估解码体积，避免超大字符串消耗内存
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

        return [
            'bytes' => $decoded,
            'mime'  => $mime,
        ];
    }

    /**
     * 严格校验 IP 是否为可安全访问的公网单播地址（拦截所有内网、回环、链路本地、CGNAT、云元数据与 IPv4-mapped IPv6）。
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

        // 处理 IPv4-mapped IPv6（::ffff:a.b.c.d），还原为 IPv4 再校验
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $mappedIpv4 = @inet_ntop(substr($packed, 12, 4));
            if ($mappedIpv4 === false) {
                return false;
            }

            return self::validatePublicIp($mappedIpv4);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // 额外拦截 CGNAT 100.64.0.0/10（部分 PHP/OS 的 NO_PRIV_RANGE 未涵盖）及多播地址 224.0.0.0/4
        if (strlen($packed) === 4) {
            $first = ord($packed[0]);
            $second = ord($packed[1]);
            if ($first === 100 && $second >= 64 && $second <= 127) {
                return false;
            }
            if ($first >= 224) {
                return false;
            }
        }

        // 额外拦截 IPv6 多播 ff00::/8、唯一本地 fc00::/7 与链路本地 fe80::/10
        if (strlen($packed) === 16) {
            $first = ord($packed[0]);
            $second = ord($packed[1]);
            if ($first === 0xff) {
                return false;
            }
            if (($first & 0xfe) === 0xfc) {
                return false;
            }
            if ($first === 0xfe && ($second & 0xc0) === 0x80) {
                return false;
            }
        }

        return true;
    }

    /**
     * 解析域名并校验所有返回 IP 均为公网地址，返回用于 CURLOPT_RESOLVE 锁定的首个安全 IP。
     *
     * @param  string  $host
     * @param  callable|null  $dnsResolver
     * @return string
     */
    public static function resolveAndValidateHost(string $host, ?callable $dnsResolver = null): string
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal') {
            throw new InvalidArgumentException('Remote host is not allowed.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! self::validatePublicIp($host)) {
                throw new InvalidArgumentException('Private or reserved IP addresses are not allowed.');
            }

            return $host;
        }

        $ips = $dnsResolver !== null ? (array) $dnsResolver($host) : self::resolveDnsIps($host);
        if (empty($ips)) {
            throw new InvalidArgumentException('Failed to resolve remote image host.');
        }

        foreach ($ips as $ip) {
            if (! is_string($ip) || ! self::validatePublicIp($ip)) {
                throw new InvalidArgumentException('Remote host resolved to a private or reserved IP address.');
            }
        }

        return (string) $ips[0];
    }

    /**
     * 使用 ext-curl 安全下载外链图片（锁定公网 IP 防 DNS Rebinding + 手工逐跳校验重定向 + 流式限制体积）。
     *
     * @param  string  $url
     * @param  int  $maxBytes
     * @param  int  $timeout
     * @param  int  $maxRedirects
     * @param  callable|null  $dnsResolver
     * @return array{bytes: string, content_type: string, final_url: string}
     */
    public static function download(
        string $url,
        int $maxBytes,
        int $timeout = self::DEFAULT_TIMEOUT,
        int $maxRedirects = self::MAX_REDIRECTS,
        ?callable $dnsResolver = null
    ): array {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('PHP curl extension is required to fetch remote images.');
        }

        $currentUrl = trim($url);
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $parsed = @parse_url($currentUrl);
            if (! is_array($parsed)) {
                throw new InvalidArgumentException('Invalid remote image URL.');
            }

            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            if (! in_array($scheme, ['http', 'https'], true)) {
                throw new InvalidArgumentException('Only http and https image URLs are allowed.');
            }

            $host = (string) ($parsed['host'] ?? '');
            if ($host === '') {
                throw new InvalidArgumentException('Remote image URL host is missing.');
            }

            if (isset($parsed['user']) || isset($parsed['pass'])) {
                throw new InvalidArgumentException('Credentials in remote image URL are not allowed.');
            }

            $port = isset($parsed['port']) ? (int) $parsed['port'] : ($scheme === 'https' ? 443 : 80);
            if ($port < 1 || $port > 65535) {
                throw new InvalidArgumentException('Invalid port in remote image URL.');
            }

            $pinnedIp = self::resolveAndValidateHost($host, $dnsResolver);
            $result = self::executeCurlHop($currentUrl, $host, $port, $pinnedIp, $maxBytes, $timeout);

            if (in_array($result['status'], [301, 302, 303, 307, 308], true) && $result['location'] !== '') {
                if ($hop >= $maxRedirects) {
                    throw new InvalidArgumentException('Too many redirects while fetching remote image.');
                }
                $currentUrl = self::resolveRedirectUrl($currentUrl, $result['location']);
                continue;
            }

            if ($result['status'] < 200 || $result['status'] >= 300) {
                throw new InvalidArgumentException("Failed to fetch remote image (HTTP {$result['status']}).");
            }

            if ($result['bytes'] === '') {
                throw new InvalidArgumentException('Remote image response is empty.');
            }

            return [
                'bytes'        => $result['bytes'],
                'content_type' => $result['content_type'],
                'final_url'    => $currentUrl,
            ];
        }

        throw new InvalidArgumentException('Failed to fetch remote image.');
    }

    /**
     * 执行单跳 cURL 请求，使用 CURLOPT_RESOLVE 绑定已校验公网 IP 并流式限制响应体大小。
     *
     * @param  string  $url
     * @param  string  $host
     * @param  int  $port
     * @param  string  $pinnedIp
     * @param  int  $maxBytes
     * @param  int  $timeout
     * @return array{status: int, bytes: string, location: string, content_type: string}
     */
    protected static function executeCurlHop(
        string $url,
        string $host,
        int $port,
        string $pinnedIp,
        int $maxBytes,
        int $timeout
    ): array {
        $ch = curl_init();
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        $buffer = '';
        $sizeExceeded = false;
        $location = '';
        $contentType = '';

        $formattedIp = strpos($pinnedIp, ':') !== false ? '['.$pinnedIp.']' : $pinnedIp;
        $resolveEntry = trim($host, '[]').':'.$port.':'.$formattedIp;

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeout)),
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE        => [$resolveEntry],
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; DcatAdminVditor/1.1)',
            CURLOPT_HTTPHEADER     => ['Accept: image/*,*/*;q=0.8'],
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
            CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$buffer, &$sizeExceeded, $maxBytes) {
                $chunkLen = strlen($chunk);
                if (strlen($buffer) + $chunkLen > $maxBytes) {
                    $sizeExceeded = true;

                    return 0;
                }
                $buffer .= $chunk;

                return $chunkLen;
            },
        ]);

        $ok = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        if (PHP_VERSION_ID < 80500) {
            curl_close($ch);
        }

        if ($sizeExceeded) {
            $maxMb = round($maxBytes / 1024 / 1024, 2);
            throw new InvalidArgumentException("Remote image exceeds maximum allowed size ({$maxMb}MB).");
        }

        if ($ok === false && $errno !== 0) {
            throw new InvalidArgumentException('Failed to connect to remote image host.');
        }

        return [
            'status'       => $httpCode,
            'bytes'        => $buffer,
            'location'     => $location,
            'content_type' => $contentType,
        ];
    }

    /**
     * 解析相对或绝对重定向 Location。
     *
     * @param  string  $baseUrl
     * @param  string  $location
     * @return string
     */
    public static function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        $location = trim($location);
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $base = @parse_url($baseUrl);
        if (! is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            throw new InvalidArgumentException('Invalid redirect URL.');
        }

        if (strpos($location, '//') === 0) {
            return $base['scheme'].':'.$location;
        }

        $origin = $base['scheme'].'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');
        if (strpos($location, '/') === 0) {
            return $origin.$location;
        }

        $basePath = (string) ($base['path'] ?? '/');
        $baseDir = rtrim(dirname($basePath), '/');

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
