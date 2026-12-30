<?php

namespace Ugeek\DcatAdminVditor\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ugeek\DcatAdminVditor\Support\UploadPayload;

class UploadPayloadTest extends TestCase
{
    public function testSignAndVerifyRoundTrip(): void
    {
        $secret = 'super-secret-app-key-1234567890';
        $now = 1700000000;

        $token = UploadPayload::sign([
            'disk'       => 'public',
            'dir'        => 'articles/images',
            'max_size'   => 5 * 1024 * 1024,
            'extensions' => ['jpg', 'png'],
        ], $secret, 3600, $now);

        $verified = UploadPayload::verify($token, $secret, $now + 100);

        $this->assertIsArray($verified);
        $this->assertSame('public', $verified['disk']);
        $this->assertSame('articles/images', $verified['dir']);
        $this->assertSame(5 * 1024 * 1024, $verified['max_size']);
        $this->assertSame(['jpg', 'png'], $verified['extensions']);
        $this->assertSame($now + 3600, $verified['exp']);
    }

    public function testTamperedPayloadIsRejected(): void
    {
        $secret = 'super-secret-app-key-1234567890';
        $now = 1700000000;

        $token = UploadPayload::sign([
            'disk' => 'public',
            'dir'  => 'vditor/images',
        ], $secret, 3600, $now);

        [$payloadPart, $sigPart] = explode('.', $token);
        $tamperedJson = json_encode([
            'disk' => 'local',
            'dir'  => '../../public',
            'exp'  => $now + 3600,
        ]);
        $tamperedPayload = rtrim(strtr(base64_encode((string) $tamperedJson), '+/', '-_'), '=');

        $this->assertNull(UploadPayload::verify($tamperedPayload.'.'.$sigPart, $secret, $now + 10));
        $this->assertNull(UploadPayload::verify($payloadPart.'.tampered_sig', $secret, $now + 10));
    }

    public function testWrongSecretIsRejected(): void
    {
        $now = 1700000000;
        $token = UploadPayload::sign(['disk' => 'admin'], 'secret-a', 3600, $now);

        $this->assertNull(UploadPayload::verify($token, 'secret-b', $now + 10));
    }

    public function testExpiredTokenIsRejected(): void
    {
        $now = 1700000000;
        $token = UploadPayload::sign(['disk' => 'admin'], 'secret-a', 60, $now);

        $this->assertNotNull(UploadPayload::verify($token, 'secret-a', $now + 60));
        $this->assertNull(UploadPayload::verify($token, 'secret-a', $now + 61));
    }

    public function testMalformedTokensAreRejected(): void
    {
        $this->assertNull(UploadPayload::verify('', 'secret'));
        $this->assertNull(UploadPayload::verify('invalid-no-dot', 'secret'));
        $this->assertNull(UploadPayload::verify('a.b.c', 'secret'));
        $this->assertNull(UploadPayload::verify('.sig', 'secret'));
        $this->assertNull(UploadPayload::verify('payload.', 'secret'));
    }

    public function testResolveSecretSupportsLaravelBase64Prefix(): void
    {
        $raw = random_bytes(32);
        $encoded = 'base64:'.base64_encode($raw);

        $this->assertSame($raw, UploadPayload::resolveSecret($encoded));
        $this->assertSame('plain-secret', UploadPayload::resolveSecret('plain-secret'));
    }

    public function testResolveSecretThrowsWhenEmptyOrInvalidBase64(): void
    {
        try {
            UploadPayload::resolveSecret('');
            $this->fail('Empty key must throw.');
        } catch (RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        UploadPayload::resolveSecret('base64:');
    }
}
