<?php

namespace Ugeek\DcatAdminVditor\Show\Field;

use Dcat\Admin\Admin;
use Dcat\Admin\Show\AbstractField;
use Throwable;
use Ugeek\DcatAdminVditor\Form\Field\Vditor as FormVditor;
use Ugeek\DcatAdminVditor\VditorServiceProvider;

/**
 * Dcat Admin Show 详情页 Vditor Markdown 安全预览字段。
 */
class Vditor extends AbstractField
{
    /**
     * @var bool
     */
    public $escape = false;

    /**
     * 渲染 Markdown 预览视图（详情页默认强制开启 XSS 净化）。
     *
     * @param  array|null  $options
     * @return string
     */
    public function render($options = [])
    {
        $options = is_array($options) ? $options : [];
        $cdn = $this->resolveCdn();
        $themeMode = $this->resolveThemeMode();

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
                'current' => $themeMode === 'dark' ? 'dark' : 'light',
            ],
        ];

        $merged = FormVditor::mergeOptionsDeep($defaults, $options);

        // 规范化最终 CDN 并同步派生未显式覆盖的 theme.path / emojiPath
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

        // 强制映射为 Vditor 4.0.1 合法语言枚举，防止 Vditor.preview() 异步抛错
        $merged['lang'] = FormVditor::resolveLocale((string) ($merged['lang'] ?? 'auto'));

        $explicitContentTheme = (isset($options['theme']['current']) && is_string($options['theme']['current']) && $options['theme']['current'] !== '')
            ? $options['theme']['current']
            : null;

        $previewConfig = [
            'options'              => $merged,
            'themeMode'            => $themeMode,
            'explicitContentTheme' => $explicitContentTheme,
        ];

        return Admin::view('ugeek.dcat-admin-vditor::show.vditor', [
            'value'             => $this->stringifyValue($this->value),
            'previewConfigJson' => FormVditor::encodeSafeJson($previewConfig),
            'assetAlias'        => VditorServiceProvider::resolveAssetAlias(),
        ]);
    }

    /**
     * 安全地将模型字段值转为字符串，兼容标量、JSON 数组与可转字符串对象。
     *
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
            return VditorServiceProvider::resolveCdn();
        } catch (Throwable $e) {
            return '/vendor/dcat-admin-extensions/ugeek/dcat-admin-vditor/vditor';
        }
    }

    /**
     * @return string
     */
    protected function resolveLang(): string
    {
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
