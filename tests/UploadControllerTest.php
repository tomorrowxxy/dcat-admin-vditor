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

    public function testFetchImageRequiresLinkToImgFlagInSignedPayload(): void
    {
        // 普通表单令牌（无 link_to_img: true）不得调用 fetch-image 接口
        $normalToken = $this->signPayload(['link_to_img' => false]);
        $req = Request::create(
            '/admin/dcat-vditor/fetch-image',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_VDITOR_PAYLOAD' => $normalToken],
            json_encode(['url' => 'https://example.com/a.png'])
        );

        $this->assertSame(403, (new UploadController())->fetchImage($req)->getStatusCode());
    }

    public function testFetchImageSkipsSameHostDiskUrlAndDecodesBase64AndTransfersRemote(): void
    {
        $token = $this->signPayload(['disk' => 'oss', 'dir' => 'articles/fetched', 'link_to_img' => true]);

        // 1) 同域 CDN URL 直接原样返回，不重复上传
        $sameHostReq = Request::create(
            '/admin/dcat-vditor/fetch-image',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_VDITOR_PAYLOAD' => $token],
            json_encode(['url' => 'https://cdn.test/oss/existing/photo.png'])
        );
        $sameHostRes = (new UploadController())->fetchImage($sameHostReq);
        $sameHostData = $sameHostRes->getData(true);
        $this->assertSame(200, $sameHostRes->getStatusCode());
        $this->assertSame(0, $sameHostData['code']);
        $this->assertSame('https://cdn.test/oss/existing/photo.png', $sameHostData['data']['url']);
        $this->assertEmpty($this->storedFiles);

        // 2) Base64 图片解码并走 FileValidator 落盘
        $b64 = 'data:image/png;base64,'.base64_encode($this->pngBytes());
        $b64Req = Request::create(
            '/admin/dcat-vditor/fetch-image',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_VDITOR_PAYLOAD' => $token],
            json_encode(['url' => $b64])
        );
        $b64Res = (new UploadController())->fetchImage($b64Req);
        $b64Data = $b64Res->getData(true);
        $this->assertSame(200, $b64Res->getStatusCode());
        $this->assertSame(0, $b64Data['code']);
        $this->assertSame($b64, $b64Data['data']['originalURL']);
        $this->assertStringStartsWith('https://cdn.test/oss/articles/fetched/', $b64Data['data']['url']);
        $this->assertStringEndsWith('.png', $b64Data['data']['url']);

        // 3) 外链图片下载（注入 mock download）走 FileValidator 落盘并返回新 URL，且支持动态 PHP 路径与扩展名/实际 MIME 不一致场景
        $pngBytes = $this->pngBytes();
        $controller = new class($pngBytes) extends UploadController {
            private string $bytes;

            public function __construct(string $bytes)
            {
                $this->bytes = $bytes;
            }

            protected function downloadRemoteImageToTempFile(string $url, int $maxBytes): array
            {
                $tmp = tempnam(sys_get_temp_dir(), 'vditor_mock_');
                file_put_contents($tmp, $this->bytes);

                return [
                    'tmp_path'     => $tmp,
                    'content_type' => 'image/png',
                    'final_url'    => $url,
                ];
            }
        };
        foreach (['https://mmbiz.qpic.cn/mmbiz_png/no-ext-path', 'https://img.example.com/getimg.php?id=1', 'https://img.example.com/photo.jpg'] as $remoteUrl) {
            $remoteReq = Request::create(
                '/admin/dcat-vditor/fetch-image',
                'POST',
                [],
                [],
                [],
                ['HTTP_X_VDITOR_PAYLOAD' => $token],
                json_encode(['url' => $remoteUrl])
            );
            $remoteRes = $controller->fetchImage($remoteReq);
            $remoteData = $remoteRes->getData(true);
            $this->assertSame(0, $remoteData['code'], "Failed for URL: {$remoteUrl}");
            $this->assertSame($remoteUrl, $remoteData['data']['originalURL']);
            $this->assertStringStartsWith('https://cdn.test/oss/articles/fetched/', $remoteData['data']['url']);
            $this->assertStringEndsWith('.png', $remoteData['data']['url']);
        }

        // 4) SSRF 内网地址直接返回错误且不落盘
        $ssrfReq = Request::create(
            '/admin/dcat-vditor/fetch-image',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_VDITOR_PAYLOAD' => $token],
            json_encode(['url' => 'http://169.254.169.254/latest/meta-data/'])
        );
        $ssrfRes = (new UploadController())->fetchImage($ssrfReq);
        $ssrfData = $ssrfRes->getData(true);
        $this->assertSame(1, $ssrfData['code']);
        $this->assertNotEmpty($ssrfData['msg']);

        // 5) 含 XSS 标签的同域 URL 不得走同域直返，且响应 JSON 经过 JSON_HEX_TAG 编码
        $xssUrl = 'https://cdn.test/oss/a.png?x=<img src=x onerror=alert(1)>';
        $xssReq = Request::create(
            '/admin/dcat-vditor/fetch-image',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_VDITOR_PAYLOAD' => $token],
            json_encode(['url' => $xssUrl])
        );
        $xssRes = (new UploadController())->fetchImage($xssReq);
        $this->assertSame(1, $xssRes->getData(true)['code']);
        $this->assertStringNotContainsString('<img', $xssRes->getContent());

        // 6) 即使字段允许 pdf/svg，fetch-image 仍强制只允许安全图片（阻止通过外链抓取 PDF/SVG）
        $pdfToken = $this->signPayload(['extensions' => ['png', 'pdf', 'svg'], 'link_to_img' => true]);
        $pdfController = new class extends UploadController {
            protected function downloadRemoteImageToTempFile(string $url, int $maxBytes): array
            {
                $tmp = tempnam(sys_get_temp_dir(), 'vditor_mock_pdf_');
                file_put_contents($tmp, "%PDF-1.4\n%fake pdf content");

                return [
                    'tmp_path'     => $tmp,
                    'content_type' => 'application/pdf',
                    'final_url'    => $url,
                ];
            }
        };
        $pdfReq = Request::create(
            '/admin/dcat-vditor/fetch-image',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_VDITOR_PAYLOAD' => $pdfToken],
            json_encode(['url' => 'https://example.com/doc.pdf'])
        );
        $this->assertSame(1, $pdfController->fetchImage($pdfReq)->getData(true)['code']);
    }

    public function testMissingActorFieldsInPayloadFailClosedWith403(): void
    {
        // 缺少 uid / guard / prefix 字段的旧/伪造载荷必须严格拒绝（fail-closed）
        $secret = UploadPayload::resolveSecret($this->appKey);
        $incompleteToken = UploadPayload::sign([
            'disk'       => 'public',
            'dir'        => 'vditor/images',
            'max_size'   => 1024 * 1024,
            'extensions' => ['png'],
        ], $secret);

        $req = $this->makeUploadRequest([
            '_vditor_payload' => $incompleteToken,
        ], [
            'file' => [$this->makeUploadedFile($this->pngBytes(), 'ok.png')],
        ]);
        $this->assertSame(403, (new UploadController())->upload($req)->getStatusCode());
    }
}
