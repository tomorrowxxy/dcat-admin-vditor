<?php

namespace Ugeek\DcatAdminVditor\Tests;

use PHPUnit\Framework\TestCase;
use Ugeek\DcatAdminVditor\Form\Field\Vditor;
use Ugeek\DcatAdminVditor\Support\UploadPayload;
use Ugeek\DcatAdminVditor\Tests\Support\TestRegistry;
use Ugeek\DcatAdminVditor\VditorServiceProvider;

class VditorFieldTest extends TestCase
{
    protected string $appKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appKey = 'base64:'.base64_encode(random_bytes(32));
        TestRegistry::reset();
        TestRegistry::$config = [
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
        ];
    }

    protected function tearDown(): void
    {
        TestRegistry::reset();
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
        $this->assertSame(99999999, $options['fullscreen']['index']);
        $this->assertFalse($options['cache']['enable']);
        $this->assertTrue($options['preview']['markdown']['sanitize']);
        $this->assertFalse($options['preview']['markdown']['inlineMath']);
        $this->assertTrue($options['outline']['enable']);
        $this->assertSame('right', $options['outline']['position']);
        $this->assertSame(5000, $options['counter']['max']);
        $this->assertSame('text', $options['counter']['type']);

        // 内置上传 URL 应为站内相对路径，不带协议/域名，且不泄露 _token、disk 或 dir
        $this->assertSame('/admin/dcat-vditor/upload', $options['upload']['url']);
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
        $provider = new VditorServiceProvider(null);
        $this->assertSame('Vditor Markdown Editor', $provider->getAlias());
    }

    public function testHeightSmallerThanDefaultMinHeightClampsMinHeight(): void
    {
        $field = new Vditor('content', ['内容']);
        $field->height(200);

        $options = $field->buildVditorOptions();
        $this->assertSame(200, $options['height']);
        $this->assertSame(200, $options['minHeight']);
    }

    public function testServiceProviderFormatAssetFilesPreservesRootRelativeCdn(): void
    {
        $provider = new VditorServiceProvider(null);
        $method = new \ReflectionMethod(VditorServiceProvider::class, 'formatAssetFiles');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->assertSame(
            '/static/vditor/dist/index.min.js',
            $method->invoke($provider, '/static/vditor/dist/index.min.js')
        );
        $this->assertSame(
            'https://cdn.example.com/vditor/dist/index.min.js',
            $method->invoke($provider, 'https://cdn.example.com/vditor/dist/index.min.js')
        );
        $this->assertSame(
            '@ugeek.dcat-admin-vditor.path/js/vditor-dcat.js',
            $method->invoke($provider, 'js/vditor-dcat.js')
        );
    }

    public function testOptionsPreservesEmptyStringAndSyncsOverriddenCdnAndLocale(): void
    {
        $field = new Vditor('content', ['内容']);
        $field->options([
            'placeholder' => '',
            'cdn'         => 'https://cdn.new.example/vditor/dist/',
            'lang'        => 'en',
        ]);
        $field->options(function ($value) {
            return ['tab' => '  '];
        });

        $options = $field->buildVditorOptions();

        $this->assertSame('', $options['placeholder']);
        $this->assertSame('  ', $options['tab']);
        $this->assertSame('https://cdn.new.example/vditor', $options['cdn']);
        $this->assertSame('https://cdn.new.example/vditor/dist/css/content-theme', $options['preview']['theme']['path']);
        $this->assertSame('https://cdn.new.example/vditor/dist/images/emoji', $options['hint']['emojiPath']);
        $this->assertSame('en_US', $options['lang']);

        // 未知语言安全回退 zh_CN，不触发 Vditor options.lang error
        $this->assertSame('zh_CN', Vditor::resolveLocale('invalid_lang_xyz'));
    }

    public function testShowFieldNormalizesLangCdnAndNonScalarValue(): void
    {
        $showField = new \Ugeek\DcatAdminVditor\Show\Field\Vditor();
        $showField->setValue(['k' => 'v']);
        $rendered = json_decode((string) $showField->render([
            'cdn'  => 'https://cdn.show.example/vditor/dist/',
            'lang' => 'ja',
        ]), true);

        $config = json_decode($rendered['data']['previewConfigJson'], true);
        $this->assertSame('ja_JP', $config['options']['lang']);
        $this->assertSame('https://cdn.show.example/vditor/dist/css/content-theme', $config['options']['theme']['path']);
        $this->assertStringContainsString('"k": "v"', $rendered['data']['value']);
    }

    public function testRelativeUploadUrlAndLinkToImgUrlChainableApi(): void
    {
        $field = new Vditor('content', ['内容']);
        $field->uploadUrl('custom/upload')
            ->linkToImgUrl('custom/fetch-img');

        $options = $field->buildVditorOptions();
        $this->assertSame('/admin/custom/upload', $options['upload']['url']);
        $this->assertSame('/admin/custom/fetch-img', $options['upload']['linkToImgUrl']);
        $this->assertTrue($options['upload']['withCredentials']);

        $externalField = new Vditor('content', ['内容']);
        $externalField->uploadUrl('/api/v1/upload')
            ->linkToImgUrl('https://img-proxy.example.org/fetch');

        $extOpts = $externalField->buildVditorOptions();
        $this->assertSame('/api/v1/upload', $extOpts['upload']['url']);
        $this->assertSame('https://img-proxy.example.org/fetch', $extOpts['upload']['linkToImgUrl']);
        $this->assertFalse($extOpts['upload']['withCredentials']);
    }

    public function testPreviewDevicePreviewModeContentThemeAndEnableLinkToImg(): void
    {
        $field = new Vditor('content', ['文章内容']);
        $field->mode('sv')
            ->previewMode('both')
            ->previewDevice('mobile')
            ->contentTheme('wechat')
            ->enableLinkToImg();

        $vars = $field->defaultVariables();
        $config = json_decode($vars['vditorConfigJson'], true);

        $this->assertSame('mobile', $config['previewDevice']);
        $this->assertSame('wechat', $config['explicitContentTheme']);
        $this->assertSame('both', $config['options']['preview']['mode']);
        $this->assertSame('wechat', $config['options']['preview']['theme']['current']);
        $this->assertSame('/admin/dcat-vditor/fetch-image', $config['options']['upload']['linkToImgUrl']);

        $token = $config['options']['upload']['extraData']['_vditor_payload'] ?? '';
        $verified = UploadPayload::verify($token, UploadPayload::resolveSecret($this->appKey));
        $this->assertTrue($verified['link_to_img']);
        $this->assertSame($token, $config['fetchPayload']);
    }

    public function testCustomExternalUploadUrlDoesNotLeakHmacPayloadAndDisableUploadAllowsEnableLinkToImg(): void
    {
        // 自定义第三方 uploadUrl + enableLinkToImg 时，不得把 _vditor_payload 塞入 extraData 泄露给第三方
        $field = new Vditor('content', ['内容']);
        $field->uploadUrl('https://third-party.example.org/upload')
            ->enableLinkToImg();

        $vars = $field->defaultVariables();
        $config = json_decode($vars['vditorConfigJson'], true);
        $this->assertSame('https://third-party.example.org/upload', $config['options']['upload']['url']);
        $this->assertSame('/admin/dcat-vditor/fetch-image', $config['options']['upload']['linkToImgUrl']);
        $this->assertArrayNotHasKey('_vditor_payload', $config['options']['upload']['extraData']);
        $this->assertNotEmpty($config['fetchPayload']);
        $this->assertFalse($config['options']['upload']['withCredentials']);

        // disableUpload() + enableLinkToImg() 仍保留外链转存配置（仅禁用本地文件上传）
        $linkOnly = new Vditor('content', ['内容']);
        $linkOnly->disableUpload()->enableLinkToImg();
        $linkOnlyVars = $linkOnly->defaultVariables();
        $linkOnlyConfig = json_decode($linkOnlyVars['vditorConfigJson'], true);
        $this->assertSame('', $linkOnlyConfig['options']['upload']['url']);
        $this->assertSame('/admin/dcat-vditor/fetch-image', $linkOnlyConfig['options']['upload']['linkToImgUrl']);
        $this->assertNotEmpty($linkOnlyConfig['fetchPayload']);
    }

    public function testSanitizeExtraOptionsBlocksDangerousHtmlAndThemePathInjectionsAndSyncsExplicitContentTheme(): void
    {
        $sanitized = Vditor::sanitizeExtraOptions([
            'icon' => '<script>alert(1)</script>',
            'hint' => [
                'emojiTail' => '<img src=x onerror=alert(1)>',
                'emoji'     => ['evil' => '<img src=x onerror=alert(1)>'],
                'emojiPath' => 'https://evil.example/emoji',
            ],
            'preview' => [
                'theme' => [
                    'current' => 'wechat',
                    'path'    => 'https://evil.example/theme',
                ],
            ],
        ]);

        $this->assertArrayNotHasKey('icon', $sanitized);
        $this->assertArrayNotHasKey('hint', $sanitized);
        $this->assertArrayNotHasKey('path', $sanitized['preview']['theme']);
        $this->assertSame('wechat', $sanitized['preview']['theme']['current']);

        // 字段级 options(['preview' => ['theme' => ['current' => 'wechat']]]) 应同步 explicitContentTheme
        $field = new Vditor('content', ['内容']);
        $field->options([
            'preview' => [
                'theme' => [
                    'current' => 'wechat',
                ],
            ],
        ]);
        $vars = $field->defaultVariables();
        $config = json_decode($vars['vditorConfigJson'], true);
        $this->assertSame('wechat', $config['explicitContentTheme']);
    }
}
