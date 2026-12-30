<?php

namespace Ugeek\DcatAdminVditor\Http\Controllers;

use Dcat\Admin\Admin;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;
use Ugeek\DcatAdminVditor\Support\FileValidator;
use Ugeek\DcatAdminVditor\Support\RemoteImageFetcher;
use Ugeek\DcatAdminVditor\Support\UploadPayload;
use Ugeek\DcatAdminVditor\VditorServiceProvider;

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
            } catch (InvalidArgumentException $e) {
                $errFiles[] = $displayName;
                $errorMessages[] = $e->getMessage();
            } catch (Throwable $e) {
                $this->reportException($e);
                $errFiles[] = $displayName;
                $errorMessages[] = $this->trans('upload_failed', 'Failed to store uploaded file.');
            }
        }

        $code = empty($succMap) ? 1 : 0;
        $msg = empty($errorMessages) ? '' : implode('; ', array_unique($errorMessages));
        // 净化返回消息中的 HTML 特殊字符，防止 Vditor tip innerHTML 渲染时触发 DOM XSS
        $msg = htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return $this->vditorResponse($code, $msg, $succMap, $errFiles, 200);
    }

    /**
     * 处理 Vditor 粘贴外链图片 / Base64 图片转存请求（POST JSON: {"url": "..."}）。
     * 仅在字段显式调用 ->enableLinkToImg() 签发含 link_to_img: true 的 HMAC 令牌时放行。
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function fetchImage(Request $request): JsonResponse
    {
        $uploadConfig = $this->resolveUploadConfig($request, true);
        if ($uploadConfig instanceof JsonResponse) {
            return $uploadConfig;
        }

        $originalUrl = $this->extractImageUrl($request);
        if ($originalUrl === '') {
            return $this->linkToImgResponse(
                1,
                $this->trans('fetch_image_empty_url', 'Image URL is empty.'),
                '',
                '',
                422
            );
        }

        $diskName = $uploadConfig['disk'];
        $disks = (array) config('filesystems.disks', []);
        if (! array_key_exists($diskName, $disks)) {
            return $this->linkToImgResponse(
                1,
                $this->trans('upload_invalid_disk', 'Invalid storage disk configuration.'),
                '',
                '',
                400
            );
        }

        try {
            $directory = FileValidator::sanitizeDirectory($uploadConfig['dir']);
        } catch (InvalidArgumentException $e) {
            return $this->linkToImgResponse(1, $e->getMessage(), '', '', 400);
        }

        /** @var Filesystem|\Illuminate\Filesystem\FilesystemAdapter $storage */
        $storage = Storage::disk($diskName);
        // 外链转存仅允许安全位图格式（与字段允许列表取交集，禁止通过 fetch-image 抓取非图片附件或 SVG）
        $fieldExtensions = FileValidator::normalizeAllowedExtensions($uploadConfig['extensions']);
        $allowedExtensions = array_values(array_intersect(
            $fieldExtensions,
            array_merge(FileValidator::RASTER_IMAGE_EXTENSIONS, ['ico', 'avif'])
        ));
        if (empty($allowedExtensions)) {
            $allowedExtensions = FileValidator::DEFAULT_ALLOWED_EXTENSIONS;
        }
        $maxSizeBytes = max(1024, (int) $uploadConfig['max_size']);

        // 若目标外链已位于当前存储 Disk 同源 CDN 且不含任何 HTML/注入字符，直接原样返回不重复拉取上传
        if (preg_match('#^https?://#i', $originalUrl)) {
            $diskBaseUrl = $this->resolveDiskBaseUrl($diskName, $storage);
            if ($diskBaseUrl !== '' && RemoteImageFetcher::isSameHostAsDisk($originalUrl, $diskBaseUrl)) {
                return $this->linkToImgResponse(0, '', $originalUrl, $originalUrl, 200);
            }
        }

        $tmpPath = null;
        try {
            if (stripos($originalUrl, 'data:image/') === 0) {
                $fetched = RemoteImageFetcher::decodeBase64ToTempFile($originalUrl, $maxSizeBytes);
                $tmpPath = $fetched['tmp_path'];
                $candidateName = 'pasted-image';
            } else {
                $fetched = $this->downloadRemoteImageToTempFile($originalUrl, $maxSizeBytes);
                $tmpPath = $fetched['tmp_path'];
                // 统一传无后缀名称，完全由 FileValidator 基于真实 finfo 魔数推断扩展名，
                // 避免微信/飞书/CDN 对 .jpg URL 返回 image/webp 或 /getimg.php?id=1 返回 image/png 时误拒
                $candidateName = 'remote-image';
            }

            $uploadedFile = new UploadedFile($tmpPath, $candidateName, null, UPLOAD_ERR_OK, true);
            $validated = FileValidator::validate($uploadedFile, $allowedExtensions, $maxSizeBytes);

            $storedName = FileValidator::generateStorageFilename($validated['extension']);
            $storedPath = $storage->putFileAs($directory, $uploadedFile, $storedName);
            if ($storedPath === false) {
                throw new InvalidArgumentException($this->trans('upload_failed', 'Failed to store uploaded file.'));
            }

            $newUrl = $storage->url(ltrim((string) $storedPath, '/'));

            return $this->linkToImgResponse(0, '', $originalUrl, $newUrl, 200);
        } catch (InvalidArgumentException $e) {
            $safeMsg = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return $this->linkToImgResponse(1, $safeMsg, $originalUrl, '', 200);
        } catch (Throwable $e) {
            $this->reportException($e);
            $safeMsg = htmlspecialchars($this->trans('fetch_image_failed', 'Failed to fetch remote image.'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return $this->linkToImgResponse(1, $safeMsg, $originalUrl, '', 200);
        } finally {
            if (is_string($tmpPath) && is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * 强制验证服务端 HMAC 签名载荷（含用户身份与多应用前缀校验），禁止无签名上传及客户端参数篡改。
     *
     * @param  Request  $request
     * @param  bool  $requireLinkToImg
     * @return array|JsonResponse
     */
    protected function resolveUploadConfig(Request $request, bool $requireLinkToImg = false)
    {
        $errorResponse = function (string $msg, int $status) use ($requireLinkToImg): JsonResponse {
            if ($requireLinkToImg) {
                return $this->linkToImgResponse(1, $msg, '', '', $status);
            }

            return $this->vditorResponse(1, $msg, [], [], $status);
        };

        // 全局上传关闭开关优先生效，用于紧急止损（读取配置异常时采用安全关闭 fail-closed）
        if (! $this->isGlobalUploadEnabled()) {
            return $errorResponse($this->trans('upload_disabled', 'File upload is disabled.'), 403);
        }

        // 支持从请求头 X-Vditor-Payload（用于 linkToImg JSON 请求）或表单字段 _vditor_payload 读取签名
        $token = null;
        if (method_exists($request, 'header')) {
            $headerToken = $request->header('X-Vditor-Payload');
            if (is_string($headerToken) && trim($headerToken) !== '') {
                $token = $headerToken;
            }
        }
        if ($token === null) {
            $token = $request->input('_vditor_payload');
        }

        if (! is_string($token) || trim($token) === '') {
            return $errorResponse(
                $this->trans('upload_invalid_signature', 'Upload signature is invalid or expired. Please refresh the page.'),
                403
            );
        }

        try {
            $secret = UploadPayload::resolveSecret();
        } catch (Throwable $e) {
            $this->reportException($e);

            return $errorResponse($this->trans('upload_failed', 'Failed to store uploaded file.'), 500);
        }

        $payload = UploadPayload::verify($token, $secret);
        if ($payload === null) {
            return $errorResponse(
                $this->trans('upload_invalid_signature', 'Upload signature is invalid or expired. Please refresh the page.'),
                403
            );
        }

        if (! $this->matchesCurrentActorContext($payload)) {
            return $errorResponse(
                $this->trans('upload_invalid_signature', 'Upload signature is invalid or expired. Please refresh the page.'),
                403
            );
        }

        if ($requireLinkToImg && empty($payload['link_to_img'])) {
            return $errorResponse(
                $this->trans('fetch_image_disabled', 'Remote image transfer is not enabled for this field.'),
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

    /**
     * 校验上传令牌是否与当前登录用户、认证 guard 及 Dcat 应用路由前缀匹配，防止跨用户/跨应用重放。
     *
     * @param  array  $payload
     * @return bool
     */
    protected function matchesCurrentActorContext(array $payload): bool
    {
        $expectedGuard = (string) config('admin.auth.guard', 'admin');
        if (! isset($payload['guard']) || (string) $payload['guard'] !== $expectedGuard) {
            return false;
        }

        $expectedPrefix = trim((string) config('admin.route.prefix', 'admin'), '/');
        if (! isset($payload['prefix']) || trim((string) $payload['prefix'], '/') !== $expectedPrefix) {
            return false;
        }

        $currentUid = self::resolveCurrentUserId();
        if ($currentUid !== null) {
            if (! array_key_exists('uid', $payload) || $payload['uid'] === null || (string) $payload['uid'] !== (string) $currentUid) {
                return false;
            }
        } elseif (array_key_exists('uid', $payload) && $payload['uid'] !== null) {
            return false;
        }

        return true;
    }

    /**
     * 解析当前后台登录用户 ID（脱离完整 Dcat 上下文时返回 null）。
     *
     * @return string|int|null
     */
    public static function resolveCurrentUserId()
    {
        try {
            if (class_exists(Admin::class) && method_exists(Admin::class, 'user')) {
                $user = Admin::user();
                if (is_object($user) && method_exists($user, 'getAuthIdentifier')) {
                    return $user->getAuthIdentifier();
                }
                if (is_object($user) && isset($user->id)) {
                    return $user->id;
                }
            }
        } catch (Throwable $e) {
        }

        return null;
    }

    /**
     * 检查全局上传开关：正常未配置时默认开启，读取配置发生异常时采用 fail-closed 安全关闭。
     *
     * @return bool
     */
    protected function isGlobalUploadEnabled(): bool
    {
        try {
            $value = VditorServiceProvider::setting('upload_enable');
            if ($value === null || $value === '') {
                return true;
            }

            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        } catch (Throwable $e) {
            $this->reportException($e);

            return false;
        }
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
     * 构造符合 Vditor linkToImg 规范的 JSON 响应（使用 JSON_HEX_* 防止非 200 响应被 Vditor tip innerHTML 解析触发 XSS）。
     *
     * @param  int  $code
     * @param  string  $msg
     * @param  string  $originalUrl
     * @param  string  $url
     * @param  int  $status
     * @return JsonResponse
     */
    protected function linkToImgResponse(int $code, string $msg, string $originalUrl, string $url, int $status = 200): JsonResponse
    {
        return response()->json([
            'msg'  => $msg,
            'code' => $code,
            'data' => [
                'originalURL' => $originalUrl,
                'url'         => $url,
            ],
        ], $status, [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /**
     * 流式下载外链图片至临时文件（独立封装便于单元测试覆写或注入）。
     *
     * @param  string  $url
     * @param  int  $maxBytes
     * @return array{tmp_path: string, content_type: string, final_url: string}
     */
    protected function downloadRemoteImageToTempFile(string $url, int $maxBytes): array
    {
        return RemoteImageFetcher::downloadToTempFile($url, $maxBytes);
    }

    /**
     * 从请求体中提取待转存图片 URL（兼容表单参数与原始 JSON body）。
     *
     * @param  Request  $request
     * @return string
     */
    protected function extractImageUrl(Request $request): string
    {
        $url = $request->input('url');
        if (is_string($url) && trim($url) !== '') {
            return trim($url);
        }

        if (method_exists($request, 'getContent')) {
            $raw = (string) $request->getContent();
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['url']) && is_string($decoded['url'])) {
                    return trim($decoded['url']);
                }
            }
        }

        return '';
    }

    /**
     * 获取当前 Disk 的根 URL（用于判断外链是否与自家 CDN 同域）。
     *
     * @param  string  $diskName
     * @param  object  $storage
     * @return string
     */
    protected function resolveDiskBaseUrl(string $diskName, $storage): string
    {
        $configured = trim((string) config("filesystems.disks.{$diskName}.url", ''));
        if ($configured !== '') {
            return $configured;
        }

        if (method_exists($storage, 'url')) {
            try {
                return trim((string) $storage->url(''));
            } catch (Throwable $e) {
            }
        }

        return '';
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
     * 安全读取扩展配置（与 Form\Field\Vditor::setting() 保持一致，空字符串回退默认值）。
     *
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */
    protected function setting(string $key, $default = null)
    {
        try {
            $value = VditorServiceProvider::setting($key);
            return $value === null || $value === '' ? $default : $value;
        } catch (Throwable $e) {
            return $default;
        }
    }

    /**
     * 安全上报底层异常至宿主日志系统。
     *
     * @param  Throwable  $e
     * @return void
     */
    protected function reportException(Throwable $e): void
    {
        if (function_exists('report')) {
            try {
                report($e);
            } catch (Throwable $ignored) {
            }
        }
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
