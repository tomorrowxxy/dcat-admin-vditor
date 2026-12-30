<?php

namespace Ugeek\DcatAdminVditor\Tests;

use PHPUnit\Framework\TestCase;
use Ugeek\DcatAdminVditor\Tests\Support\TestRegistry;
use Ugeek\DcatAdminVditor\Widgets\VditorPreview;

class VditorPreviewWidgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TestRegistry::reset();
        TestRegistry::$config = [
            'app' => [
                'locale' => 'zh_CN',
            ],
        ];
    }

    protected function tearDown(): void
    {
        TestRegistry::reset();
        parent::tearDown();
    }

    public function testMobilePreviewWidgetBuildsExpectedConfigAndWrapperAttributes(): void
    {
        $widget = VditorPreview::make("# 公众号文章\n正文内容")
            ->mobile(390)
            ->theme('auto')
            ->contentTheme('wechat')
            ->lang('en');

        $config = $widget->buildPreviewConfig();
        $this->assertTrue($config['lazy']);
        $this->assertSame('auto', $config['themeMode']);
        $this->assertSame('wechat', $config['explicitContentTheme']);
        $this->assertSame('wechat', $config['options']['theme']['current']);
        $this->assertSame('en_US', $config['options']['lang']);
        $this->assertTrue($config['options']['markdown']['sanitize']);

        $rendered = json_decode((string) $widget->render(), true);
        $this->assertSame('ugeek.dcat-admin-vditor::show.vditor', $rendered['view']);
        $this->assertStringContainsString('dcat-vditor-preview--framed', $rendered['data']['wrapperClass']);
        $this->assertStringContainsString('dcat-vditor-preview--mobile', $rendered['data']['wrapperClass']);
        $this->assertStringContainsString('max-width: 390px;', $rendered['data']['wrapperStyle']);
        $this->assertSame("# 公众号文章\n正文内容", $rendered['data']['value']);
    }

    public function testCustomWidthAndLazyToggleAndInvalidWidthRejection(): void
    {
        $widget = VditorPreview::make('hello')
            ->width('640px')
            ->width('0px') // 0 宽度应被拒绝
            ->width('100px; background: url(javascript:alert(1))') // 非法 CSS 注入应被忽略
            ->options(['theme' => ['current' => 'wechat']])
            ->lazy(false);

        $config = $widget->buildPreviewConfig();
        $this->assertFalse($config['lazy']);
        $this->assertSame('wechat', $config['explicitContentTheme']);

        $rendered = json_decode((string) $widget->render(), true);
        $this->assertStringContainsString('max-width: 640px;', $rendered['data']['wrapperStyle']);
        $this->assertStringNotContainsString('max-width: 0px', $rendered['data']['wrapperStyle']);
        $this->assertStringNotContainsString('javascript:', $rendered['data']['wrapperStyle']);
    }
}
