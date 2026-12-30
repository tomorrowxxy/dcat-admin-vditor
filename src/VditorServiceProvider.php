<?php

namespace Ugeek\DcatAdminVditor;

use Dcat\Admin\Extend\ServiceProvider;
use Dcat\Admin\Form;
use Dcat\Admin\Show\Field as ShowField;
use Ugeek\DcatAdminVditor\Form\Field\Vditor as FormVditor;
use Ugeek\DcatAdminVditor\Show\Field\Vditor as ShowVditor;

class VditorServiceProvider extends ServiceProvider
{
    /**
     * Vditor 内置静态资源版本号。
     */
    const VDITOR_VERSION = '4.0.1';

    /**
     * 默认前端 JS 资源（相对 resources/assets）。
     *
     * @var array
     */
    protected $js = [
        'vditor/dist/index.min.js',
        'js/vditor-dcat.js',
    ];

    /**
     * 默认前端 CSS 资源（相对 resources/assets）。
     *
     * @var array
     */
    protected $css = [
        'vditor/dist/index.css',
        'css/vditor-dcat.css',
    ];

    /**
     * 允许已登录后台用户直接调用上传接口，跳过细粒度 RBAC 权限拦截。
     * 接口本身受登录认证、CSRF、限流中间件及绑定用户身份的 HMAC 签名载荷保护。
     *
     * @var array
     */
    protected $exceptRoutes = [
        'permission' => [
            'dcat-vditor/upload',
            'dcat-vditor/fetch-image',
        ],
    ];

    /**
     * 初始化扩展（注意：Dcat Admin 基类 boot() 为 final，必须在此方法内完成初始化）。
     */
    public function init()
    {
        parent::init();

        Form::extend('vditor', FormVditor::class);
        ShowField::extend('vditor', ShowVditor::class);
    }

    /**
     * 注册静态资源别名，支持自定义绝对 URL 或站点相对路径 CDN。
     */
    protected function aliasAssets()
    {
        $cdn = self::normalizeCdn((string) $this->config('cdn', ''));
        if ($cdn !== '') {
            $this->js = [
                $cdn.'/dist/index.min.js',
                'js/vditor-dcat.js',
            ];
            $this->css = [
                $cdn.'/dist/index.css',
                'css/vditor-dcat.css',
            ];
        }

        parent::aliasAssets();
    }

    /**
     * 兼容绝对 URL 与以 / 开头的站点相对路径，避免相对路径 CDN 被错误拼接扩展路径前缀。
     *
     * @param  string|array  $files
     * @return mixed
     */
    protected function formatAssetFiles($files)
    {
        if (is_array($files)) {
            return array_map([$this, 'formatAssetFiles'], $files);
        }

        if (is_string($files) && strpos($files, '/') === 0 && strpos($files, '//') !== 0) {
            return $files;
        }

        return parent::formatAssetFiles($files);
    }

    /**
     * 规范化 CDN 地址：去除末尾斜杠及误填的 /dist 后缀。
     *
     * @param  string  $cdn
     * @return string
     */
    public static function normalizeCdn(string $cdn): string
    {
        $cdn = rtrim(trim($cdn), '/');
        if ($cdn === '') {
            return '';
        }

        if (substr($cdn, -5) === '/dist') {
            $cdn = substr($cdn, 0, -5);
        }

        return rtrim($cdn, '/');
    }

    /**
     * 获取扩展资源别名（如 @ugeek.dcat-admin-vditor）。
     *
     * @return string
     */
    public static function resolveAssetAlias(): string
    {
        try {
            $name = static::instance()->getName();
            if (is_string($name) && $name !== '') {
                return '@'.$name;
            }
        } catch (\Throwable $e) {
        }

        return '@ugeek.dcat-admin-vditor';
    }

    /**
     * 获取当前生效的 Vditor CDN 根路径（指向包含 dist/ 的父目录）。
     *
     * @param  string|null  $overrideCdn
     * @return string
     */
    public static function resolveCdn(?string $overrideCdn = null): string
    {
        $custom = self::normalizeCdn((string) ($overrideCdn !== null ? $overrideCdn : static::setting('cdn')));
        if ($custom !== '') {
            return $custom;
        }

        $alias = static::resolveAssetAlias();

        return rtrim((string) admin_asset($alias.'.path/vditor'), '/');
    }

    /**
     * 获取扩展展示别名（通过方法返回以兼容 Composer 2.x 严格 schema 校验，避免 composer.json 顶层非法 alias 字段导致 Packagist 拒收）。
     *
     * @return string
     */
    public function getAlias()
    {
        return parent::getAlias() ?: 'Vditor Markdown Editor';
    }

    /**
     * 扩展后台设置表单。
     *
     * @return Setting
     */
    public function settingForm()
    {
        return new Setting($this);
    }
}
