<?php

namespace Ugeek\DcatAdminVditor\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * 后端文件上传安全校验器。
 * 防御任意文件上传、伪造扩展名/MIME、目录穿越、SVG XSS/XXE 载荷及非法文件名注入。
 */
class FileValidator
{
    /**
     * 默认允许上传的安全图片扩展名（与 Vditor 4.0.1 内置图片插入后缀保持一致，不含 svg/ico/avif）。
     *
     * @var array
     */
    const DEFAULT_ALLOWED_EXTENSIONS = [
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
        'bmp',
    ];

    /**
     * 永久禁止上传的高危扩展名黑名单，即使用户误配置也会被强制过滤。
     *
     * @var array
     */
    const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php1', 'php2', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'phpt', 'phtm', 'inc',
        'html', 'htm', 'xhtml', 'xht', 'shtml', 'mhtml', 'mht', 'hta',
        'xml', 'xsl', 'xslt', 'svgz',
        'jsp', 'jspx', 'asp', 'aspx', 'asa', 'asax', 'ashx', 'asmx', 'cfm',
        'exe', 'bat', 'cmd', 'com', 'sh', 'bash', 'zsh', 'cgi', 'pl', 'py', 'rb', 'scr', 'jnlp', 'swf', 'wasm',
        'dll', 'so', 'msi', 'vbs', 'ps1', 'jar', 'war',
        'js', 'mjs', 'cjs',
        'htaccess', 'htpasswd', 'ini', 'env',
    ];

    /**
     * 高危 MIME 类型黑名单（基于文件魔数检测）。
     *
     * @var array
     */
    const DANGEROUS_MIMES = [
        'text/x-php',
        'application/x-php',
        'application/x-httpd-php',
        'application/x-httpd-php-source',
        'text/html',
        'application/xhtml+xml',
        'text/xml',
        'application/xml',
        'application/xslt+xml',
        'application/javascript',
        'text/javascript',
        'application/x-javascript',
        'application/x-sh',
        'application/x-shellscript',
        'text/x-shellscript',
        'text/x-python',
        'text/x-perl',
        'text/x-ruby',
        'application/x-executable',
        'application/x-dosexec',
        'application/x-msdownload',
        'application/x-sharedlib',
    ];

    /**
     * 常见安全扩展名与合法 MIME 映射表。
     *
     * @var array
     */
    const EXTENSION_MIME_MAP = [
        'jpg'  => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp', 'image/x-windows-bmp'],
        'ico'  => ['image/x-icon', 'image/vnd.microsoft.icon'],
        'avif' => ['image/avif', 'image/heif'],
        'svg'  => ['image/svg+xml', 'image/svg'],
        'mp3'  => ['audio/mpeg', 'audio/mp3'],
        'wav'  => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'ogg'  => ['audio/ogg', 'video/ogg', 'application/ogg'],
        'm4a'  => ['audio/mp4', 'audio/x-m4a'],
        'mp4'  => ['video/mp4'],
        'webm' => ['video/webm', 'audio/webm'],
        'pdf'  => ['application/pdf'],
        'txt'  => ['text/plain'],
        'md'   => ['text/plain', 'text/markdown', 'text/x-markdown'],
        'csv'  => ['text/plain', 'text/csv', 'application/csv'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        'doc'  => ['application/msword', 'application/cdfv2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel', 'application/cdfv2', 'application/x-ole-storage'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/cdfv2', 'application/x-ole-storage'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    ];

    /**
     * 需要使用 getimagesize 二次校验真实图像结构的位图扩展名。
     *
     * @var array
     */
    const RASTER_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /**
     * SVG 禁止出现的高危元素名（小写，校验时忽略 XML 命名空间前缀）。
     *
     * @var array
     */
    const SVG_FORBIDDEN_TAGS = [
        'script', 'foreignobject', 'iframe', 'object', 'embed', 'applet',
        'handler', 'animate', 'animatemotion', 'animatetransform', 'set',
        'use', 'link', 'meta', 'base', 'style',
    ];

    /**
     * 无扩展名粘贴文件按真实 MIME 反推安全扩展名的映射表。
     *
     * @var array
     */
    const MIME_TO_DEFAULT_EXTENSION = [
        'image/jpeg'      => 'jpg',
        'image/pjpeg'     => 'jpg',
        'image/png'       => 'png',
        'image/gif'       => 'gif',
        'image/webp'      => 'webp',
        'image/bmp'       => 'bmp',
        'image/x-ms-bmp'  => 'bmp',
        'image/x-windows-bmp' => 'bmp',
        'image/x-icon'    => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'image/avif'      => 'avif',
        'image/svg+xml'   => 'svg',
        'image/svg'       => 'svg',
        'application/pdf' => 'pdf',
        'audio/mpeg'      => 'mp3',
        'audio/wav'       => 'wav',
        'video/mp4'       => 'mp4',
        'video/webm'      => 'webm',
    ];

    /**
     * 净化并校验上传子目录，防止目录穿越、换行符注入与非法路径字符。
     *
     * @param  string|null  $directory
     * @param  string  $default
     * @return string
     */
    public static function sanitizeDirectory(?string $directory, string $default = 'vditor/images'): string
    {
        $directory = trim((string) $directory);
        if ($directory === '') {
            $directory = $default;
        }

        if (strpos($directory, "\0") !== false || preg_match('/[\r\n]/', $directory)) {
            throw new InvalidArgumentException('Invalid upload directory.');
        }

        $normalized = str_replace('\\', '/', $directory);
        $segments = explode('/', $normalized);
        $cleanSegments = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new InvalidArgumentException('Directory traversal is not allowed.');
            }

            // 使用 \z 严格锚定字符串结尾，避免 PCRE $ 匹配尾随换行符
            if (! preg_match('/^[A-Za-z0-9_-]+\z/', $segment)) {
                throw new InvalidArgumentException('Upload directory contains unsupported characters.');
            }

            $cleanSegments[] = $segment;
        }

        if (empty($cleanSegments)) {
            return trim($default, '/');
        }

        return implode('/', $cleanSegments);
    }

    /**
     * 标准化允许上传的扩展名白名单，自动剔除高危扩展名。
     *
     * @param  array|string|null  $extensions
     * @return array
     */
    public static function normalizeAllowedExtensions($extensions): array
    {
        if (is_string($extensions)) {
            $extensions = preg_split('/[\s,|;]+/', $extensions, -1, PREG_SPLIT_NO_EMPTY);
        }

        if (! is_array($extensions)) {
            return self::DEFAULT_ALLOWED_EXTENSIONS;
        }

        $result = [];
        foreach ($extensions as $ext) {
            $ext = strtolower(ltrim(trim((string) $ext), '.'));
            if ($ext === '' || ! preg_match('/^[a-z0-9]+\z/', $ext)) {
                continue;
            }
            if (in_array($ext, self::DANGEROUS_EXTENSIONS, true)) {
                continue;
            }
            $result[] = $ext;
        }

        $result = array_values(array_unique($result));

        return $result ?: self::DEFAULT_ALLOWED_EXTENSIONS;
    }

    /**
     * 将允许的扩展名转换为前端 input accept 属性字符串。
     *
     * @param  array  $extensions
     * @return string
     */
    public static function toAcceptString(array $extensions): string
    {
        $extensions = self::normalizeAllowedExtensions($extensions);

        return implode(',', array_map(function (string $ext) {
            return '.'.$ext;
        }, $extensions));
    }

    /**
     * 对上传文件执行全面安全校验。
     *
     * @param  UploadedFile  $file
     * @param  array  $allowedExtensions
     * @param  int  $maxSizeBytes
     * @return array{extension: string, mime: string}
     */
    public static function validate(UploadedFile $file, array $allowedExtensions, int $maxSizeBytes): array
    {
        if (! $file->isValid()) {
            throw new InvalidArgumentException('Uploaded file is invalid.');
        }

        $size = (int) $file->getSize();
        if ($size <= 0) {
            throw new InvalidArgumentException('Uploaded file is empty.');
        }

        if ($size > $maxSizeBytes) {
            $maxMb = round($maxSizeBytes / 1024 / 1024, 2);
            throw new InvalidArgumentException("File exceeds maximum allowed size ({$maxMb}MB).");
        }

        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new InvalidArgumentException('Uploaded temporary file cannot be read.');
        }

        $mime = strtolower((string) $file->getMimeType());
        if ($mime === '' || in_array($mime, self::DANGEROUS_MIMES, true)) {
            throw new InvalidArgumentException('Detected dangerous or unsupported file MIME type.');
        }

        $allowedExtensions = self::normalizeAllowedExtensions($allowedExtensions);
        $clientExt = strtolower(trim((string) $file->getClientOriginalExtension()));

        // 兼容剪贴板无后缀截图（如 blob / image）：基于真实魔数 MIME 反推安全扩展名
        if ($clientExt === '') {
            $clientExt = self::inferExtensionFromMime($mime, $file);
        }

        if ($clientExt === '' || ! preg_match('/^[a-z0-9]{1,20}\z/', $clientExt) || in_array($clientExt, self::DANGEROUS_EXTENSIONS, true)) {
            throw new InvalidArgumentException('File type is not allowed.');
        }

        if (! in_array($clientExt, $allowedExtensions, true)) {
            throw new InvalidArgumentException("File extension [.{$clientExt}] is not allowed.");
        }

        if (isset(self::EXTENSION_MIME_MAP[$clientExt])) {
            if (! in_array($mime, self::EXTENSION_MIME_MAP[$clientExt], true)) {
                $safeMime = preg_replace('/[^a-z0-9\/\.\+\-]/', '', $mime);
                throw new InvalidArgumentException("File content MIME [{$safeMime}] does not match extension [.{$clientExt}].");
            }
        } else {
            // 未在映射表登记的自定义扩展名，严禁伪装为 SVG 或宽泛二进制流
            if (in_array($mime, ['image/svg+xml', 'image/svg', 'application/octet-stream'], true)) {
                throw new InvalidArgumentException('Detected unsupported file MIME type.');
            }
        }

        // 对常见位图文件校验真实图像头部尺寸，防止伪造图片后缀上传恶意文本
        if (in_array($clientExt, self::RASTER_IMAGE_EXTENSIONS, true)) {
            $imageInfo = @getimagesize($realPath);
            if ($imageInfo === false || empty($imageInfo[0]) || empty($imageInfo[1])) {
                throw new InvalidArgumentException('Invalid image file content.');
            }
        }

        // 若显式放开 SVG 上传，使用 DOMDocument 严格解析与深度安全校验
        if ($clientExt === 'svg') {
            self::validateSvgFile($realPath);
        }

        return [
            'extension' => $clientExt,
            'mime'      => $mime,
        ];
    }

    /**
     * 基于真实 MIME 类型（优先安全映射表，再回退 guessExtension）推断无后缀文件的扩展名。
     *
     * @param  string  $mime
     * @param  UploadedFile  $file
     * @return string
     */
    protected static function inferExtensionFromMime(string $mime, UploadedFile $file): string
    {
        if (isset(self::MIME_TO_DEFAULT_EXTENSION[$mime])) {
            return self::MIME_TO_DEFAULT_EXTENSION[$mime];
        }

        if (method_exists($file, 'guessExtension')) {
            $guessed = strtolower(trim((string) $file->guessExtension()));
            if ($guessed === 'jpeg') {
                return 'jpg';
            }

            return $guessed;
        }

        return '';
    }

    /**
     * 使用 DOMDocument 严格校验 SVG：拦截 XML 实体/DOCTYPE/XSL、命名空间前缀绕过、高危标签、事件属性与空白实体协议绕过。
     *
     * @param  string  $realPath
     * @return void
     */
    protected static function validateSvgFile(string $realPath): void
    {
        $svgContent = (string) @file_get_contents($realPath);
        if ($svgContent === '') {
            throw new InvalidArgumentException('SVG file is empty.');
        }

        // 先在原文层拦截 DOCTYPE / ENTITY / xml-stylesheet，杜绝 XXE 与 XSL 注入
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b|<\?\s*xml-stylesheet\b/i', $svgContent)) {
            throw new InvalidArgumentException('SVG file contains disallowed XML declarations.');
        }

        $dom = new DOMDocument();
        $prevUseErrors = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($svgContent, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (! $loaded || ! $dom->documentElement || strtolower((string) $dom->documentElement->localName) !== 'svg') {
            throw new InvalidArgumentException('Invalid SVG XML structure.');
        }

        self::inspectSvgNode($dom->documentElement);
    }

    /**
     * 递归遍历 SVG DOM 树，检查所有元素名（去命名空间前缀）、属性名与规范化后的属性值。
     *
     * @param  DOMNode  $node
     * @return void
     */
    protected static function inspectSvgNode(DOMNode $node): void
    {
        if ($node->nodeType === XML_PI_NODE || $node->nodeType === XML_DOCUMENT_TYPE_NODE) {
            throw new InvalidArgumentException('SVG file contains disallowed XML node.');
        }

        if ($node instanceof DOMElement) {
            $localName = strtolower((string) $node->localName);
            if (in_array($localName, self::SVG_FORBIDDEN_TAGS, true)) {
                throw new InvalidArgumentException('SVG file contains potentially unsafe element.');
            }

            if ($node->hasAttributes()) {
                foreach ($node->attributes as $attr) {
                    $attrLocalName = strtolower((string) $attr->localName);
                    if (strpos($attrLocalName, 'on') === 0) {
                        throw new InvalidArgumentException('SVG file contains potentially unsafe event handler.');
                    }

                    // 解码实体并剔除 ASCII 控制字符和空白后检查危险协议（防范 java&#x09;script: 等绕过）
                    $decodedVal = html_entity_decode((string) $attr->value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $compactVal = strtolower((string) preg_replace('/[\x00-\x20\x7F]+/', '', $decodedVal));
                    if (
                        strpos($compactVal, 'javascript:') !== false
                        || strpos($compactVal, 'vbscript:') !== false
                        || strpos($compactVal, 'data:text/html') !== false
                        || strpos($compactVal, 'data:image/svg') !== false
                        || strpos($compactVal, 'data:application/xhtml') !== false
                        || strpos($compactVal, 'data:text/xml') !== false
                    ) {
                        throw new InvalidArgumentException('SVG file contains potentially unsafe URI protocol.');
                    }
                }
            }
        }

        if ($node->hasChildNodes()) {
            foreach ($node->childNodes as $child) {
                self::inspectSvgNode($child);
            }
        }
    }

    /**
     * 净化返回给前端 succMap 展示用的文件名（保留中文，过滤可能破坏 Markdown/HTML 属性的字符）。
     *
     * @param  string  $originalName
     * @param  string  $fallbackExt
     * @return string
     */
    public static function sanitizeDisplayFilename(string $originalName, string $fallbackExt = ''): string
    {
        $name = str_replace('\\', '/', $originalName);
        $name = basename($name);

        // 移除控制字符及可能引发 Markdown / HTML 属性注入的特殊符号
        $name = preg_replace('/[\x00-\x1F\x7F<>"\'\\\\`\[\]\(\)#]/u', '', $name);
        $name = preg_replace('/\s+/u', '-', trim((string) $name));
        $name = ltrim((string) $name, '.');

        $ext = strtolower(ltrim($fallbackExt, '.'));
        if ($name === '' || $name === $ext) {
            $base = 'file';
            return $ext !== '' ? $base.'.'.$ext : $base;
        }

        // 确保展示文件名以真实安全扩展名结尾（Vditor 依赖 succMap 键后缀判断插入 <img> / <audio> / <a>）
        if ($ext !== '' && ! preg_match('/\.'.preg_quote($ext, '/').'\z/i', $name)) {
            $name .= '.'.$ext;
        }

        // 截断过长文件名，确保最终长度严格不超过 100 字符（兼容无 ext-mbstring 环境）
        if (self::strLen($name) > 100) {
            $dotPos = self::strRpos($name, '.');
            if ($dotPos !== false && $dotPos > 0) {
                $suffix = self::strSub($name, $dotPos);
                if (self::strLen($suffix) <= 21) {
                    $prefix = self::strSub($name, 0, max(1, 100 - self::strLen($suffix)));
                    $name = $prefix.$suffix;
                } else {
                    $name = self::strSub($name, 0, 100);
                }
            } else {
                $name = self::strSub($name, 0, 100);
            }
        }

        return $name;
    }

    /**
     * 生成不可预测的安全存储文件名。
     *
     * @param  string  $extension
     * @return string
     */
    public static function generateStorageFilename(string $extension): string
    {
        $ext = strtolower(ltrim(trim($extension), '.'));

        return date('YmdHis').'_'.bin2hex(random_bytes(8)).($ext !== '' ? '.'.$ext : '');
    }

    /**
     * @param  string  $str
     * @return int
     */
    protected static function strLen(string $str): int
    {
        return function_exists('mb_strlen') ? mb_strlen($str, 'UTF-8') : strlen($str);
    }

    /**
     * @param  string  $haystack
     * @param  string  $needle
     * @return int|false
     */
    protected static function strRpos(string $haystack, string $needle)
    {
        return function_exists('mb_strrpos') ? mb_strrpos($haystack, $needle, 0, 'UTF-8') : strrpos($haystack, $needle);
    }

    /**
     * @param  string  $str
     * @param  int  $start
     * @param  int|null  $length
     * @return string
     */
    protected static function strSub(string $str, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($str, $start, $length, 'UTF-8');
        }

        return $length === null ? substr($str, $start) : substr($str, $start, $length);
    }
}
