<?php

namespace Ugeek\DcatAdminVditor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ugeek\DcatAdminVditor\Support\RemoteImageFetcher;

class RemoteImageFetcherTest extends TestCase
{
    public function testValidatePublicIpBlocksAllPrivateReservedAndMappedRanges(): void
    {
        // 合法公网 IPv4 / IPv6
        $this->assertTrue(RemoteImageFetcher::validatePublicIp('8.8.8.8'));
        $this->assertTrue(RemoteImageFetcher::validatePublicIp('1.1.1.1'));
        $this->assertTrue(RemoteImageFetcher::validatePublicIp('2606:4700:4700::1111'));

        // 所有私网、回环、云元数据、CGNAT、多播与 IPv4-mapped IPv6 必须拦截
        $blockedIps = [
            '127.0.0.1',
            '127.255.255.254',
            '10.0.0.1',
            '172.16.0.1',
            '192.168.1.10',
            '169.254.169.254', // AWS/GCP/Alibaba 云元数据
            '100.64.0.1',      // CGNAT 100.64.0.0/10
            '198.18.0.1',      // Benchmarking 198.18.0.0/15
            '192.0.2.1',       // TEST-NET-1
            '0.0.0.0',
            '224.0.0.1',
            '::1',
            '::',
            'fe80::1',
            'fc00::1',
            'fd00:ec2::254',
            'fec0::1',         // Deprecated site-local
            'ff02::1',
            '::ffff:127.0.0.1',
            '::ffff:10.0.0.5',
            '::ffff:169.254.169.254',
            '::ffff:7f00:1',
            '2002:7f00:1::',   // 6to4 隧道封装 127.0.0.1
            '2001::1',         // Teredo 隧道
            '64:ff9b::7f00:1', // NAT64 封装 127.0.0.1
            '100::1',          // Discard-Only
            'not-an-ip',
            '',
        ];

        foreach ($blockedIps as $ip) {
            $this->assertFalse(RemoteImageFetcher::validatePublicIp($ip), "IP [{$ip}] must be blocked.");
        }
    }

    public function testResolveAndValidateHostRejectsPrivateDnsAndLocalhost(): void
    {
        // 全部解析为公网 IP 时通过并返回首个 IP
        $resolved = RemoteImageFetcher::resolveAndValidateHost('img.example.com', function () {
            return ['93.184.216.34', '1.1.1.1'];
        });
        $this->assertSame('93.184.216.34', $resolved);

        // 只要 DNS 返回列表中混入任意一个私网 IP 必须整体拒绝
        try {
            RemoteImageFetcher::resolveAndValidateHost('rebind.example.com', function () {
                return ['93.184.216.34', '127.0.0.1'];
            });
            $this->fail('Mixed public+private DNS result must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('private', strtolower($e->getMessage()));
        }

        // 双栈 DNS 解析时 IPv4 优先排序，避免无 IPv6 出口服务器连不通
        $dualStack = RemoteImageFetcher::resolveAndValidateHostIps('dual.example.com', function () {
            return ['2606:4700:4700::1111', '93.184.216.34', '1.1.1.1'];
        });
        $this->assertFalse($dualStack['is_ip']);
        $this->assertSame(['93.184.216.34', '1.1.1.1', '2606:4700:4700::1111'], $dualStack['ips']);

        // IP 字面量（含 IPv6）应标记 is_ip = true，避免传入 CURLOPT_RESOLVE 触发语法错误
        $ipv6Literal = RemoteImageFetcher::resolveAndValidateHostIps('[2606:4700:4700::1111]');
        $this->assertTrue($ipv6Literal['is_ip']);
        $this->assertSame(['2606:4700:4700::1111'], $ipv6Literal['ips']);

        // localhost / 尾点绕过 localhost. / .internal / .local 必须拒绝
        foreach (['localhost', 'localhost.', 'metadata.google.internal.', 'printer.local', '169.254.169.254'] as $badHost) {
            try {
                RemoteImageFetcher::resolveAndValidateHost($badHost);
                $this->fail("Host [{$badHost}] must be rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testParseAndNormalizeUrlEliminatesParserDiscrepancies(): void
    {
        $normalized = RemoteImageFetcher::parseAndNormalizeUrl('HTTPS://CDN.Example.COM./a/b.png?x=1');
        $this->assertSame('https://cdn.example.com/a/b.png?x=1', $normalized['url']);
        $this->assertSame('cdn.example.com', $normalized['host']);
        $this->assertSame(443, $normalized['port']);

        // 含反斜杠、控制字符、userinfo、fragment 或非 HTTP 协议必须拒绝
        $badUrls = [
            'http://127.0.0.1\\@8.8.8.8/a.png',
            'https://user:pass@cdn.example.com/a.png',
            "https://cdn.example.com/a.png\r\nX-Inject: 1",
            'https://cdn.example.com/a.png#frag',
            'file:///etc/passwd',
            'gopher://127.0.0.1:6379/_INFO',
        ];
        foreach ($badUrls as $badUrl) {
            try {
                RemoteImageFetcher::parseAndNormalizeUrl($badUrl);
                $this->fail("URL [{$badUrl}] must be rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testIsSameHostAsDiskDetectsMatchingCdnHost(): void
    {
        $this->assertTrue(RemoteImageFetcher::isSameHostAsDisk(
            'https://cos.example.com/vditor/images/a.png',
            'https://cos.example.com'
        ));
        $this->assertTrue(RemoteImageFetcher::isSameHostAsDisk(
            'https://COS.EXAMPLE.COM:443/path/b.jpg',
            'https://cos.example.com/prefix'
        ));
        $this->assertFalse(RemoteImageFetcher::isSameHostAsDisk(
            'http://cos.example.com/vditor/images/a.png',
            'https://cos.example.com'
        ));
        $this->assertFalse(RemoteImageFetcher::isSameHostAsDisk(
            'https://mmbiz.qpic.cn/mmbiz_png/abc',
            'https://cos.example.com'
        ));
        $this->assertFalse(RemoteImageFetcher::isSameHostAsDisk(
            'https://cos.example.com:8443/a.png',
            'https://cos.example.com'
        ));
        // 含 HTML/XSS 字符或 userinfo 的 URL 即使同域也不得走同域直返快路径
        $this->assertFalse(RemoteImageFetcher::isSameHostAsDisk(
            'https://cos.example.com/a.png?x=<img src=x onerror=alert(1)>',
            'https://cos.example.com'
        ));
        $this->assertFalse(RemoteImageFetcher::isSameHostAsDisk(
            'https://evil@cos.example.com/a.png',
            'https://cos.example.com'
        ));
    }

    public function testDecodeBase64ImageValidatesFormatAndSize(): void
    {
        $pngB64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $decoded = RemoteImageFetcher::decodeBase64ToTempFile('data:image/png;base64,'.$pngB64, 1024 * 1024);

        try {
            $this->assertSame('image/png', $decoded['mime']);
            $this->assertSame(base64_decode($pngB64), file_get_contents($decoded['tmp_path']));
        } finally {
            @unlink($decoded['tmp_path']);
        }

        // 超过体积上限在解析前即被拒绝
        try {
            RemoteImageFetcher::decodeBase64ToTempFile('data:image/png;base64,'.$pngB64, 10);
            $this->fail('Oversized Base64 image must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('maximum allowed size', strtolower($e->getMessage()));
        }

        // 非 image MIME（如 data:text/html;base64,...）必须拒绝
        $this->expectException(InvalidArgumentException::class);
        RemoteImageFetcher::decodeBase64ToTempFile('data:text/html;base64,'.base64_encode('<script>alert(1)</script>'), 1024);
    }

    public function testResolveRedirectUrlHandlesRelativeAndAbsoluteLocations(): void
    {
        $this->assertSame(
            'https://cdn.example.com/img/b.png',
            RemoteImageFetcher::resolveRedirectUrl('https://cdn.example.com/a/1.png', '/img/b.png')
        );
        $this->assertSame(
            'https://cdn.example.com/a/b.png',
            RemoteImageFetcher::resolveRedirectUrl('https://cdn.example.com/a/1.png', 'b.png')
        );
        $this->assertSame(
            'https://cdn.example.com/a/b/c.png',
            RemoteImageFetcher::resolveRedirectUrl('https://cdn.example.com/a/b/', 'c.png')
        );
        $this->assertSame(
            'https://cdn.example.com/a/1.png?token=xyz',
            RemoteImageFetcher::resolveRedirectUrl('https://cdn.example.com/a/1.png?old=1', '?token=xyz#hash')
        );
        $this->assertSame(
            'https://other.example.com/x.png',
            RemoteImageFetcher::resolveRedirectUrl('https://cdn.example.com/a/1.png', '//other.example.com/x.png')
        );

        foreach (['javascript:alert(1)', 'file:///etc/passwd'] as $badLoc) {
            try {
                RemoteImageFetcher::resolveRedirectUrl('https://cdn.example.com/a/1.png', $badLoc);
                $this->fail("Redirect [{$badLoc}] must be rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }
}
