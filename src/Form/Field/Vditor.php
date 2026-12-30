<?php

namespace Ugeek\DcatAdminVditor\Form\Field;

use Closure;
use Dcat\Admin\Form\Field;
use Dcat\Admin\Support\Helper;
use Throwable;
use Ugeek\DcatAdminVditor\Http\Controllers\UploadController;
use Ugeek\DcatAdminVditor\Support\FileValidator;
use Ugeek\DcatAdminVditor\Support\UploadPayload;
use Ugeek\DcatAdminVditor\VditorServiceProvider;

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
     * Vditor 4.0.1 内置支持的精确语言枚举（不在此集合内 Vditor 会抛 options.lang error）。
     *
     * @var array
     */
    const SUPPORTED_LOCALES = [
        'de_DE', 'en_US', 'es_ES', 'fr_FR', 'ja_JP', 'ko_KR',
        'pt_BR', 'ru_RU', 'sv_SE', 'vi_VN', 'zh_CN', 'zh_TW',
    ];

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
     * 延迟到构建配置阶段求值的 options 闭包列表（确保 fill($data) 与 composing() 已完成）。
     *
     * @var Closure[]
     */
    protected $optionClosures = [];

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
     * @var string|null
     */
    protected $customLinkToImgUrl;

    /**
     * @var bool
     */
    protected $builtinLinkToImg = false;

    /**
     * @var string|null
     */
    protected $previewDevice;

    /**
     * @var string|null
     */
    protected $explicitContentTheme;

    /**
     * 仅用于内置 fetch-image 的 HMAC 令牌（独立于 extraData，避免跨源 uploadUrl 时泄露给第三方）。
     *
     * @var string|null
     */
    protected $builtinFetchPayload;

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
     * 深度合并 Vditor 配置项：关联数组递归合并，顺序列表数组整体替换，保留 '' 与 null。
     *
     * @param  array|Closure  $options
     * @return $this
     */
    public function options($options = [])
    {
        if ($options instanceof Closure) {
            $this->optionClosures[] = $options;

            return $this;
        }

        $array = is_array($options) ? $options : Helper::array($options, false);
        $this->options = self::mergeOptionsDeep($this->options, $array);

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
     * 设置默认预览设备模式：desktop / tablet / mobile（对应 Vditor 预览栏设备切换按钮）。
     *
     * @param  string  $device
     * @return $this
     */
    public function previewDevice(string $device)
    {
        if (in_array($device, ['desktop', 'tablet', 'mobile'], true)) {
            $this->previewDevice = $device;
        }

        return $this;
    }

    /**
     * 设置分屏预览模式：both（双屏）/ editor（仅编辑），常配合 ->mode('sv') 使用。
     *
     * @param  string  $mode
     * @return $this
     */
    public function previewMode(string $mode)
    {
        if (in_array($mode, ['both', 'editor'], true)) {
            $this->options(['preview' => ['mode' => $mode]]);
        }

        return $this;
    }

    /**
     * 显式指定内容主题：light / dark / wechat / ant-design。
     * 当 theme 为 auto 且显式调用本方法时，自动暗黑切换会尊重此显式内容主题。
     *
     * @param  string  $theme
     * @return $this
     */
    public function contentTheme(string $theme)
    {
        if (in_array($theme, ['light', 'dark', 'wechat', 'ant-design'], true)) {
            $this->explicitContentTheme = $theme;
            $this->options(['preview' => ['theme' => ['current' => $theme]]]);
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
     * 配置粘贴外链图片自动转存接口（Vditor options.upload.linkToImgUrl）。
     * 站内路径会自动转为以 / 开头的相对路径，避免反代 HTTPS 协议不一致导致 CSRF 丢失。
     *
     * @param  string  $url
     * @return $this
     */
    public function linkToImgUrl(string $url)
    {
        $this->customLinkToImgUrl = $url;
        $this->builtinLinkToImg = false;

        return $this;
    }

    /**
     * 开启扩展内置的外链图片 / Base64 图片安全转存接口（POST dcat-vditor/fetch-image）。
     * 默认关闭，仅显式调用开启；复用当前字段的 disk、directory、maxFileSize、allowedExtensions 与 HMAC 验签。
     *
     * @param  bool  $enable
     * @return $this
     */
    public function enableLinkToImg(bool $enable = true)
    {
        $this->builtinLinkToImg = $enable;
        if ($enable) {
            $this->customLinkToImgUrl = null;
        }

        return $this;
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
     * 过滤后台 Setting.extra_options 中的安全敏感键，防止覆写 CDN、上传/预览接口或关闭 XSS 净化。
     *
     * @param  array  $extra
     * @return array
     */
    public static function sanitizeExtraOptions(array $extra): array
    {
        unset($extra['cdn']);

        if (isset($extra['upload']) && is_array($extra['upload'])) {
            unset(
                $extra['upload']['url'],
                $extra['upload']['linkToImgUrl'],
                $extra['upload']['headers'],
                $extra['upload']['extraData'],
                $extra['upload']['withCredentials']
            );
            if (empty($extra['upload'])) {
                unset($extra['upload']);
            }
        }

        if (isset($extra['preview']) && is_array($extra['preview'])) {
            unset($extra['preview']['url']);
            if (isset($extra['preview']['theme']) && is_array($extra['preview']['theme'])) {
                unset($extra['preview']['theme']['path']);
                if (empty($extra['preview']['theme'])) {
                    unset($extra['preview']['theme']);
                }
            }
            if (isset($extra['preview']['markdown']) && is_array($extra['preview']['markdown'])) {
                unset($extra['preview']['markdown']['sanitize']);
                if (empty($extra['preview']['markdown'])) {
                    unset($extra['preview']['markdown']);
                }
            }
            if (empty($extra['preview'])) {
                unset($extra['preview']);
            }
        }

        if (isset($extra['hint']) && is_array($extra['hint'])) {
            unset($extra['hint']['emojiTail'], $extra['hint']['emoji'], $extra['hint']['emojiPath']);
            if (empty($extra['hint'])) {
                unset($extra['hint']);
            }
        }

        if (isset($extra['icon']) && ! in_array($extra['icon'], ['ant', 'material'], true)) {
            unset($extra['icon']);
        }

        if (isset($extra['toolbar']) && is_array($extra['toolbar'])) {
            $extra['toolbar'] = self::stripToolbarCustomIcons($extra['toolbar']);
        }

        return $extra;
    }

    /**
     * 移除 extra_options.toolbar 中可写入 innerHTML 的自定义 icon HTML。
     *
     * @param  array  $toolbar
     * @return array
     */
    protected static function stripToolbarCustomIcons(array $toolbar): array
    {
        foreach ($toolbar as $idx => $item) {
            if (is_array($item)) {
                unset($item['icon']);
                if (isset($item['toolbar']) && is_array($item['toolbar'])) {
                    $item['toolbar'] = self::stripToolbarCustomIcons($item['toolbar']);
                }
                $toolbar[$idx] = $item;
            }
        }

        return $toolbar;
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
                'index' => 99999999,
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
                    'current' => $this->explicitContentTheme ?: ($themeMode === 'dark' ? 'dark' : 'light'),
                ],
            ],
            'hint' => [],
        ];

        if ($themeMode === 'dark') {
            $defaults['theme'] = 'dark';
        } elseif ($themeMode === 'classic') {
            $defaults['theme'] = 'classic';
        }

        // 合并扩展 Setting 中的高级 JSON 配置（先剥离安全敏感键）
        $extraJson = trim((string) $this->setting('extra_options', ''));
        if ($extraJson !== '') {
            $extraDecoded = json_decode($extraJson, true);
            if (is_array($extraDecoded)) {
                $defaults = self::mergeOptionsDeep($defaults, self::sanitizeExtraOptions($extraDecoded));
            }
        }

        // 合并字段级静态与延迟闭包配置
        $fieldOptions = $this->resolveFieldOptions();
        $merged = self::mergeOptionsDeep($defaults, $fieldOptions);

        // 统一规范化最终 CDN，并同步派生未显式覆盖的 theme.path / emojiPath
        $finalCdn = VditorServiceProvider::normalizeCdn((string) ($merged['cdn'] ?? $cdn));
        if ($finalCdn === '') {
            $finalCdn = $cdn;
        }
        $merged['cdn'] = $finalCdn;

        if (! isset($merged['preview']['theme']['path']) || $merged['preview']['theme']['path'] === '') {
            $merged['preview']['theme']['path'] = $finalCdn.'/dist/css/content-theme';
        }
        if (! isset($merged['hint']['emojiPath']) || $merged['hint']['emojiPath'] === '') {
            $merged['hint']['emojiPath'] = $finalCdn.'/dist/images/emoji';
        }

        // 强制将语言映射为 Vditor 4.0.1 精确支持的 12 种语言枚举，避免抛 options.lang error
        $merged['lang'] = self::resolveLocale((string) ($merged['lang'] ?? 'auto'));

        // 若设置的数字高度小于默认 minHeight 且未单独覆盖 minHeight，自动收敛 minHeight 使高度生效
        if (
            isset($merged['height'], $merged['minHeight'])
            && is_numeric($merged['height'])
            && is_numeric($merged['minHeight'])
            && ! array_key_exists('minHeight', $fieldOptions)
            && (int) $merged['height'] < (int) $merged['minHeight']
        ) {
            $merged['minHeight'] = (int) $merged['height'];
        }

        // 若用户通过 options(['preview' => ['theme' => ['current' => '...']]]) 显式设置了内容主题，同步记录
        $explicitContentTheme = $this->explicitContentTheme;
        if (
            $explicitContentTheme === null
            && isset($fieldOptions['preview']['theme']['current'])
            && is_string($fieldOptions['preview']['theme']['current'])
            && $fieldOptions['preview']['theme']['current'] !== ''
        ) {
            $explicitContentTheme = $fieldOptions['preview']['theme']['current'];
            $this->explicitContentTheme = $explicitContentTheme;
        }

        // 同步处理上传配置
        $merged = $this->applyUploadOptions($merged);

        return $merged;
    }

    /**
     * 在 composing() 之后组装模板变量，确保 composing 回调修改生效且多次渲染幂等。
     *
     * @return array
     */
    public function defaultVariables(): array
    {
        $isReadonly = ! empty($this->attributes['readonly']);
        $isDisabled = ! empty($this->attributes['disabled']);

        // 暂存并在生成外层容器属性时剔除不应挂在 <div> 上的表单控件属性
        $saved = [];
        foreach (['readonly', 'disabled', 'required'] as $attrKey) {
            if (array_key_exists($attrKey, $this->attributes)) {
                $saved[$attrKey] = $this->attributes[$attrKey];
                unset($this->attributes[$attrKey]);
            }
        }

        try {
            $variables = parent::defaultVariables();
        } finally {
            foreach ($saved as $attrKey => $attrVal) {
                $this->attributes[$attrKey] = $attrVal;
            }
        }

        $themeMode = $this->resolveThemeMode();
        $builtOptions = $this->buildVditorOptions();
        $vditorConfig = [
            'options'              => $builtOptions,
            'themeMode'            => $themeMode,
            'previewDevice'        => $this->resolvePreviewDevice(),
            'explicitContentTheme' => $this->explicitContentTheme,
            'fetchPayload'         => $this->builtinFetchPayload,
            'readOnly'             => $isReadonly,
            'disabled'             => $isDisabled,
            'i18n'                 => [
                'uploadError'        => $this->extTrans('upload_error', 'Upload failed'),
                'sessionExpired'     => $this->extTrans('session_expired', 'Session expired, please refresh the page and try again.'),
                'uploadSignatureErr' => $this->extTrans('upload_invalid_signature', 'Upload signature is invalid or expired. Please refresh the page.'),
                'fileTooLarge'       => $this->extTrans('file_too_large', 'File is too large.'),
                'fileTypeNotAllowed' => $this->extTrans('file_type_not_allowed', 'File type is not allowed.'),
                'uploadingWait'      => $this->extTrans('uploading_wait', 'Files are still uploading, please wait before submitting.'),
                'linkToImgFailed'    => $this->extTrans('fetch_image_failed', 'Failed to fetch remote image.'),
            ],
        ];

        $variables['vditorConfigJson'] = self::encodeSafeJson($vditorConfig);
        $variables['isDisabled'] = $isDisabled;
        $variables['assetAlias'] = VditorServiceProvider::resolveAssetAlias();

        return $variables;
    }

    /**
     * 渲染表单字段。
     *
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View|string
     */
    public function render()
    {
        $this->addElementClass('dcat-vditor-field');

        return parent::render();
    }

    /**
     * 解析字段静态配置及延迟闭包配置。
     *
     * @return array
     */
    protected function resolveFieldOptions(): array
    {
        $resolved = $this->options;
        if (empty($this->optionClosures)) {
            return $resolved;
        }

        $bindTarget = $this;
        if (method_exists($this, 'data')) {
            $dataObj = $this->data();
            if (is_object($dataObj)) {
                $bindTarget = $dataObj;
            }
        }

        foreach ($this->optionClosures as $closure) {
            $result = $closure->call($bindTarget, $this->value(), $this);
            $array = is_array($result) ? $result : Helper::array($result, false);
            $resolved = self::mergeOptionsDeep($resolved, $array);
        }

        return $resolved;
    }

    /**
     * 组装安全的上传配置（内置接口强制签发绑定用户上下文的 HMAC 令牌，防止客户端篡改与跨用户重放）。
     *
     * @param  array  $options
     * @return array
     */
    protected function applyUploadOptions(array $options): array
    {
        $this->builtinFetchPayload = null;
        $enabled = $this->uploadEnabled !== null
            ? $this->uploadEnabled
            : $this->settingBool('upload_enable', true);

        $hasExplicitLinkToImg = $this->builtinLinkToImg
            || ($this->customLinkToImgUrl !== null && trim($this->customLinkToImgUrl) !== '');

        if (! $enabled && ! $hasExplicitLinkToImg) {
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

        $useBuiltinUrl = $enabled && $this->customUploadUrl === null;
        $url = '';
        if ($enabled) {
            $url = $useBuiltinUrl
                ? $this->resolveEndpointUrl('dcat-vditor/upload')
                : $this->resolveEndpointUrl($this->customUploadUrl);
        }

        $linkToImgUrl = '';
        $useBuiltinLinkToImg = false;
        if ($this->customLinkToImgUrl !== null && trim($this->customLinkToImgUrl) !== '') {
            $linkToImgUrl = $this->resolveEndpointUrl($this->customLinkToImgUrl);
        } elseif ($this->builtinLinkToImg) {
            $linkToImgUrl = $this->resolveEndpointUrl('dcat-vditor/fetch-image');
            $useBuiltinLinkToImg = true;
        }

        $upload = [
            'url'             => $url,
            'fieldName'       => 'file[]',
            'multiple'        => true,
            'max'             => $maxSizeBytes,
            'accept'          => FileValidator::toAcceptString($allowedExtensions),
            'withCredentials' => true,
            'extraData'       => [],
            'linkToImgUrl'    => $linkToImgUrl,
        ];

        $builtinToken = null;
        if ($useBuiltinUrl || $useBuiltinLinkToImg) {
            $disk = $this->disk !== null && $this->disk !== ''
                ? $this->disk
                : (trim((string) $this->setting('upload_disk', '')) ?: (string) $this->appConfig('admin.upload.disk', 'admin'));

            $dir = $this->uploadDirectory !== null && $this->uploadDirectory !== ''
                ? $this->uploadDirectory
                : (trim((string) $this->setting('upload_directory', '')) ?: 'vditor/images');

            $dir = FileValidator::sanitizeDirectory($dir);

            $payloadData = [
                'disk'        => $disk,
                'dir'         => $dir,
                'max_size'    => $maxSizeBytes,
                'extensions'  => $allowedExtensions,
                'guard'       => (string) $this->appConfig('admin.auth.guard', 'admin'),
                'prefix'      => trim((string) $this->appConfig('admin.route.prefix', 'admin'), '/'),
                'link_to_img' => $useBuiltinLinkToImg,
            ];

            $uid = UploadController::resolveCurrentUserId();
            if ($uid !== null) {
                $payloadData['uid'] = $uid;
            }

            $builtinToken = UploadPayload::sign($payloadData, UploadPayload::resolveSecret());

            // 仅当上传地址确实是内置接口时才放入 extraData，避免跨源 uploadUrl 将 HMAC 令牌泄露给第三方
            if ($useBuiltinUrl) {
                $upload['extraData']['_vditor_payload'] = $builtinToken;
            }
            if ($useBuiltinLinkToImg) {
                $this->builtinFetchPayload = $builtinToken;
            }
        }

        if (isset($options['upload']) && is_array($options['upload'])) {
            $upload = self::mergeOptionsDeep($upload, $options['upload']);
        }

        // 使用内置接口时，确保签名载荷与地址不被意外覆写
        if ($useBuiltinUrl && $builtinToken !== null) {
            $upload['url'] = $url;
            $upload['extraData']['_vditor_payload'] = $builtinToken;
        }

        // 若通过链式方法显式配置了 linkToImgUrl 或开启内置转存，保留其规范化后的值；否则默认保持空串防 SSRF
        if ($linkToImgUrl !== '') {
            $upload['linkToImgUrl'] = $linkToImgUrl;
        } elseif (! isset($upload['linkToImgUrl'])) {
            $upload['linkToImgUrl'] = '';
        }

        // 在合并完所有 upload 选项之后再计算 withCredentials，确保通过 options() 传入跨源地址时也不会误发凭据
        $finalUploadExternal = ! empty($upload['url']) && (bool) preg_match('#^https?://#i', (string) $upload['url']);
        $finalLinkToImgExternal = ! empty($upload['linkToImgUrl']) && (bool) preg_match('#^https?://#i', (string) $upload['linkToImgUrl']);
        if (! isset($options['upload']['withCredentials'])) {
            $upload['withCredentials'] = ! $finalUploadExternal && ! $finalLinkToImgExternal;
        }

        $options['upload'] = $upload;

        return $options;
    }

    /**
     * 解析接口路径：站内路径优先生成以 / 开头的相对路径，避免反代 HTTPS 终止后输出 http:// 导致 Mixed Content 与 CSRF 丢失。
     *
     * @param  string  $path
     * @return string
     */
    protected function resolveEndpointUrl(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        if (strpos($path, '/') === 0 && strpos($path, '//') !== 0) {
            return $path;
        }

        if (function_exists('admin_base_path')) {
            return '/'.ltrim((string) admin_base_path($path), '/');
        }

        $prefix = trim((string) $this->appConfig('admin.route.prefix', 'admin'), '/');

        return '/'.ltrim(($prefix !== '' ? $prefix.'/' : '').ltrim($path, '/'), '/');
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
     * 将应用语言标识严格映射到 Vditor 4.0.1 支持的 12 种语言枚举，未知值安全回退 zh_CN。
     *
     * @param  string  $lang
     * @param  string|null  $appLocale
     * @return string
     */
    public static function resolveLocale(string $lang, ?string $appLocale = null): string
    {
        $lang = trim($lang);
        if ($lang !== '' && $lang !== 'auto') {
            if (in_array($lang, self::SUPPORTED_LOCALES, true)) {
                return $lang;
            }
            $mapped = self::LOCALE_MAP[strtolower($lang)] ?? null;
            if ($mapped !== null && in_array($mapped, self::SUPPORTED_LOCALES, true)) {
                return $mapped;
            }

            return 'zh_CN';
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
    protected function resolvePreviewDevice(): string
    {
        if ($this->previewDevice !== null) {
            return $this->previewDevice;
        }

        $device = (string) $this->setting('preview_device', 'desktop');

        return in_array($device, ['desktop', 'tablet', 'mobile'], true) ? $device : 'desktop';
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
