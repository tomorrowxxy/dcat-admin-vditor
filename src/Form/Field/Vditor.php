<?php

namespace Ugeek\DcatAdminVditor\Form\Field;

use Dcat\Admin\Form\Field;
use Dcat\Admin\Support\Helper;
use Ugeek\DcatAdminVditor\Support\FileValidator;
use Ugeek\DcatAdminVditor\Support\UploadPayload;
use Ugeek\DcatAdminVditor\VditorServiceProvider;
use Throwable;

/**
 * Dcat Admin Vditor 4.x Markdown 表单字段。
 */
class Vditor extends Field
{
    /**
     * Blade 视图名。
     *
     * @var string
     */
    protected $view = 'ugeek.dcat-admin-vditor::form.vditor';

    /**
     * Laravel locale 到 Vditor 4.0.1 内置语言包的映射表。
     *
     * @var array
     */
    const LOCALE_MAP = [
        'zh_cn' => 'zh_CN',
        'zh-cn' => 'zh_CN',
        'zh'    => 'zh_CN',
        'zh_tw' => 'zh_TW',
        'zh-tw' => 'zh_TW',
        'zh_hk' => 'zh_TW',
        'en'    => 'en_US',
        'en_us' => 'en_US',
        'en-us' => 'en_US',
        'en_gb' => 'en_US',
        'ja'    => 'ja_JP',
        'ja_jp' => 'ja_JP',
        'ko'    => 'ko_KR',
        'ko_kr' => 'ko_KR',
        'de'    => 'de_DE',
        'de_de' => 'de_DE',
        'fr'    => 'fr_FR',
        'fr_fr' => 'fr_FR',
        'es'    => 'es_ES',
        'es_es' => 'es_ES',
        'ru'    => 'ru_RU',
        'ru_ru' => 'ru_RU',
        'pt_br' => 'pt_BR',
        'pt-br' => 'pt_BR',
        'sv'    => 'sv_SE',
        'sv_se' => 'sv_SE',
        'vi'    => 'vi_VN',
        'vi_vn' => 'vi_VN',
    ];

    /**
     * 默认字段级覆盖配置（优先于扩展 Setting）。
     *
     * @var array
     */
    protected $options = [];

    /**
     * @var string|null
     */
    protected $disk;

    /**
     * @var string|null
     */
    protected $uploadDirectory;

    /**
     * @var string|null
     */
    protected $customUploadUrl;

    /**
     * @var bool|null
     */
    protected $uploadEnabled;

    /**
     * @var int|null
     */
    protected $maxFileSizeMb;

    /**
     * @var array|null
     */
    protected $allowedExtensions;

    /**
     * @var string|null
     */
    protected $customCdn;

    /**
     * @var string|null
     */
    protected $themeMode;

    /**
     * 深度合并 Vditor 配置项：关联数组递归合并，顺序列表数组整体替换。
     *
     * @param  array  $options
     * @return $this
     */
    public function options($options = [])
    {
        if ($options instanceof \Closure) {
            $options = $options->call($this->data(), $this->value());
        }

        $this->options = self::mergeOptionsDeep($this->options, Helper::array($options));

        return $this;
    }

    /**
     * 设置编辑器高度（像素或 CSS 值如 'auto'）。
     *
     * @param  int|string  $height
     * @return $this
     */
    public function height($height)
    {
        return $this->options(['height' => $height]);
    }

    /**
     * 设置编辑器最小高度（像素）。
     *
     * @param  int  $minHeight
     * @return $this
     */
    public function minHeight(int $minHeight)
    {
        return $this->options(['minHeight' => $minHeight]);
    }

    /**
     * 设置编辑模式：ir（即时渲染）、wysiwyg（所见即所得）、sv（分屏预览）。
     *
     * @param  string  $mode
     * @return $this
     */
    public function mode(string $mode)
    {
        if (in_array($mode, ['ir', 'wysiwyg', 'sv'], true)) {
            $this->options(['mode' => $mode]);
        }

        return $this;
    }

    /**
     * 设置主题模式：auto（跟随 Dcat 暗黑模式）、classic（亮色）、dark（暗黑）。
     *
     * @param  string  $theme
     * @return $this
     */
    public function theme(string $theme)
    {
        if (in_array($theme, ['auto', 'classic', 'dark'], true)) {
            $this->themeMode = $theme;
        }

        return $this;
    }

    /**
     * 设置编辑器语言（如 zh_CN、en_US、auto）。
     *
     * @param  string  $lang
     * @return $this
     */
    public function lang(string $lang)
    {
        return $this->options(['lang' => $lang]);
    }

    /**
     * 覆盖 Vditor 静态资源 CDN 根路径。
     *
     * @param  string  $cdn
     * @return $this
     */
    public function cdn(string $cdn)
    {
        $this->customCdn = $cdn;

        return $this;
    }

    /**
     * 设置上传存储 Disk。
     *
     * @param  string  $disk
     * @return $this
     */
    public function disk(string $disk)
    {
        $this->disk = $disk;

        return $this;
    }

    /**
     * 设置上传存储目录。
     *
     * @param  string  $dir
     * @return $this
     */
    public function directory(string $dir)
    {
        $this->uploadDirectory = $dir;

        return $this;
    }

    /**
     * 设置图片上传目录（兼容 Dcat 原生 Markdown 字段方法名）。
     *
     * @param  string  $dir
     * @return $this
     */
    public function imageDirectory(string $dir)
    {
        return $this->directory($dir);
    }

    /**
     * 自定义文件上传接口地址。
     *
     * @param  string  $url
     * @return $this
     */
    public function uploadUrl(string $url)
    {
        $this->customUploadUrl = $url;
        $this->uploadEnabled = true;

        return $this;
    }

    /**
     * 自定义图片上传接口（兼容 Dcat 原生 Markdown 字段方法名）。
     *
     * @param  string  $url
     * @return $this
     */
    public function imageUrl(string $url)
    {
        return $this->uploadUrl($url);
    }

    /**
     * 禁用或启用文件上传功能。
     *
     * @param  bool  $disable
     * @return $this
     */
    public function disableUpload(bool $disable = true)
    {
        $this->uploadEnabled = ! $disable;

        return $this;
    }

    /**
     * 设置单文件最大上传大小（MB）。
     *
     * @param  int  $megabytes
     * @return $this
     */
    public function maxFileSize(int $megabytes)
    {
        $this->maxFileSizeMb = max(1, $megabytes);

        return $this;
    }

    /**
     * 设置允许上传的文件扩展名白名单。
     *
     * @param  array|string  $extensions
     * @return $this
     */
    public function allowedExtensions($extensions)
    {
        $this->allowedExtensions = FileValidator::normalizeAllowedExtensions($extensions);

        return $this;
    }

    /**
     * 自定义工具栏配置。
     *
     * @param  array  $toolbar
     * @return $this
     */
    public function toolbar(array $toolbar)
    {
        return $this->options(['toolbar' => $toolbar]);
    }

    /**
     * 开启或关闭大纲。
     *
     * @param  bool  $enable
     * @param  string  $position
     * @return $this
     */
    public function outline(bool $enable = true, string $position = 'left')
    {
        return $this->options([
            'outline' => [
                'enable'   => $enable,
                'position' => in_array($position, ['left', 'right'], true) ? $position : 'left',
            ],
        ]);
    }

    /**
     * 开启或关闭字数统计。
     *
     * @param  bool  $enable
     * @param  int|null  $max
     * @param  string  $type
     * @return $this
     */
    public function counter(bool $enable = true, ?int $max = null, string $type = 'markdown')
    {
        $counter = [
            'enable' => $enable,
            'type'   => in_array($type, ['markdown', 'text'], true) ? $type : 'markdown',
        ];

        if ($max !== null && $max > 0) {
            $counter['max'] = $max;
        }

        return $this->options(['counter' => $counter]);
    }

    /**
     * 开启或关闭 Markdown HTML XSS 过滤（强烈建议保持开启）。
     *
     * @param  bool  $enable
     * @return $this
     */
    public function sanitize(bool $enable = true)
    {
        return $this->options([
            'preview' => [
                'markdown' => [
                    'sanitize' => $enable,
                ],
            ],
        ]);
    }

    /**
     * 开启或关闭行内数学公式解析（Vditor 4.0.1+ 特性）。
     *
     * @param  bool  $enable
     * @return $this
     */
    public function inlineMath(bool $enable = true)
    {
        return $this->options([
            'preview' => [
                'markdown' => [
                    'inlineMath' => $enable,
                ],
            ],
        ]);
    }

    /**
     * 配置 localStorage 本地缓存（后台 CRUD 默认关闭以防不同记录间串数据）。
     *
     * @param  bool  $enable
     * @param  string|null  $id
     * @return $this
     */
    public function cache(bool $enable = true, ?string $id = null)
    {
        $cache = ['enable' => $enable];
        if ($id !== null && $id !== '') {
            $cache['id'] = $id;
        }

        return $this->options(['cache' => $cache]);
    }

    /**
     * 构建最终传递给前端的完整 Vditor 配置数组。
     *
     * @return array
     */
    public function buildVditorOptions(): array
    {
        $cdn = $this->resolveCdn();
        $themeMode = $this->resolveThemeMode();

        $defaults = [
            'cdn'         => $cdn,
            'mode'        => (string) $this->setting('mode', 'ir'),
            'height'      => (int) $this->setting('height', 460),
            'minHeight'   => 260,
            'lang'        => self::resolveLocale((string) $this->setting('lang', 'auto')),
            'placeholder' => (string) $this->placeholder(),
            'cache'       => [
                'enable' => false,
            ],
            'toolbarConfig' => [
                'pin' => $this->settingBool('toolbar_pin', true),
            ],
            'counter' => [
                'enable' => $this->settingBool('counter', true),
                'type'   => 'markdown',
            ],
            'outline' => [
                'enable'   => $this->settingBool('outline', false),
                'position' => 'left',
            ],
            'fullscreen' => [
                'index' => 99999,
            ],
            'preview' => [
                'markdown' => [
                    'sanitize'   => $this->settingBool('sanitize', true),
                    'inlineMath' => true,
                ],
                'hljs' => [
                    'enable' => true,
                    'style'  => $themeMode === 'dark' ? 'github-dark' : 'github',
                ],
                'theme' => [
                    'current' => $themeMode === 'dark' ? 'dark' : 'light',
                    'path'    => $cdn.'/dist/css/content-theme',
                ],
            ],
            'hint' => [
                'emojiPath' => $cdn.'/dist/images/emoji',
            ],
        ];

        if ($themeMode === 'dark') {
            $defaults['theme'] = 'dark';
        } elseif ($themeMode === 'classic') {
            $defaults['theme'] = 'classic';
        }

        // 合并扩展 Setting 中的高级 JSON 配置
        $extraJson = trim((string) $this->setting('extra_options', ''));
        if ($extraJson !== '') {
            $extraDecoded = json_decode($extraJson, true);
            if (is_array($extraDecoded)) {
                $defaults = self::mergeOptionsDeep($defaults, $extraDecoded);
            }
        }

        // 合并字段级自定义配置
        $merged = self::mergeOptionsDeep($defaults, $this->options);

        // 若字段级传入 lang='auto'，自动解析为实际语言代码
        if (($merged['lang'] ?? 'auto') === 'auto') {
            $merged['lang'] = self::resolveLocale('auto');
        }

        // 若设置的数字高度小于默认 minHeight 且未单独覆盖 minHeight，自动收敛 minHeight 使高度生效
        if (
            isset($merged['height'], $merged['minHeight'])
            && is_numeric($merged['height'])
            && is_numeric($merged['minHeight'])
            && ! array_key_exists('minHeight', $this->options)
            && (int) $merged['height'] < (int) $merged['minHeight']
        ) {
            $merged['minHeight'] = (int) $merged['height'];
        }

        // 同步处理上传配置
        $merged = $this->applyUploadOptions($merged);

        return $merged;
    }

    /**
     * 渲染表单字段。
     *
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View|string
     */
    public function render()
    {
        $this->addElementClass('dcat-vditor-field');

        $isReadonly = ! empty($this->attributes['readonly']);
        $isDisabled = ! empty($this->attributes['disabled']);
        unset($this->attributes['readonly'], $this->attributes['disabled'], $this->attributes['required']);
        $themeMode = $this->resolveThemeMode();

        $vditorConfig = [
            'options'   => $this->buildVditorOptions(),
            'themeMode' => $themeMode,
            'readOnly'  => $isReadonly,
            'disabled'  => $isDisabled,
            'i18n'      => [
                'uploadError'        => $this->extTrans('upload_error', 'Upload failed'),
                'sessionExpired'     => $this->extTrans('session_expired', 'Session expired, please refresh the page and try again.'),
                'uploadSignatureErr' => $this->extTrans('upload_invalid_signature', 'Upload signature is invalid or expired. Please refresh the page.'),
                'fileTooLarge'       => $this->extTrans('file_too_large', 'File is too large.'),
            ],
        ];

        $this->addVariables([
            'vditorConfigJson' => self::encodeSafeJson($vditorConfig),
            'isDisabled'       => $isDisabled,
            'assetAlias'       => '@ugeek.dcat-admin-vditor',
        ]);

        return parent::render();
    }

    /**
     * 组装安全的上传配置（内置接口自动签发 HMAC 令牌，防止客户端篡改 disk/dir/max_size/extensions）。
     *
     * @param  array  $options
     * @return array
     */
    protected function applyUploadOptions(array $options): array
    {
        $enabled = $this->uploadEnabled !== null
            ? $this->uploadEnabled
            : $this->settingBool('upload_enable', true);

        if (! $enabled) {
            unset($options['upload']);
            return $options;
        }

        $maxSizeMb = $this->maxFileSizeMb !== null
            ? $this->maxFileSizeMb
            : max(1, (int) $this->setting('upload_max_size', 10));
        $maxSizeBytes = $maxSizeMb * 1024 * 1024;

        $allowedExtensions = $this->allowedExtensions !== null
            ? $this->allowedExtensions
            : FileValidator::normalizeAllowedExtensions(
                $this->setting('upload_extensions', FileValidator::DEFAULT_ALLOWED_EXTENSIONS)
            );

        $useBuiltinUrl = $this->customUploadUrl === null;
        $url = $useBuiltinUrl
            ? (function_exists('admin_url') ? admin_url('dcat-vditor/upload') : '/admin/dcat-vditor/upload')
            : (function_exists('admin_url') ? admin_url($this->customUploadUrl) : $this->customUploadUrl);

        $upload = [
            'url'             => $url,
            'fieldName'       => 'file[]',
            'multiple'        => true,
            'max'             => $maxSizeBytes,
            'accept'          => FileValidator::toAcceptString($allowedExtensions),
            'withCredentials' => true,
            'extraData'       => [],
        ];

        if ($useBuiltinUrl) {
            $disk = $this->disk !== null && $this->disk !== ''
                ? $this->disk
                : (trim((string) $this->setting('upload_disk', '')) ?: (string) $this->appConfig('admin.upload.disk', 'admin'));

            $dir = $this->uploadDirectory !== null && $this->uploadDirectory !== ''
                ? $this->uploadDirectory
                : (trim((string) $this->setting('upload_directory', '')) ?: 'vditor/images');

            $dir = FileValidator::sanitizeDirectory($dir);

            $upload['extraData']['_vditor_payload'] = UploadPayload::sign([
                'disk'         => $disk,
                'dir'          => $dir,
                'max_size'     => $maxSizeBytes,
                'extensions'   => $allowedExtensions,
                'force_enable' => $this->uploadEnabled === true,
            ], UploadPayload::resolveSecret());
        }

        if (isset($options['upload']) && is_array($options['upload'])) {
            $upload = self::mergeOptionsDeep($upload, $options['upload']);
        }

        // 默认不启用 linkToImgUrl，防止无意暴露 SSRF 风险（仅在用户显式配置时保留）
        if (! isset($upload['linkToImgUrl'])) {
            $upload['linkToImgUrl'] = '';
        }

        $options['upload'] = $upload;

        return $options;
    }

    /**
     * 安全 JSON 编码，防止任何字符串内容提前闭合 <script> 标签或触发 XSS。
     *
     * @param  mixed  $data
     * @return string
     */
    public static function encodeSafeJson($data): string
    {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return $json === false ? '{}' : $json;
    }

    /**
     * 递归合并配置数组：关联数组深度合并，顺序数组直接覆盖。
     *
     * @param  array  $base
     * @param  array  $override
     * @return array
     */
    public static function mergeOptionsDeep(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (
                is_array($value)
                && isset($base[$key])
                && is_array($base[$key])
                && self::isAssocArray($base[$key])
                && self::isAssocArray($value)
            ) {
                $base[$key] = self::mergeOptionsDeep($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * 判断是否为关联数组（兼容 PHP 7.4+）。
     *
     * @param  array  $array
     * @return bool
     */
    protected static function isAssocArray(array $array): bool
    {
        if ($array === []) {
            return false;
        }

        return array_keys($array) !== range(0, count($array) - 1);
    }

    /**
     * 将应用语言标识映射到 Vditor 4.0.1 支持的语言代码。
     *
     * @param  string  $lang
     * @param  string|null  $appLocale
     * @return string
     */
    public static function resolveLocale(string $lang, ?string $appLocale = null): string
    {
        $lang = trim($lang);
        if ($lang !== '' && $lang !== 'auto') {
            $lower = strtolower($lang);
            return self::LOCALE_MAP[$lower] ?? $lang;
        }

        if ($appLocale === null && function_exists('config')) {
            $appLocale = (string) config('app.locale', 'zh_CN');
        }

        $key = strtolower(trim((string) $appLocale));

        return self::LOCALE_MAP[$key] ?? 'zh_CN';
    }

    /**
     * @return string
     */
    protected function resolveThemeMode(): string
    {
        if ($this->themeMode !== null) {
            return $this->themeMode;
        }

        $mode = (string) $this->setting('theme', 'auto');

        return in_array($mode, ['auto', 'classic', 'dark'], true) ? $mode : 'auto';
    }

    /**
     * @return string
     */
    protected function resolveCdn(): string
    {
        try {
            return VditorServiceProvider::resolveCdn($this->customCdn);
        } catch (Throwable $e) {
            return VditorServiceProvider::normalizeCdn((string) $this->customCdn)
                ?: '/vendor/dcat-admin-extensions/ugeek/dcat-admin-vditor/vditor';
        }
    }

    /**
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
     * @param  string  $key
     * @param  bool  $default
     * @return bool
     */
    protected function settingBool(string $key, bool $default = false): bool
    {
        $value = $this->setting($key, $default);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */
    protected function appConfig(string $key, $default = null)
    {
        if (function_exists('config')) {
            return config($key, $default);
        }

        return $default;
    }

    /**
     * @param  string  $key
     * @param  string  $fallback
     * @return string
     */
    protected function extTrans(string $key, string $fallback): string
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
