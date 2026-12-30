<?php

namespace Ugeek\DcatAdminVditor\Tests;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Ugeek\DcatAdminVditor\Http\Controllers\UploadController;
use Ugeek\DcatAdminVditor\Support\UploadPayload;
use Ugeek\DcatAdminVditor\Tests\Support\TestRegistry;

class UploadControllerTest extends TestCase
{
    protected string $appKey;

    /** @var array<string, array<string, string>> */
    protected array $storedFiles = [];

    /** @var string[] */
    protected array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->appKey = 'base64:'.base64_encode(random_bytes(32));
        $this->storedFiles = [];

        TestRegistry::reset();
        TestRegistry::$user = (object) ['id' => 42];
        TestRegistry::$config = [
            'app' => [
                'key'    => $this->appKey,
                'locale' => 'zh_CN',
            ],
            'admin' => [
                'auth' => [
                    'guard' => 'admin',
                ],
                'route' => [
                    'prefix' => 'admin',
                ],
                'upload' => [
                    'disk' => 'public',
                ],
            ],
            'filesystems' => [
                'disks' => [
                    'public' => ['driver' => 'local'],
                    'oss'    => ['driver' => 's3'],
                    'broken' => ['driver' => 'local'],
                ],
            ],
        ];

        foreach (['public', 'oss'] as $diskName) {
            $storedRef = &$this->storedFiles;
            TestRegistry::$disks[$diskName] = new class($diskName, $storedRef) {
                protected string $diskName;
                /** @var array */
                protected $stored;

                public function __construct(string $diskName, &$stored)
                {
                    $this->diskName = $diskName;
                    $this->stored = &$stored;
                }

                public function putFileAs($dir, SymfonyUploadedFile $file, $name)
                {
                    $path = trim((string) $dir, '/').'/'.$name;
                    $this->stored[$this->diskName][$path] = (string) file_get_contents($file->getRealPath());

                    return $path;
                }

                public function url($path)
                {
                    return 'https://cdn.test/'.$this->diskName.'/'.ltrim((string) $path, '/');
                }
            };
        }

        TestRegistry::$disks['broken'] = new class {
            public function putFileAs($dir, SymfonyUploadedFile $file, $name)
            {
                throw new RuntimeException('Sensitive internal path /var/www/secret/bucket failed');
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        TestRegistry::reset();
        parent::tearDown();
    }

    protected function makeUploadedFile(string $bytes, string $name, string $mime = 'image/png'): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vditor_ctrl_');
        file_put_contents($tmp, $bytes);
        $this->tempFiles[] = $tmp;

        return new UploadedFile($tmp, $name, $mime, UPLOAD_ERR_OK, true);
    }

    protected function makeUploadRequest(array $params = [], array $files = []): Request
    {
        return Request::create('/admin/dcat-vditor/upload', 'POST', $params, [], $files);
    }

    protected function signPayload(array $overrides = [], ?int $ttl = null, ?int $now = null): string
    {
        $payload = array_merge([
            'disk'       => 'public',
            'dir'        => 'vditor/images',
            'max_size'   => 2 * 1024 * 1024,
            'extensions' => ['png', 'jpg'],
            'guard'      => 'admin',
            'prefix'     => 'admin',
            'uid'        => 42,
        ], $overrides);

        return UploadPayload::sign(
            $payload,
            UploadPayload::resolveSecret($this->appKey),
            $ttl ?? UploadPayload::DEFAULT_TTL,
            $now
        );
    }

    protected function pngBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );
    }

    public function testSignedUploadSucceedsWithChineseFilenameAndRandomStorageName(): void
    {
        $token = $this->signPayload([
            'disk' => 'oss',
            'dir'  => 'articles/images',
        ]);

        $request = $this->makeUploadRequest([
            '_vditor_payload' => $token,
        ], [
            'file' => [$this->makeUploadedFile($this->pngBytes(), '中文封面图.png')],
        ]);

        $response = (new UploadController())->upload($request);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);

        $this->assertSame(0, $data['code']);
        $this->assertSame('', $data['msg']);
        $this->assertEmpty($data['data']['errFiles']);
        $this->assertArrayHasKey('中文封面图.png', $data['data']['succMap']);
        $this->assertStringStartsWith('https://cdn.test/oss/articles/images/', $data['data']['succMap']['中文封面图.png']);
        $this->assertArrayHasKey('oss', $this->storedFiles);
        $this->assertCount(1, $this->storedFiles['oss']);
    }

    public function testExtensionlessPastedBlobUploadsWithInferredPngExtension(): void
    {
        $request = $this->makeUploadRequest([
            '_vditor_payload' => $this->signPayload(),
        ], [
            'file' => [$this->makeUploadedFile($this->pngBytes(), 'blob', 'image/png')],
        ]);

        $response = (new UploadController())->upload($request);
        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);

        $this->assertSame(0, $data['code']);
        $this->assertArrayHasKey('blob.png', $data['data']['succMap']);
        $this->assertStringEndsWith('.png', $data['data']['succMap']['blob.png']);
    }

    public function testDuplicateFilenamesInSingleBatchAreDeduplicated(): void
    {
        $request = $this->makeUploadRequest([
            '_vditor_payload' => $this->signPayload(),
        ], [
            'file' => [
                $this->makeUploadedFile($this->pngBytes(), 'shot.png'),
                $this->makeUploadedFile($this->pngBytes(), 'shot.png'),
            ],
        ]);

        $response = (new UploadController())->upload($request);
        $data = $response->getData(true);

        $this->assertSame(0, $data['code']);
        $this->assertArrayHasKey('shot.png', $data['data']['succMap']);
        $this->assertArrayHasKey('shot-1.png', $data['data']['succMap']);
    }

    public function testUnsignedRequestOrArrayPayloadIsRejectedWith403(): void
    {
        // 攻击者去掉 _vditor_payload 试图绕过字段级限制或越权上传，必须被拒绝
        $unsignedReq = $this->makeUploadRequest([
            'disk' => 'oss',
            'dir'  => '../../public',
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $this->assertSame(403, (new UploadController())->upload($unsignedReq)->getStatusCode());
        $this->assertEmpty($this->storedFiles);

        // 非字符串 _vditor_payload[] 不得触发数组转字符串警告，直接返回 403
        $arrayTokenReq = $this->makeUploadRequest([
            '_vditor_payload' => ['evil'],
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);
        $this->assertSame(403, (new UploadController())->upload($arrayTokenReq)->getStatusCode());
    }

    public function testCrossUserAndCrossPrefixTokenReplayIsRejectedWith403(): void
    {
        // 为用户 42 签发的令牌不能被用户 99 重放
        $tokenForUser42 = $this->signPayload(['uid' => 42]);
        TestRegistry::$user = (object) ['id' => 99];

        $req = $this->makeUploadRequest([
            '_vditor_payload' => $tokenForUser42,
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);
        $this->assertSame(403, (new UploadController())->upload($req)->getStatusCode());

        // 不同子应用 prefix 签发的令牌也不能跨应用重放
        TestRegistry::$user = (object) ['id' => 42];
        $tokenOtherPrefix = $this->signPayload(['prefix' => 'partner-admin']);
        $prefixReq = $this->makeUploadRequest([
            '_vditor_payload' => $tokenOtherPrefix,
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);
        $this->assertSame(403, (new UploadController())->upload($prefixReq)->getStatusCode());
    }

    public function testTamperedOrExpiredPayloadReturns403(): void
    {
        $request = $this->makeUploadRequest([
            '_vditor_payload' => 'tampered.signature',
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $response = (new UploadController())->upload($request);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['code']);
        $this->assertEmpty($this->storedFiles);

        $expiredToken = $this->signPayload([], 60, time() - 3600);
        $expiredReq = $this->makeUploadRequest([
            '_vditor_payload' => $expiredToken,
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $this->assertSame(403, (new UploadController())->upload($expiredReq)->getStatusCode());
    }

    public function testInternalStorageExceptionDoesNotLeakServerDetails(): void
    {
        $token = $this->signPayload(['disk' => 'broken']);
        $req = $this->makeUploadRequest([
            '_vditor_payload' => $token,
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $response = (new UploadController())->upload($req);
        $data = $response->getData(true);

        $this->assertSame(1, $data['code']);
        $this->assertStringNotContainsString('/var/www/secret', $data['msg']);
    }

    public function testMixedBatchAcceptsValidImageAndRejectsFakePhpWithSafeEscapedError(): void
    {
        $request = $this->makeUploadRequest([
            '_vditor_payload' => $this->signPayload(),
        ], [
            'file' => [
                $this->makeUploadedFile($this->pngBytes(), 'good.png'),
                $this->makeUploadedFile('<?php echo 1; ?>', 'evil.<script>alert(1)</script>'),
            ],
        ]);

        $response = (new UploadController())->upload($request);
        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);

        $this->assertSame(0, $data['code']);
        $this->assertArrayHasKey('good.png', $data['data']['succMap']);
        $this->assertCount(1, $data['data']['errFiles']);
        $this->assertStringNotContainsString('<script>', $data['data']['errFiles'][0]);
        $this->assertStringNotContainsString('<script>', $data['msg']);
    }

    public function testEmptyUploadAndTooManyFilesReturn422(): void
    {
        $token = $this->signPayload();
        $emptyReq = $this->makeUploadRequest(['_vditor_payload' => $token]);
        $this->assertSame(422, (new UploadController())->upload($emptyReq)->getStatusCode());

        $files = [];
        for ($i = 0; $i < 21; $i++) {
            $files[] = $this->makeUploadedFile($this->pngBytes(), "f{$i}.png");
        }
        $floodReq = $this->makeUploadRequest(['_vditor_payload' => $token], ['file' => $files]);
        $this->assertSame(422, (new UploadController())->upload($floodReq)->getStatusCode());
    }

    public function testInvalidDiskInSignedPayloadReturns400(): void
    {
        $token = $this->signPayload(['disk' => 'nonexistent_disk']);
        $request = $this->makeUploadRequest([
            '_vditor_payload' => $token,
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $this->assertSame(400, (new UploadController())->upload($request)->getStatusCode());
    }
}
