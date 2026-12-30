<?php

namespace Tomorrowxxy\DcatAdminVditor\Tests;

use Dcat\Admin\Admin;
use Dcat\Admin\Extend\Manager;
use Dcat\Admin\Layout\Asset;
use Dcat\Admin\Support\Composer;
use Dcat\Admin\Support\Context;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tomorrowxxy\DcatAdminVditor\Form\Field\Vditor;
use Tomorrowxxy\DcatAdminVditor\VditorServiceProvider;

/**
 * 基于真实 Dcat Admin 核心类的集成验证：
 * 验证扩展包结构通过 Manager::checkFiles 校验，以及 Blade 渲染输出可被 Admin::resolveHtml 无损解析。
 */
class DcatIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $app = new Container();
        $app->instance('files', new Filesystem());
        $app->instance('admin.context', new Context());
        $app->instance('admin.asset', new Asset());
        Container::setInstance($app);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testDcatManagerCheckFilesAcceptsThisExtensionDirectory(): void
    {
        $rootDir = dirname(__DIR__);

        $composerProperty = Composer::parse($rootDir.'/composer.json');
        $this->assertSame('tomorrowxxy/dcat-admin-vditor', $composerProperty->name);
        $this->assertSame(VditorServiceProvider::class, $composerProperty->get('extra.dcat-admin'));

        $manager = new Manager(Container::getInstance());
        $checkFiles = new ReflectionMethod(Manager::class, 'checkFiles');
        if (PHP_VERSION_ID < 80100) {
            $checkFiles->setAccessible(true);
        }

        $this->assertTrue(
            $checkFiles->invoke($manager, $rootDir),
            'Dcat Admin Manager::checkFiles() must accept this extension directory.'
        );
    }

    public function testDcatResolveHtmlParsesFormTemplateSafelyWithXssPayloads(): void
    {
        $maliciousMarkdown = "# Hello\n</textarea><script>alert('xss')</script>\n```html\n<div>test</div>\n```";
        $vditorConfigJson = Vditor::encodeSafeJson([
            'options' => [
                'placeholder' => '</script><script>alert(2)</script>',
                'cdn'         => '/vendor/dcat-admin-extensions/tomorrowxxy/dcat-admin-vditor/vditor',
            ],
            'themeMode' => 'auto',
            'readOnly'  => false,
            'disabled'  => false,
        ]);

        // 模拟 Blade 渲染后的实际 HTML（对应 resources/views/form/vditor.blade.php）
        $renderedBlade = sprintf(
            '<div class="form-group row"><label class="col-md-2 control-label">Content</label>'
            .'<div class="col-md-8">'
            .'<div class="dcat-vditor-field field_content _normal_">'
            .'<div class="dcat-vditor-container"></div>'
            .'<textarea class="dcat-vditor-textarea d-none" name="content">%s</textarea>'
            .'</div>'
            .'</div></div>'
            .'<script require="@tomorrowxxy.dcat-admin-vditor" init="#form-1 .dcat-vditor-field.field_content._normal_">'
            .'if (window.DcatVditor) { window.DcatVditor.mount($this[0], %s); }'
            .'</script>',
            htmlspecialchars($maliciousMarkdown, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $vditorConfigJson
        );

        $resolved = Admin::resolveHtml($renderedBlade, ['runScript' => false]);

        // 确认恶意 Markdown 未逃逸 textarea，未在 HTML 中出现裸 <script>
        $this->assertStringNotContainsString('<script>', $resolved['html']);
        $this->assertStringContainsString('&lt;/textarea&gt;&lt;script&gt;', $resolved['html']);

        // 确认 Dcat::resolveScript 正确包裹为 Dcat.init(...) 且未提前闭合脚本
        $this->assertStringContainsString("Dcat.init('#form-1 .dcat-vditor-field.field_content._normal_'", $resolved['script']);
        $this->assertStringContainsString('window.DcatVditor.mount($this[0],', $resolved['script']);
        $this->assertStringNotContainsString('</script>', $resolved['script']);
    }
}
