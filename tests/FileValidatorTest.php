<?php

namespace Ugeek\DcatAdminVditor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Ugeek\DcatAdminVditor\Support\FileValidator;

class FileValidatorTest extends TestCase
{
    /** @var string[] */
    protected array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    protected function makeTempUploadedFile(string $content, string $originalName, ?string $mimeType = null): UploadedFile
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'vditor_test_');
        file_put_contents($tmpPath, $content);
        $this->tempFiles[] = $tmpPath;

        return new UploadedFile($tmpPath, $originalName, $mimeType, UPLOAD_ERR_OK, true);
    }

    protected function tinyValidPngBytes(): string
    {
        // 合法的 1x1 透明 PNG 二进制数据
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );
    }

    protected function tinyValidGifBytes(): string
    {
        return (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    }

    public function testValidPngAndGifPassValidation(): void
    {
        $png = $this->makeTempUploadedFile($this->tinyValidPngBytes(), '测试图片.png', 'image/png');
        $res = FileValidator::validate($png, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);

        $this->assertSame('png', $res['extension']);
        $this->assertSame('image/png', $res['mime']);

        $gif = $this->makeTempUploadedFile($this->tinyValidGifBytes(), 'anim.GIF', 'image/gif');
        $resGif = FileValidator::validate($gif, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);

        $this->assertSame('gif', $resGif['extension']);
        $this->assertSame('image/gif', $resGif['mime']);

        // 剪贴板粘贴的无后缀截图（如 blob / image）应基于真实魔数 MIME 自动推断扩展名通过校验
        $pastedBlob = $this->makeTempUploadedFile($this->tinyValidPngBytes(), 'blob', 'image/png');
        $resBlob = FileValidator::validate($pastedBlob, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);

        $this->assertSame('png', $resBlob['extension']);
        $this->assertSame('image/png', $resBlob['mime']);

        // 无后缀恶意 PHP 内容仍必须拦截
        $pastedPhp = $this->makeTempUploadedFile('<?php echo 1; ?>', 'blob', 'image/png');
        $this->expectException(InvalidArgumentException::class);
        FileValidator::validate($pastedPhp, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);
    }

    public function testPhpWebshellIsBlockedEvenIfMisconfiguredInAllowList(): void
    {
        $php = $this->makeTempUploadedFile('<?php system($_GET["c"]); ?>', 'shell.php');

        $this->expectException(InvalidArgumentException::class);
        FileValidator::validate($php, ['php', 'phtml', 'png'], 1024 * 1024);
    }

    public function testPhpDisguisedAsPngIsBlockedByMimeAndImageCheck(): void
    {
        $fakePng = $this->makeTempUploadedFile('<?php echo "pwned"; ?>', 'shell.png', 'image/png');

        $this->expectException(InvalidArgumentException::class);
        FileValidator::validate($fakePng, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);
    }

    public function testPlainTextDisguisedAsJpgIsBlocked(): void
    {
        $fakeJpg = $this->makeTempUploadedFile('not a real jpeg image at all', 'fake.jpg', 'image/jpeg');

        $this->expectException(InvalidArgumentException::class);
        FileValidator::validate($fakeJpg, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);
    }

    public function testSvgIsBlockedByDefaultAndScriptSvgIsBlockedEvenWhenSvgAllowed(): void
    {
        $cleanSvg = $this->makeTempUploadedFile(
            '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>',
            'icon.svg',
            'image/svg+xml'
        );

        // 默认不包含 svg，必须拒绝
        try {
            FileValidator::validate($cleanSvg, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);
            $this->fail('SVG should be rejected under default extensions.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not allowed', $e->getMessage());
        }

        // 显式允许 svg 时，安全 svg 通过
        $ok = FileValidator::validate($cleanSvg, ['svg', 'png'], 1024 * 1024);
        $this->assertSame('svg', $ok['extension']);

        // 显式允许 svg 时，含 script / onload / 命名空间前缀 / 空白实体协议 / foreignObject / XXE / SMIL 的恶意 svg 均必须拦截
        $maliciousSvgs = [
            '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg"><x:script>alert(1)</x:script></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><a xlink:href="java&#x09;script:alert(1)"><rect width="10" height="10"/></a></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><a xlink:href="&#106;avascript:alert(1)"><rect width="10" height="10"/></a></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><iframe srcdoc="x"></iframe></foreignObject></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><set attributeName="onbegin" to="alert(1)"/></svg>',
            '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg">&xxe;</svg>',
            '<?xml-stylesheet type="text/xsl" href="evil.xsl"?><svg xmlns="http://www.w3.org/2000/svg"/>',
        ];

        foreach ($maliciousSvgs as $idx => $payload) {
            $xssSvg = $this->makeTempUploadedFile($payload, "xss_{$idx}.svg", 'image/svg+xml');
            try {
                FileValidator::validate($xssSvg, ['svg'], 1024 * 1024);
                $this->fail("Malicious SVG #{$idx} should have been rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testOversizedAndEmptyFilesAreRejected(): void
    {
        $empty = $this->makeTempUploadedFile('', 'empty.png', 'image/png');
        try {
            FileValidator::validate($empty, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);
            $this->fail('Empty file must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('empty', strtolower($e->getMessage()));
        }

        $png = $this->makeTempUploadedFile($this->tinyValidPngBytes(), 'big.png', 'image/png');
        $this->expectException(InvalidArgumentException::class);
        FileValidator::validate($png, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 10);
    }

    public function testXssPayloadInExtensionIsNeverReflectedInErrorMessage(): void
    {
        $file = $this->makeTempUploadedFile('hello', 'evil.<img src=x onerror=alert(1)>');

        try {
            FileValidator::validate($file, FileValidator::DEFAULT_ALLOWED_EXTENSIONS, 1024 * 1024);
            $this->fail('Malicious extension must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('<img', $e->getMessage());
            $this->assertStringNotContainsString('onerror', $e->getMessage());
        }
    }

    public function testSanitizeDirectoryBlocksTraversalAndNormalizesValidPaths(): void
    {
        $this->assertSame('vditor/images', FileValidator::sanitizeDirectory(''));
        $this->assertSame('articles/2026/cover', FileValidator::sanitizeDirectory('/articles/2026/cover/'));
        $this->assertSame('a_b/c-d', FileValidator::sanitizeDirectory('a_b//./c-d'));

        $badDirs = [
            '../../public',
            'vditor/../../../etc',
            'foo\\..\\bar',
            "vditor/images\0.png",
            "images\n/sub",
            "images\r\n/sub",
            'vditor/bad dir',
            'vditor/;rm -rf',
        ];

        foreach ($badDirs as $bad) {
            try {
                FileValidator::sanitizeDirectory($bad);
                $this->fail("Directory [{$bad}] should have been rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testNormalizeAllowedExtensionsStripsDangerousTypes(): void
    {
        $normalized = FileValidator::normalizeAllowedExtensions('PNG, .jpg, php, phtml, html, js, svgz, xml, xsl, webp, .htaccess');
        $this->assertSame(['png', 'jpg', 'webp'], $normalized);

        // 全部为高危类型时回退到安全默认白名单
        $fallback = FileValidator::normalizeAllowedExtensions(['php', 'html', 'exe']);
        $this->assertSame(FileValidator::DEFAULT_ALLOWED_EXTENSIONS, $fallback);
    }

    public function testSanitizeDisplayFilenamePreservesChineseAndStripsInjectionChars(): void
    {
        $this->assertSame(
            '产品架构图-v2.png',
            FileValidator::sanitizeDisplayFilename('产品架构图 v2.png', 'png')
        );

        $xssName = FileValidator::sanitizeDisplayFilename('"><img src=x onerror=alert(1)>.png', 'png');
        $this->assertStringNotContainsString('<', $xssName);
        $this->assertStringNotContainsString('>', $xssName);
        $this->assertStringNotContainsString('"', $xssName);
        $this->assertStringEndsWith('.png', $xssName);

        $mdBreakout = FileValidator::sanitizeDisplayFilename('evil](javascript:alert(1))[x.png', 'png');
        $this->assertStringNotContainsString('[', $mdBreakout);
        $this->assertStringNotContainsString(']', $mdBreakout);
        $this->assertStringNotContainsString('(', $mdBreakout);
        $this->assertStringNotContainsString(')', $mdBreakout);
        $this->assertStringEndsWith('.png', $mdBreakout);
    }

    public function testGenerateStorageFilenameIsRandomAndSafe(): void
    {
        $a = FileValidator::generateStorageFilename('PNG');
        $b = FileValidator::generateStorageFilename('png');

        $this->assertNotSame($a, $b);
        $this->assertMatchesRegularExpression('/^\d{14}_[a-f0-9]{16}\.png$/', $a);
    }
}
