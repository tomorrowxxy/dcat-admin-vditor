<?php

namespace Tomorrowxxy\DcatAdminVditor\Tests;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Tomorrowxxy\DcatAdminVditor\Http\Controllers\UploadController;
use Tomorrowxxy\DcatAdminVditor\Support\UploadPayload;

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

        $app = new Container();
        $app->instance('config', new ConfigRepository([
            'app' => [
                'key'    => $this->appKey,
                'locale' => 'zh_CN',
            ],
            'admin' => [
                'upload' => [
                    'disk' => 'public',
                ],
            ],
            'filesystems' => [
                'disks' => [
                    'public' => ['driver' => 'local'],
                    'oss'    => ['driver' => 's3'],
                ],
            ],
        ]));

        // 绑定 ResponseFactory 以支持 response()->json(...)
        $app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, new class {
            public function json($data = [], $status = 200, array $headers = [], $options = 0): JsonResponse
            {
                return new JsonResponse($data, $status, $headers, $options);
            }
        });

        // 绑定模拟文件系统用于验证写入的 disk 与目录
        $storedRef = &$this->storedFiles;
        $app->instance('filesystem', new class($storedRef) {
            /** @var array */
            protected $stored;

            public function __construct(&$stored)
            {
                $this->stored = &$stored;
            }

            public function disk($name)
            {
                $stored = &$this->stored;
                return new class($name, $stored) {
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
        });

        Container::setInstance($app);
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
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
        $request = Request::create('/admin/dcat-vditor/upload', 'POST', $params);
        foreach ($files as $key => $value) {
            $request->files->set($key, $value);
        }

        return $request;
    }

    protected function pngBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );
    }

    public function testSignedUploadSucceedsWithChineseFilenameAndRandomStorageName(): void
    {
        $token = UploadPayload::sign([
            'disk'       => 'oss',
            'dir'        => 'articles/images',
            'max_size'   => 2 * 1024 * 1024,
            'extensions' => ['png', 'jpg'],
        ], UploadPayload::resolveSecret($this->appKey));

        $request = $this->makeUploadRequest([
            '_vditor_payload' => $token,
        ], [
            'file' => [$this->makeUploadedFile($this->pngBytes(), '中文封面图.png')],
        ]);

        $controller = new UploadController();
        $response = $controller->upload($request);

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

    public function testDuplicateFilenamesInSingleBatchAreDeduplicated(): void
    {
        $request = $this->makeUploadRequest([], [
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

    public function testClientSuppliedRawDiskAndDirAreCompletelyIgnored(): void
    {
        // 攻击者尝试直接传 disk=oss&dir=../../public，不带合法签名
        $request = $this->makeUploadRequest([
            'disk' => 'oss',
            'dir'  => '../../public',
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $response = (new UploadController())->upload($request);
        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);

        // 必须落到服务端默认的 public disk 和 vditor/images 目录，绝不受请求参数影响
        $this->assertStringStartsWith('https://cdn.test/public/vditor/images/', $data['data']['succMap']['ok.png']);
        $this->assertArrayHasKey('public', $this->storedFiles);
        $this->assertArrayNotHasKey('oss', $this->storedFiles);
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

        // 过期签名
        $expiredToken = UploadPayload::sign(
            ['disk' => 'public', 'dir' => 'vditor/images'],
            UploadPayload::resolveSecret($this->appKey),
            60,
            time() - 3600
        );
        $expiredReq = $this->makeUploadRequest([
            '_vditor_payload' => $expiredToken,
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $expiredRes = (new UploadController())->upload($expiredReq);
        $this->assertSame(403, $expiredRes->getStatusCode());
    }

    public function testMixedBatchAcceptsValidImageAndRejectsFakePhpWithSafeEscapedError(): void
    {
        $request = $this->makeUploadRequest([], [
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
        $emptyReq = $this->makeUploadRequest();
        $this->assertSame(422, (new UploadController())->upload($emptyReq)->getStatusCode());

        $files = [];
        for ($i = 0; $i < 21; $i++) {
            $files[] = $this->makeUploadedFile($this->pngBytes(), "f{$i}.png");
        }
        $floodReq = $this->makeUploadRequest([], ['file' => $files]);
        $this->assertSame(422, (new UploadController())->upload($floodReq)->getStatusCode());
    }

    public function testInvalidDiskInSignedPayloadReturns400(): void
    {
        $token = UploadPayload::sign([
            'disk' => 'nonexistent_disk',
            'dir'  => 'vditor/images',
        ], UploadPayload::resolveSecret($this->appKey));

        $request = $this->makeUploadRequest([
            '_vditor_payload' => $token,
        ], [
            'file' => $this->makeUploadedFile($this->pngBytes(), 'ok.png'),
        ]);

        $this->assertSame(400, (new UploadController())->upload($request)->getStatusCode());
    }
}
