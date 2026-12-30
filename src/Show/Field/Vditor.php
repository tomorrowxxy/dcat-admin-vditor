<?php

namespace Tomorrowxxy\DcatAdminVditor\Show\Field;

use Dcat\Admin\Admin;
use Dcat\Admin\Show\AbstractField;
use Tomorrowxxy\DcatAdminVditor\Form\Field\Vditor as FormVditor;
use Tomorrowxxy\DcatAdminVditor\VditorServiceProvider;
use Throwable;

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
     * 渲染 Markdown 预览视图。
     *
     * @param  array  $options
     * @return string
     */
    public function render(array $options = [])
    {
        $cdn = $this->resolveCdn();
        $themeMode = $this->resolveThemeMode();

        $defaults = [
            'cdn'  => $cdn,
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
                'path'    => $cdn.'/dist/css/content-theme',
            ],
            'emojiPath' => $cdn.'/dist/images/emoji',
        ];

        $merged = FormVditor::mergeOptionsDeep($defaults, $options);

        $previewConfig = [
            'options'   => $merged,
            'themeMode' => $themeMode,
        ];

        return Admin::view('tomorrowxxy.dcat-admin-vditor::show.vditor', [
            'value'             => (string) ($this->value ?? ''),
            'previewConfigJson' => FormVditor::encodeSafeJson($previewConfig),
            'assetAlias'        => '@tomorrowxxy.dcat-admin-vditor',
        ]);
    }

    /**
     * @return string
     */
    protected function resolveCdn(): string
    {
        try {
            return VditorServiceProvider::resolveCdn();
        } catch (Throwable $e) {
            return '/vendor/dcat-admin-extensions/tomorrowxxy/dcat-admin-vditor/vditor';
        }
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
