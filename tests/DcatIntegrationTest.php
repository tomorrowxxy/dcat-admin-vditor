<?php

namespace Tomorrowxxy\DcatAdminVditor\Tests;

use Dcat\Admin\Admin;
use PHPUnit\Framework\TestCase;
use Tomorrowxxy\DcatAdminVditor\Form\Field\Vditor;
use Tomorrowxxy\DcatAdminVditor\VditorServiceProvider;

/**
 * 集成验证：
 * 验证扩展包目录符合 Dcat Admin Manager::checkFiles 规则，以及 Blade 渲染输出可被 DOM 解析器安全解析。
 */
class DcatIntegrationTest extends TestCase
{
    public function testExtensionDirectoryMatchesDcatManagerCheckFilesRules(): void
    {
        $rootDir = dirname(__DIR__);

        $this->assertDirectoryExists($rootDir.'/src');
        $this->assertFileExists($rootDir.'/composer.json');
        $this->assertFileExists($rootDir.'/version.php');

        $composer = json_decode((string) file_get_contents($rootDir.'/composer.json'), true);
        $this->assertIsArray($composer);
        $this->assertSame('tomorrowxxy/dcat-admin-vditor', $composer['name'] ?? null);
        $this->assertSame(VditorServiceProvider::class, $composer['extra']['dcat-admin'] ?? null);
        $this->assertArrayNotHasKey('dcat/laravel-admin', $composer['require'] ?? []);
        $this->assertArrayNotHasKey('dcat/laravel-admin', $composer['require-dev'] ?? []);
        $this->assertArrayNotHasKey('illuminate/http', $composer['require-dev'] ?? []);
        $this->assertArrayNotHasKey('illuminate/support', $composer['require-dev'] ?? []);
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

        // 确认脚本被正确包裹为 Dcat.init(...) 且未提前闭合脚本
        $this->assertStringContainsString("Dcat.init('#form-1 .dcat-vditor-field.field_content._normal_'", $resolved['script']);
        $this->assertStringContainsString('window.DcatVditor.mount($this[0],', $resolved['script']);
        $this->assertStringNotContainsString('</script>', $resolved['script']);
    }
}
