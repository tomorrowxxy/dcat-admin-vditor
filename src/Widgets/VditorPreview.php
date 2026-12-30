<?php

namespace Ugeek\DcatAdminVditor\Widgets;

use Dcat\Admin\Admin;
use Illuminate\Contracts\Support\Renderable;
use Throwable;
use Ugeek\DcatAdminVditor\Form\Field\Vditor as FormVditor;
use Ugeek\DcatAdminVditor\VditorServiceProvider;

/**
 * 可在 Grid Modal、Box 或任意页面复用的 Vditor Markdown 安全预览 Widget。
 * 支持移动端/平板宽度、主题/内容主题设置及 Modal 内自动懒渲染。
 */
class VditorPreview implements Renderable
{
    /**
     * @var mixed
     */
    protected $value = '';

    /**
     * @var string|null
     */
    protected $width;

    /**
     * @var bool
     */
    protected $mobileFrame = false;

    /**
     * @var string|null
     */
    protected $themeMode;

    /**
     * @var string|null
     */
    protected $explicitContentTheme;

    /**
     * @var string|null
     */
    protected $lang;

    /**
     * @var string|null
     */
    protected $customCdn;

    /**
     * @var bool
     */
    protected $lazy = true;

    /**
     * @var array
     */
    protected $options = [];

    /**
     * @param  mixed  $markdown
     */
    public function __construct($markdown = '')
    {
        $this->value = $markdown;
    }

    /**
     * 静态快捷构造方法。
     *
     * @param  mixed  $markdown
     * @return static
     */
    public static function make($markdown = ''): self
    {
        return new static($markdown);
    }

    /**
     * 设置 Markdown 内容。
     *
     * @param  mixed  $markdown
     * @return $this
     */
    public function value($markdown): self
    {
        $this->value = $markdown;

        return $this;
    }

    /**
     * 启用移动端居中预览框（默认宽度 390px）。
     *
     * @param  int  $width
     * @return $this
     */
    public function mobile(int $width = 390): self
    {
        $this->mobileFrame = true;
        $this->width($width);

        return $this;
    }

    /**
     * 启用平板居中预览框（默认宽度 780px）。
     *
     * @param  int  $width
     * @return $this
     */
    public function tablet(int $width = 780): self
    {
        $this->mobileFrame = true;
        $this->width($width);

        return $this;
    }

    /**
     * 设置预览容器最大宽度（整数按 px 处理，或传 CSS 宽度字符串如 '100%' / '420px'）。
     *
     * @param  int|string  $width
     * @return $this
     */
    public function width($width): self
    {
        if (is_int($width) || (is_string($width) && ctype_digit(trim($width)))) {
            $px = max(200, (int) $width);
            $this->width = $px.'px';
        } else {
            $clean = trim((string) $width);
            if ($clean !== '' && preg_match('/^([0-9]+(?:\.[0-9]+)?)(?:px|%|rem|em|vw)\z/i', $clean, $m) && (float) $m[1] > 0) {
                $this->width = $clean;
            }
        }

        return $this;
    }

    /**
     * 设置主题模式：auto（跟随 Dcat 暗黑模式）、classic、dark。
     *
     * @param  string  $theme
     * @return $this
     */
    public function theme(string $theme): self
    {
        if (in_array($theme, ['auto', 'classic', 'dark'], true)) {
            $this->themeMode = $theme;
        }

        return $this;
    }

    /**
     * 显式指定内容主题：light / dark / wechat / ant-design。
     *
     * @param  string  $theme
     * @return $this
     */
    public function contentTheme(string $theme): self
    {
        if (in_array($theme, ['light', 'dark', 'wechat', 'ant-design'], true)) {
            $this->explicitContentTheme = $theme;
        }

        return $this;
    }

    /**
     * 设置预览语言。
     *
     * @param  string  $lang
     * @return $this
     */
    public function lang(string $lang): self
    {
        $this->lang = $lang;

        return $this;
    }

    /**
     * 覆盖 Vditor CDN 根路径。
     *
     * @param  string  $cdn
     * @return $this
     */
    public function cdn(string $cdn): self
    {
        $this->customCdn = $cdn;

        return $this;
    }

    /**
     * 是否在隐藏的 Modal 内启用懒渲染（默认 true：弹窗打开时再调用 Vditor.preview 避免列表页多行卡顿）。
     *
     * @param  bool  $lazy
     * @return $this
     */
    public function lazy(bool $lazy = true): self
    {
        $this->lazy = $lazy;

        return $this;
    }

    /**
     * 深度合并额外 Vditor.preview 原生配置。
     *
     * @param  array  $options
     * @return $this
     */
    public function options(array $options): self
    {
        $this->options = FormVditor::mergeOptionsDeep($this->options, $options);

        return $this;
    }

    /**
     * 构建预览配置数组（便于外部或单元测试校验）。
     *
     * @return array
     */
    public function buildPreviewConfig(): array
    {
        $cdn = $this->resolveCdn();
        $themeMode = $this->resolveThemeMode();
        $contentTheme = $this->explicitContentTheme ?: ($themeMode === 'dark' ? 'dark' : 'light');

        $defaults = [
            'cdn'  => $cdn,
            'lang' => FormVditor::resolveLocale($this->resolveLang()),
            'mode' => $themeMode === 'dark' ? 'dark' : 'light',
            'markdown' => [
                'sanitize'   => true,
                'inlineMath' => true,
            ],
            'hljs' => [
                'enable' => true,
                'style'  => $themeMode === 'dark' ? 'github-dark' : 'github',
            ],
            'theme' => [
                'current' => $contentTheme,
            ],
        ];

        $merged = FormVditor::mergeOptionsDeep($defaults, $this->options);

        $finalCdn = VditorServiceProvider::normalizeCdn((string) ($merged['cdn'] ?? $cdn));
        if ($finalCdn === '') {
            $finalCdn = $cdn;
        }
        $merged['cdn'] = $finalCdn;

        if (! isset($merged['theme']['path']) || $merged['theme']['path'] === '') {
            $merged['theme']['path'] = $finalCdn.'/dist/css/content-theme';
        }
        if (! isset($merged['emojiPath']) || $merged['emojiPath'] === '') {
            $merged['emojiPath'] = $finalCdn.'/dist/images/emoji';
        }

        $merged['lang'] = FormVditor::resolveLocale((string) ($merged['lang'] ?? 'auto'));

        $explicitContentTheme = $this->explicitContentTheme;
        if (
            $explicitContentTheme === null
            && isset($this->options['theme']['current'])
            && is_string($this->options['theme']['current'])
            && $this->options['theme']['current'] !== ''
        ) {
            $explicitContentTheme = $this->options['theme']['current'];
        }

        return [
            'options'              => $merged,
            'themeMode'            => $themeMode,
            'explicitContentTheme' => $explicitContentTheme,
            'lazy'                 => $this->lazy,
        ];
    }

    /**
     * 渲染预览视图。
     *
     * @return string
     */
    public function render()
    {
        $wrapperClasses = [];
        if ($this->mobileFrame || $this->width !== null) {
            $wrapperClasses[] = 'dcat-vditor-preview--framed';
        }
        if ($this->mobileFrame) {
            $wrapperClasses[] = 'dcat-vditor-preview--mobile';
        }

        $wrapperStyle = $this->width !== null
            ? 'max-width: '.$this->width.'; margin-left: auto; margin-right: auto;'
            : '';

        return Admin::view('ugeek.dcat-admin-vditor::show.vditor', [
            'value'             => $this->stringifyValue($this->value),
            'previewConfigJson' => FormVditor::encodeSafeJson($this->buildPreviewConfig()),
            'assetAlias'        => VditorServiceProvider::resolveAssetAlias(),
            'wrapperClass'      => implode(' ', $wrapperClasses),
            'wrapperStyle'      => $wrapperStyle,
        ]);
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        try {
            return (string) $this->render();
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * @param  mixed  $value
     * @return string
     */
    protected function stringifyValue($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_scalar($value) || (is_object($value) && method_exists($value, '__toString'))) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return $encoded === false ? '' : $encoded;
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
     * @return string
     */
    protected function resolveLang(): string
    {
        if ($this->lang !== null && $this->lang !== '') {
            return $this->lang;
        }

        try {
            $lang = (string) VditorServiceProvider::setting('lang', 'auto');
            if ($lang !== '') {
                return $lang;
            }
        } catch (Throwable $e) {
        }

        return 'auto';
    }

    /**
     * @return string
     */
    protected function resolveThemeMode(): string
    {
        if ($this->themeMode !== null) {
            return $this->themeMode;
        }

        try {
            $mode = (string) VditorServiceProvider::setting('theme', 'auto');
            if (in_array($mode, ['auto', 'classic', 'dark'], true)) {
                return $mode;
            }
        } catch (Throwable $e) {
        }

        return 'auto';
    }
}
