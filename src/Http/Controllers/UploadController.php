<?php

namespace Ugeek\DcatAdminVditor\Http\Controllers;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Ugeek\DcatAdminVditor\Support\FileValidator;
use Ugeek\DcatAdminVditor\Support\UploadPayload;
use Ugeek\DcatAdminVditor\VditorServiceProvider;
use Throwable;

/**
 * Vditor 安全文件上传控制器。
 */
class UploadController
{
    /**
     * 单次请求允许上传的最大文件数，防止 DoS 滥用。
     */
    const MAX_FILES_PER_REQUEST = 20;

    /**
     * 处理 Vditor 上传请求（兼容单文件与 file[] 多文件上传）。
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function upload(Request $request): JsonResponse
    {
        $uploadConfig = $this->resolveUploadConfig($request);
        if ($uploadConfig instanceof JsonResponse) {
            return $uploadConfig;
        }

        $files = $this->extractUploadedFiles($request);
        if (empty($files)) {
            return $this->vditorResponse(1, $this->trans('upload_no_file', 'No file uploaded.'), [], [], 422);
        }

        if (count($files) > self::MAX_FILES_PER_REQUEST) {
            return $this->vditorResponse(
                1,
                $this->trans('upload_too_many_files', 'Too many files uploaded at once.'),
                [],
                [],
                422
            );
        }

        $diskName = $uploadConfig['disk'];
        $disks = (array) config('filesystems.disks', []);
        if (! array_key_exists($diskName, $disks)) {
            return $this->vditorResponse(1, $this->trans('upload_invalid_disk', 'Invalid storage disk configuration.'), [], [], 400);
        }

        try {
            $directory = FileValidator::sanitizeDirectory($uploadConfig['dir']);
        } catch (InvalidArgumentException $e) {
            return $this->vditorResponse(1, $e->getMessage(), [], [], 400);
        }

        /** @var Filesystem|\Illuminate\Filesystem\FilesystemAdapter $storage */
        $storage = Storage::disk($diskName);
        $allowedExtensions = FileValidator::normalizeAllowedExtensions($uploadConfig['extensions']);
        $maxSizeBytes = max(1024, (int) $uploadConfig['max_size']);

        $succMap = [];
        $errFiles = [];
        $errorMessages = [];

        foreach ($files as $file) {
            $originalName = (string) $file->getClientOriginalName();
            $displayName = FileValidator::sanitizeDisplayFilename($originalName);

            try {
                $validated = FileValidator::validate($file, $allowedExtensions, $maxSizeBytes);
                $safeDisplayName = FileValidator::sanitizeDisplayFilename($originalName, $validated['extension']);
                $uniqueDisplayName = $this->ensureUniqueKey($succMap, $safeDisplayName);

                $storedName = FileValidator::generateStorageFilename($validated['extension']);
                $storedPath = $storage->putFileAs($directory, $file, $storedName);

                if ($storedPath === false) {
                    throw new InvalidArgumentException($this->trans('upload_failed', 'Failed to store uploaded file.'));
                }

                $succMap[$uniqueDisplayName] = $storage->url(ltrim((string) $storedPath, '/'));
            } catch (Throwable $e) {
                $errFiles[] = $displayName;
                $errorMessages[] = $e->getMessage();
            }
        }

        $code = empty($succMap) ? 1 : 0;
        $msg = empty($errorMessages) ? '' : implode('; ', array_unique($errorMessages));
        // 净化返回消息中的 HTML 特殊字符，防止 Vditor tip innerHTML 渲染时触发 DOM XSS
        $msg = htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return $this->vditorResponse($code, $msg, $succMap, $errFiles, 200);
    }

    /**
     * 解析并校验上传配置：优先验证服务端 HMAC 签名载荷，绝不信任客户端直接传递的 disk / dir / max_size / extensions。
     *
     * @param  Request  $request
     * @return array|JsonResponse
     */
    protected function resolveUploadConfig(Request $request)
    {
        $token = $request->input('_vditor_payload');

        if ($token !== null && $token !== '') {
            try {
                $secret = UploadPayload::resolveSecret();
                $payload = UploadPayload::verify((string) $token, $secret);
            } catch (Throwable $e) {
                $payload = null;
            }

            if ($payload === null) {
                return $this->vditorResponse(
                    1,
                    $this->trans('upload_invalid_signature', 'Upload signature is invalid or expired. Please refresh the page.'),
                    [],
                    [],
                    403
                );
            }

            // 全局关闭上传时，拦截此前签发的旧令牌（除非字段代码显式 force_enable）
            if (! $this->settingBool('upload_enable', true) && empty($payload['force_enable'])) {
                return $this->vditorResponse(
                    1,
                    $this->trans('upload_disabled', 'File upload is disabled.'),
                    [],
                    [],
                    403
                );
            }

            return [
                'disk'       => (string) ($payload['disk'] ?? $this->defaultDisk()),
                'dir'        => (string) ($payload['dir'] ?? $this->defaultDirectory()),
                'max_size'   => (int) ($payload['max_size'] ?? $this->defaultMaxSizeBytes()),
                'extensions' => $payload['extensions'] ?? $this->defaultExtensions(),
            ];
        }

        // 未携带签名载荷时，仅允许在全局启用上传的情况下使用服务端配置默认值
        if (! $this->settingBool('upload_enable', true)) {
            return $this->vditorResponse(
                1,
                $this->trans('upload_disabled', 'File upload is disabled.'),
                [],
                [],
                403
            );
        }

        return [
            'disk'       => $this->defaultDisk(),
            'dir'        => $this->defaultDirectory(),
            'max_size'   => $this->defaultMaxSizeBytes(),
            'extensions' => $this->defaultExtensions(),
        ];
    }

    /**
     * 提取请求中的所有上传文件（兼容 file[] 与 file）。
     *
     * @param  Request  $request
     * @return UploadedFile[]
     */
    protected function extractUploadedFiles(Request $request): array
    {
        $raw = $request->file('file');
        if ($raw === null) {
            return [];
        }

        $items = is_array($raw) ? $raw : [$raw];
        $files = [];

        foreach ($items as $item) {
            if ($item instanceof UploadedFile) {
                $files[] = $item;
            }
        }

        return $files;
    }

    /**
     * 避免同批次上传同名文件导致 succMap 键覆盖。
     *
     * @param  array  $succMap
     * @param  string  $displayName
     * @return string
     */
    protected function ensureUniqueKey(array $succMap, string $displayName): string
    {
        if (! array_key_exists($displayName, $succMap)) {
            return $displayName;
        }

        $dotPos = strrpos($displayName, '.');
        $base = $dotPos !== false ? substr($displayName, 0, $dotPos) : $displayName;
        $ext = $dotPos !== false ? substr($displayName, $dotPos) : '';

        $index = 1;
        while (array_key_exists($candidate = $base.'-'.$index.$ext, $succMap)) {
            $index++;
        }

        return $candidate;
    }

    /**
     * 构造符合 Vditor 规范的 JSON 响应。
     *
     * @param  int  $code
     * @param  string  $msg
     * @param  array  $succMap
     * @param  array  $errFiles
     * @param  int  $status
     * @return JsonResponse
     */
    protected function vditorResponse(int $code, string $msg, array $succMap, array $errFiles, int $status = 200): JsonResponse
    {
        return response()->json([
            'msg'  => $msg,
            'code' => $code,
            'data' => [
                'errFiles' => array_values($errFiles),
                'succMap'  => empty($succMap) ? (object) [] : $succMap,
            ],
        ], $status);
    }

    /**
     * @return string
     */
    protected function defaultDisk(): string
    {
        $disk = trim((string) $this->setting('upload_disk', ''));

        return $disk !== '' ? $disk : (string) config('admin.upload.disk', 'admin');
    }

    /**
     * @return string
     */
    protected function defaultDirectory(): string
    {
        $dir = trim((string) $this->setting('upload_directory', ''));

        return $dir !== '' ? $dir : 'vditor/images';
    }

    /**
     * @return int
     */
    protected function defaultMaxSizeBytes(): int
    {
        $mb = (float) $this->setting('upload_max_size', 10);
        $mb = $mb > 0 ? $mb : 10;

        return (int) round($mb * 1024 * 1024);
    }

    /**
     * @return array
     */
    protected function defaultExtensions(): array
    {
        return FileValidator::normalizeAllowedExtensions(
            $this->setting('upload_extensions', FileValidator::DEFAULT_ALLOWED_EXTENSIONS)
        );
    }

    /**
     * 安全读取扩展配置（兼容脱离 Dcat 容器的单元测试场景）。
     *
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */
    protected function setting(string $key, $default = null)
    {
        try {
            $value = VditorServiceProvider::setting($key);
            return $value === null ? $default : $value;
        } catch (Throwable $e) {
            return $default;
        }
    }

    /**
     * @param  string  $key
     * @param  bool  $default
     * @return bool
     */
    protected function settingBool(string $key, bool $default = true): bool
    {
        $value = $this->setting($key, $default);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * 安全读取扩展语言包。
     *
     * @param  string  $key
     * @param  string  $fallback
     * @return string
     */
    protected function trans(string $key, string $fallback): string
    {
        try {
            $translated = VditorServiceProvider::trans('vditor.'.$key);
            if (is_string($translated) && $translated !== '' && strpos($translated, '::vditor.') === false) {
                return $translated;
            }
        } catch (Throwable $e) {
        }

        return $fallback;
    }
}
