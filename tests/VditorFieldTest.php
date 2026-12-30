<?php

namespace Tomorrowxxy\DcatAdminVditor\Tests;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tomorrowxxy\DcatAdminVditor\Form\Field\Vditor;
use Tomorrowxxy\DcatAdminVditor\Support\UploadPayload;
use Tomorrowxxy\DcatAdminVditor\VditorServiceProvider;

class VditorFieldTest extends TestCase
{
    protected string $appKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appKey = 'base64:'.base64_encode(random_bytes(32));

        $app = new Container();
        $app->instance('admin.context', new \Dcat\Admin\Support\Context());
        $app->instance('admin.asset', new \Dcat\Admin\Layout\Asset());
        $app->instance('config', new ConfigRepository([
            'app' => [
                'key'    => $this->appKey,
                'locale' => 'zh_CN',
            ],
            'admin' => [
                'route' => [
                    'prefix' => 'admin',
                ],
                'upload' => [
                    'disk' => 'public',
                ],
            ],
        ]));
        $app->instance('translator', new class {
            public function get($key, array $replace = [], $locale = null)
            {
                return $key;
            }
        });
        $urlGenerator = new class {
            public function isValidUrl($path): bool
            {
                return (bool) preg_match('#^https?://#i', (string) $path);
            }

            public function to($path, $extra = [], $secure = null)
            {
                return 'http://localhost/'.ltrim((string) $path, '/');
            }

            public function asset($path, $secure = null)
            {
                return 'http://localhost/'.ltrim((string) $path, '/');
            }
        };
        $app->instance('url', $urlGenerator);
        $app->instance(\Illuminate\Contracts\Routing\UrlGenerator::class, $urlGenerator);

        Container::setInstance($app);
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testMergeOptionsDeepPreservesNestedAssociativeAndReplacesLists(): void
    {
        $base = [
            'toolbar' => ['bold', 'italic', 'upload'],
            'preview' => [
                'markdown' => [
                    'sanitize'   => true,
                    'inlineMath' => true,
                ],
                'hljs' => [
                    'enable' => true,
                    'style'  => 'github',
                ],
            ],
        ];

        $override = [
            'toolbar' => ['bold', 'link'],
            'preview' => [
                'hljs' => [
                    'lineNumber' => true,
                ],
            ],
        ];

        $merged = Vditor::mergeOptionsDeep($base, $override);

        // 列表型数组应完整替换，而不是按索引残余合并
        $this->assertSame(['bold', 'link'], $merged['toolbar']);
        // 关联嵌套数组应深度保留兄弟配置项（特别是 sanitize）
        $this->assertTrue($merged['preview']['markdown']['sanitize']);
        $this->assertTrue($merged['preview']['markdown']['inlineMath']);
        $this->assertTrue($merged['preview']['hljs']['enable']);
        $this->assertSame('github', $merged['preview']['hljs']['style']);
        $this->assertTrue($merged['preview']['hljs']['lineNumber']);
    }

    public function testEncodeSafeJsonEscapesScriptClosingTags(): void
    {
        $json = Vditor::encodeSafeJson([
            'placeholder' => '</script><script>alert("xss")</script>',
            'note'        => "a & b 'c'",
        ]);

        $this->assertStringNotContainsString('</script>', $json);
        $this->assertStringNotContainsString('<script>', $json);

        $decoded = json_decode($json, true);
        $this->assertSame('</script><script>alert("xss")</script>', $decoded['placeholder']);
        $this->assertSame("a & b 'c'", $decoded['note']);
    }

    public function testResolveLocaleMapsCommonLaravelLocales(): void
    {
        $this->assertSame('zh_CN', Vditor::resolveLocale('auto', 'zh_CN'));
        $this->assertSame('zh_CN', Vditor::resolveLocale('auto', 'zh-CN'));
        $this->assertSame('zh_TW', Vditor::resolveLocale('auto', 'zh-TW'));
        $this->assertSame('en_US', Vditor::resolveLocale('auto', 'en'));
        $this->assertSame('ja_JP', Vditor::resolveLocale('auto', 'ja'));
        $this->assertSame('ko_KR', Vditor::resolveLocale('ko'));
        $this->assertSame('zh_CN', Vditor::resolveLocale('auto', 'unknown_xx'));
    }

    public function testNormalizeCdnStripsTrailingSlashAndDistSuffix(): void
    {
        $this->assertSame(
            'https://cdn.jsdelivr.net/npm/vditor@4.0.1',
            VditorServiceProvider::normalizeCdn('https://cdn.jsdelivr.net/npm/vditor@4.0.1/')
        );
        $this->assertSame(
            'https://cdn.jsdelivr.net/npm/vditor@4.0.1',
            VditorServiceProvider::normalizeCdn('https://cdn.jsdelivr.net/npm/vditor@4.0.1/dist/')
        );
        $this->assertSame(
            '/vendor/custom-vditor',
            VditorServiceProvider::normalizeCdn('/vendor/custom-vditor/dist')
        );
        $this->assertSame('', VditorServiceProvider::normalizeCdn('   '));
    }

    public function testBuildVditorOptionsAppliesSafeDefaultsAndSignedUploadPayload(): void
    {
        $field = new Vditor('content', ['文章内容']);
        $field->mode('wysiwyg')
            ->height(600)
            ->disk('oss')
            ->directory('articles/2026')
            ->maxFileSize(5)
            ->allowedExtensions(['png', 'jpg', 'php'])
            ->cdn('https://cdn.example.com/vditor/dist/')
            ->inlineMath(false)
            ->outline(true, 'right')
            ->counter(true, 5000, 'text');

        $options = $field->buildVditorOptions();

        $this->assertSame('https://cdn.example.com/vditor', $options['cdn']);
        $this->assertSame('wysiwyg', $options['mode']);
        $this->assertSame(600, $options['height']);
        $this->assertFalse($options['cache']['enable']);
        $this->assertTrue($options['preview']['markdown']['sanitize']);
        $this->assertFalse($options['preview']['markdown']['inlineMath']);
        $this->assertTrue($options['outline']['enable']);
        $this->assertSame('right', $options['outline']['position']);
        $this->assertSame(5000, $options['counter']['max']);
        $this->assertSame('text', $options['counter']['type']);

        // 上传 URL 中不能泄露 _token、disk 或 dir
        $this->assertStringNotContainsString('_token', $options['upload']['url']);
        $this->assertStringNotContainsString('disk=', $options['upload']['url']);
        $this->assertStringNotContainsString('dir=', $options['upload']['url']);
        $this->assertSame('', $options['upload']['linkToImgUrl']);
        $this->assertSame('.png,.jpg', $options['upload']['accept']);
        $this->assertSame(5 * 1024 * 1024, $options['upload']['max']);

        // 校验 HMAC 签名载荷
        $token = $options['upload']['extraData']['_vditor_payload'] ?? '';
        $this->assertNotEmpty($token);

        $verified = UploadPayload::verify($token, UploadPayload::resolveSecret($this->appKey));
        $this->assertIsArray($verified);
        $this->assertSame('oss', $verified['disk']);
        $this->assertSame('articles/2026', $verified['dir']);
        $this->assertSame(5 * 1024 * 1024, $verified['max_size']);
        $this->assertSame(['png', 'jpg'], $verified['extensions']);
    }

    public function testDisableUploadRemovesUploadConfiguration(): void
    {
        $field = new Vditor('content', ['内容']);
        $field->disableUpload();

        $options = $field->buildVditorOptions();
        $this->assertArrayNotHasKey('upload', $options);
    }

    public function testServiceProviderGetAliasFallsBackCleanly(): void
    {
        $provider = new VditorServiceProvider(Container::getInstance());
        $this->assertSame('Vditor Markdown Editor', $provider->getAlias());
    }
}
