<?php

namespace Ugeek\DcatAdminVditor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Ugeek\DcatAdminVditor\Setting;

class SettingTest extends TestCase
{
    protected function invokeFormatInput(array $input): array
    {
        $setting = new class extends Setting {
            public function __construct()
            {
                // 跳过父类容器初始化以独立测试配置校验逻辑
            }

            protected function trans($key, $replace = [], $locale = null)
            {
                return $key;
            }
        };

        $method = new ReflectionMethod(Setting::class, 'formatInput');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return $method->invoke($setting, $input);
    }

    public function testFormatInputNormalizesValidSettingsAndStripsDangerousExtensions(): void
    {
        $result = $this->invokeFormatInput([
            'cdn'               => 'https://cdn.jsdelivr.net/npm/vditor@4.0.1/dist/',
            'upload_directory'  => '/articles/images/',
            'upload_extensions' => 'jpg, PNG, php, html, webp',
            'height'            => 100,
            'upload_max_size'   => 999,
            'extra_options'     => '{"tab":"\t"}',
        ]);

        $this->assertSame('https://cdn.jsdelivr.net/npm/vditor@4.0.1', $result['cdn']);
        $this->assertSame('articles/images', $result['upload_directory']);
        $this->assertSame('jpg,png,webp', $result['upload_extensions']);
        $this->assertSame(180, $result['height']);
        $this->assertSame(100, $result['upload_max_size']);
        $this->assertSame('{"tab":"\t"}', $result['extra_options']);
    }

    public function testFormatInputRejectsJavascriptCdnUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->invokeFormatInput([
            'cdn' => 'javascript:alert(1)',
        ]);
    }

    public function testFormatInputRejectsDirectoryTraversal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->invokeFormatInput([
            'upload_directory' => '../../public',
        ]);
    }

    public function testFormatInputRejectsInvalidExtraJson(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->invokeFormatInput([
            'extra_options' => '{invalid json',
        ]);
    }

    public function testFormatInputRejectsJsonArrayForExtraOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->invokeFormatInput([
            'extra_options' => '[1, 2, 3]',
        ]);
    }

    public function testFormatInputRejectsProtocolRelativeCdnUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->invokeFormatInput([
            'cdn' => '//evil.example.com/vditor',
        ]);
    }
}
