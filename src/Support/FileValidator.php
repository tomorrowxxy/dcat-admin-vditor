<?php

namespace Ugeek\DcatAdminVditor\Support;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * 后端文件上传安全校验器。
 * 防御任意文件上传、伪造扩展名/MIME、目录穿越、SVG/HTML XSS 载荷及非法文件名注入。
 */
class FileValidator
{
    /**
     * 默认允许上传的安全图片扩展名（默认不含 svg，避免存储型 XSS）。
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
        'ico',
        'avif',
    ];

    /**
     * 永久禁止上传的高危扩展名黑名单，即使用户误配置也会被强制过滤。
     *
     * @var array
     */
    const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht',
        'html', 'htm', 'xhtml', 'shtml', 'mhtml',
        'jsp', 'jspx', 'asp', 'aspx', 'asa', 'asax', 'ashx', 'asmx',
        'exe', 'bat', 'cmd', 'com', 'sh', 'bash', 'zsh', 'cgi', 'pl', 'py', 'rb',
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
        'application/javascript',
        'text/javascript',
        'application/x-javascript',
        'application/x-sh',
        'application/x-shellscript',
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
        'avif' => ['image/avif'],
        'svg'  => ['image/svg+xml'],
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
        'doc'  => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    ];

    /**
     * 需要使用 getimagesize 二次校验真实图像结构的位图扩展名。
     *
     * @var array
     */
    const RASTER_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /**
     * 净化并校验上传子目录，防止目录穿越与非法路径注入。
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

        if (strpos($directory, "\0") !== false) {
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

            if (! preg_match('/^[A-Za-z0-9_-]+$/', $segment)) {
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
            if ($ext === '' || ! preg_match('/^[a-z0-9]+$/', $ext)) {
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

        $allowedExtensions = self::normalizeAllowedExtensions($allowedExtensions);
        $clientExt = strtolower(trim((string) $file->getClientOriginalExtension()));

        if ($clientExt === '' || ! preg_match('/^[a-z0-9]{1,20}$/', $clientExt) || in_array($clientExt, self::DANGEROUS_EXTENSIONS, true)) {
            throw new InvalidArgumentException('File type is not allowed.');
        }

        if (! in_array($clientExt, $allowedExtensions, true)) {
            throw new InvalidArgumentException("File extension [.{$clientExt}] is not allowed.");
        }

        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new InvalidArgumentException('Uploaded temporary file cannot be read.');
        }

        $mime = strtolower((string) $file->getMimeType());
        if ($mime === '' || in_array($mime, self::DANGEROUS_MIMES, true)) {
            throw new InvalidArgumentException('Detected dangerous or unsupported file MIME type.');
        }

        if (isset(self::EXTENSION_MIME_MAP[$clientExt])) {
            if (! in_array($mime, self::EXTENSION_MIME_MAP[$clientExt], true)) {
                $safeMime = preg_replace('/[^a-z0-9\/\.\+\-]/', '', $mime);
                throw new InvalidArgumentException("File content MIME [{$safeMime}] does not match extension [.{$clientExt}].");
            }
        }

        // 对常见位图文件校验真实图像头部尺寸，防止伪造图片后缀上传恶意文本
        if (in_array($clientExt, self::RASTER_IMAGE_EXTENSIONS, true)) {
            $imageInfo = @getimagesize($realPath);
            if ($imageInfo === false || empty($imageInfo[0]) || empty($imageInfo[1])) {
                throw new InvalidArgumentException('Invalid image file content.');
            }
        }

        // 若显式放开 SVG 上传，深度检测并拦截脚本、事件处理器、危险标签、实体/XSL 注入与危险 URI 协议
        if ($clientExt === 'svg') {
            $svgContent = (string) @file_get_contents($realPath);
            $decodedSvg = html_entity_decode($svgContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $checkTargets = [$svgContent, $decodedSvg];
            $svgDangerPattern = '/<\s*(script|foreignObject|iframe|object|embed|applet|handler)\b'
                .'|<!\s*(ENTITY|DOCTYPE)\b'
                .'|<\?\s*xml-stylesheet\b'
                .'|\bon[a-z]+\s*='
                .'|(?:java|vb)script\s*:'
                .'|data\s*:\s*(?:text\/html|image\/svg)/i';

            foreach ($checkTargets as $target) {
                if (preg_match($svgDangerPattern, $target)) {
                    throw new InvalidArgumentException('SVG file contains potentially unsafe script content.');
                }
            }
        }

        return [
            'extension' => $clientExt,
            'mime'      => $mime,
        ];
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

        // 截断过长文件名（保留扩展名）
        if (mb_strlen($name, 'UTF-8') > 100) {
            $dotPos = mb_strrpos($name, '.', 0, 'UTF-8');
            if ($dotPos !== false && $dotPos > 0) {
                $suffix = mb_substr($name, $dotPos, null, 'UTF-8');
                $prefix = mb_substr($name, 0, max(1, 100 - mb_strlen($suffix, 'UTF-8')), 'UTF-8');
                $name = $prefix.$suffix;
            } else {
                $name = mb_substr($name, 0, 100, 'UTF-8');
            }
        }

        // 确保展示文件名以真实安全扩展名结尾（Vditor 依赖 succMap 键后缀判断插入 <img> / <audio> / <a>）
        if ($ext !== '' && ! preg_match('/\.'.preg_quote($ext, '/').'$/i', $name)) {
            $name .= '.'.$ext;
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
}
