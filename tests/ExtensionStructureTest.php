<?php

namespace Tomorrowxxy\DcatAdminVditor\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tomorrowxxy\DcatAdminVditor\VditorServiceProvider;

class ExtensionStructureTest extends TestCase
{
    protected string $rootDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rootDir = dirname(__DIR__);
    }

    public function testComposerJsonConformsToDcatAdminStandard(): void
    {
        $composerPath = $this->rootDir.'/composer.json';
        $this->assertFileExists($composerPath);

        $data = json_decode((string) file_get_contents($composerPath), true);
        $this->assertIsArray($data);
        $this->assertSame('tomorrowxxy/dcat-admin-vditor', $data['name'] ?? null);
        $this->assertSame('library', $data['type'] ?? null);
        $this->assertArrayNotHasKey('alias', $data, 'Top-level alias breaks strict Composer 2.x schema; use ServiceProvider::getAlias() instead.');
        $this->assertSame(
            'Tomorrowxxy\\DcatAdminVditor\\VditorServiceProvider',
            $data['extra']['dcat-admin'] ?? null
        );
        $this->assertContains(
            'Tomorrowxxy\\DcatAdminVditor\\VditorServiceProvider',
            $data['extra']['laravel']['providers'] ?? []
        );
        $this->assertSame('src/', $data['autoload']['psr-4']['Tomorrowxxy\\DcatAdminVditor\\'] ?? null);
    }

    public function testVersionFileExistsAndReturnsValidMap(): void
    {
        $versionPath = $this->rootDir.'/version.php';
        $this->assertFileExists($versionPath);

        $versions = require $versionPath;
        $this->assertIsArray($versions);
        $this->assertArrayHasKey('1.0.0', $versions);
        $this->assertNotEmpty($versions['1.0.0']);
    }

    public function testRoutesAndLangFilesExist(): void
    {
        $this->assertFileExists($this->rootDir.'/src/Http/routes.php');
        $this->assertFileExists($this->rootDir.'/resources/lang/zh_CN/vditor.php');
        $this->assertFileExists($this->rootDir.'/resources/lang/en/vditor.php');

        $zh = require $this->rootDir.'/resources/lang/zh_CN/vditor.php';
        $en = require $this->rootDir.'/resources/lang/en/vditor.php';
        $this->assertSame(array_keys($zh), array_keys($en), 'zh_CN and en language keys should stay in sync.');
    }

    public function testBundledVditor401RuntimeAssetsExist(): void
    {
        $requiredAssets = [
            'resources/assets/vditor/LICENSE',
            'resources/assets/vditor/dist/index.min.js',
            'resources/assets/vditor/dist/index.css',
            'resources/assets/vditor/dist/js/lute/lute.min.js',
            'resources/assets/vditor/dist/js/i18n/zh_CN.js',
            'resources/assets/vditor/dist/js/i18n/en_US.js',
            'resources/assets/vditor/dist/js/icons/ant.js',
            'resources/assets/vditor/dist/css/content-theme/light.css',
            'resources/assets/vditor/dist/css/content-theme/dark.css',
            'resources/assets/js/vditor-dcat.js',
            'resources/assets/css/vditor-dcat.css',
        ];

        foreach ($requiredAssets as $relativePath) {
            $this->assertFileExists($this->rootDir.'/'.$relativePath, "Missing required asset: {$relativePath}");
        }

        // 确认内置的是 Vditor 4.0.1
        $bundleContent = (string) file_get_contents($this->rootDir.'/resources/assets/vditor/dist/index.min.js');
        $this->assertStringContainsString('4.0.1', $bundleContent);
    }

    public function testBladeViewsEscapeValueToPreventTextareaBreakoutXss(): void
    {
        $formView = (string) file_get_contents($this->rootDir.'/resources/views/form/vditor.blade.php');
        $showView = (string) file_get_contents($this->rootDir.'/resources/views/show/vditor.blade.php');

        $this->assertStringContainsString('{{ $value }}', $formView);
        $this->assertStringNotContainsString('{!! $value !!}', $formView);

        $this->assertStringContainsString('{{ $value }}', $showView);
        $this->assertStringNotContainsString('{!! $value !!}', $showView);
    }

    public function testServiceProviderDoesNotOverrideFinalBootMethod(): void
    {
        $reflection = new ReflectionClass(VditorServiceProvider::class);

        $this->assertTrue($reflection->hasMethod('init'));
        $this->assertSame(VditorServiceProvider::class, $reflection->getMethod('init')->getDeclaringClass()->getName());

        if ($reflection->hasMethod('boot')) {
            /** @var ReflectionMethod $boot */
            $boot = $reflection->getMethod('boot');
            $this->assertNotSame(
                VditorServiceProvider::class,
                $boot->getDeclaringClass()->getName(),
                'Dcat Admin ServiceProvider::boot() is final and must not be overridden.'
            );
        }
    }
}
