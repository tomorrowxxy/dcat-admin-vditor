# Dcat Admin Vditor

基于最新版 **Vditor 4.0.1** 开发的 [Dcat Admin 2.x](https://github.com/jqhph/dcat-admin) Markdown 编辑器扩展，严格遵循 Dcat Admin 扩展规范，内置本地离线静态资源（同时支持自定义 CDN），并针对 Dcat Admin 原生及社区编辑器扩展的常见安全漏洞与前端痛点进行了全面加固。

## 核心特性

- **内置最新 Vditor `4.0.1`**：支持即时渲染 (`ir`)、所见即所得 (`wysiwyg`)、分屏预览 (`sv`) 三种模式，完整支持代码高亮、KaTeX/MathJax 公式（含 4.0.1 `inlineMath`）、Mermaid/ECharts/Graphviz 图表、大纲、字数统计等。
- **开箱即用 & 离线友好**：完整打包 Vditor `4.0.1` 运行时静态资源，启用扩展后自动发布到 `public/vendor/dcat-admin-extensions/ugeek/dcat-admin-vditor`，内网/国内环境零外部 CDN 依赖；也支持在后台设置或字段中切换至 jsDelivr/unpkg/自建 CDN。
- **Form 与 Show 双场景支持**：
  - 表单编辑：`$form->vditor('content', '内容')`
  - 详情安全渲染：`$show->field('content', '内容')->vditor()`
- **深度适配 Dcat Admin 前端机制**：
  - 完整兼容 **PJAX** 局部刷新，页面切换前自动销毁旧实例，杜绝内存泄漏与重复初始化。
  - 兼容 **多实例**、**`hasMany` 动态新增行**、**Modal 弹窗** 及 **Bootstrap Tab 切换**。
  - **暗黑模式实时联动**：`theme('auto')` 自动跟随 Dcat Admin `dark-mode` 初始化及实时切换，无需刷新页面。
  - 捕获阶段表单提交同步：确保在 Dcat `ajaxSubmit` 序列化前同步最新内容。
  - 默认关闭 Vditor `localStorage` 缓存（`cache.enable = false`），彻底避免后台编辑多条记录时互相串数据；主动开启缓存时自动生成唯一 `cache.id` 防止报错。
  - 修复 Vditor 默认 `upload.filename` 正则过滤所有中文字符的问题，保留中文文件名同时净化危险字符。
- **安全加固（修复 Dcat Admin 同类扩展常见已知漏洞）**：
  - **防任意文件上传 / RCE**：高危扩展名硬黑名单 + 白名单 + `finfo` 真实 MIME 检测 + 位图 `getimagesize()` 校验 + 不可预测随机存储文件名 + 单次文件数与大小上限。
  - **防目录穿越与任意 Disk 越权写入**：拒绝客户端直接传递 `disk` / `dir` / `max_size` / `extensions`，字段级上传配置统一使用基于 `app.key` 的 **HMAC-SHA256 签名载荷**（带过期时间）+ 严格目录路径净化。
  - **CSRF Token 安全传递**：通过 `X-CSRF-TOKEN` HTTP Header 传递，避免将 `_token` 暴露在 URL Query 中导致日志或 Referer 泄露。
  - **防存储型 / DOM 型 XSS**：
    - 升级至已修复媒体渲染 DOM XSS 的 Vditor `4.0.1`。
    - Blade 模板使用 `{{ $value }}` 转义输出，防止 `</textarea><script>` 逃逸。
    - 前端配置 JSON 使用 `JSON_HEX_TAG` 等安全标志编码，防止 `</script>` 注入。
    - `preview.markdown.sanitize` 默认开启 `true`；SVG 默认不在允许上传白名单内（即使手动开启也会拦截含 `<script>` / `on*` / `javascript:` 的恶意 SVG）。
    - 上传响应键名与错误信息严格净化，防止 Vditor 提示框与 WYSIWYG 属性注入。
  - **防 SSRF**：默认关闭 `upload.linkToImgUrl` 外链抓图。

## 环境要求

- PHP >= 7.4（需启用 `fileinfo`、`json` 扩展，已兼容 PHP 7.4 ~ 8.5）
- Dcat Admin 2.x（兼容官方版及各类社区维护分支，扩展包不强绑定 `dcat/laravel-admin` 依赖以避免与社区 fork 冲突）

## 安装

### 1. Composer 安装

```bash
composer require ugeek/dcat-admin-vditor
```

或在本地开发时通过 Composer `path` / `vcs` 仓库引入，也可直接放入 `dcat-admin-extensions/ugeek/dcat-admin-vditor`。

### 2. 启用扩展

进入 Dcat Admin 后台 **「开发工具 -> 扩展」**，找到 `ugeek.dcat-admin-vditor`（**Vditor Markdown Editor**），点击 **「更新」**（自动发布静态资源）并 **「启用」**。

如需手动重新发布静态资源：

```bash
php artisan admin:ext-update ugeek.dcat-admin-vditor
# 或
php artisan vendor:publish --tag=ugeek.dcat-admin-vditor --force
```

## 使用方式

### 1. 在 Form 中使用

```php
// 基础用法
$form->vditor('content', '文章内容');

// 常用链式配置
$form->vditor('content', '文章内容')
    ->mode('sv')                              // 编辑模式：ir / wysiwyg / sv
    ->previewMode('both')                     // 分屏预览模式：both / editor
    ->previewDevice('mobile')                 // 默认预览设备：desktop / tablet / mobile
    ->theme('auto')                           // 主题：auto(跟随Dcat暗黑模式) / classic / dark
    ->contentTheme('wechat')                  // 内容主题：light / dark / wechat / ant-design
    ->height(520)                             // 高度（px 或 'auto'）
    ->minHeight(300)                          // 最小高度
    ->lang('zh_CN')                           // 语言：auto / zh_CN / zh_TW / en_US / ja_JP 等
    ->disk('public')                          // 上传存储 Disk（通过 HMAC 签名安全下发）
    ->directory('articles/images')            // 上传目录（亦兼容 ->imageDirectory()）
    ->maxFileSize(5)                          // 单文件上限（MB）
    ->allowedExtensions(['jpg', 'jpeg', 'png', 'gif', 'webp']) // 允许扩展名
    ->enableLinkToImg()                       // 开启内置外链/Base64 安全转存（默认关闭；注：Vditor 4.0.1 在 ir/wysiwyg 模式下粘贴外链自动触发，sv 模式不触发）
    ->outline(true, 'left')                   // 开启大纲
    ->counter(true, 10000, 'markdown')        // 开启字数统计
    ->inlineMath(true)                        // 行内数学公式（Vditor 4.0.1+）
    ->sanitize(true)                          // XSS 过滤（默认 true）
    ->options([                               // 深度合并任意 Vditor 原生配置
        'preview' => [
            'hljs' => [
                'lineNumber' => true,
            ],
        ],
    ]);

// 禁用上传 / 自定义上传接口 / 粘贴外链图片自动转存接口
$form->vditor('note')->disableUpload();
$form->vditor('body')
    ->uploadUrl('custom/vditor-upload')        // 亦兼容 ->imageUrl()，站内路径自动生成相对路径
    ->linkToImgUrl('custom/vditor-fetch-img'); // 粘贴飞书/公众号等外链图片自动转存，完成后自动同步表单值

// 只读或禁用
$form->vditor('readonly_md')->readOnly();
$form->vditor('disabled_md')->disable();

// 自定义 CDN（指向包含 dist 目录的根路径）
$form->vditor('content')->cdn('https://cdn.jsdelivr.net/npm/vditor@4.0.1');
```

### 2. 在 Show 详情页中使用

```php
$show->field('content', '文章内容')->vditor();

// 可传入额外 Vditor.preview 选项
$show->field('content', '文章内容')->vditor([
    'hljs' => [
        'lineNumber' => true,
    ],
]);
```

### 3. 在 Grid Modal 或任意页面使用 `VditorPreview` Widget

```php
use Dcat\Admin\Widgets\Modal;
use Ugeek\DcatAdminVditor\Widgets\VditorPreview;

$grid->column('preview', '预览')->display('查看')->modal(function ($modal) {
    $modal->title($this->title);

    return VditorPreview::make($this->content)
        ->mobile(390)            // 移动端 390px 居中框（也支持 ->tablet() 或 ->width(640)）
        ->contentTheme('wechat') // light / dark / wechat / ant-design（暗黑后台搭配 wechat 等浅色内容主题会自动使用浅色画布）
        ->theme('auto');         // Modal 隐藏态默认自动懒渲染，弹窗打开时才渲染
});
```

### 4. 在后台可视化配置全局默认值

进入 Dcat Admin 后台 **「开发工具 -> 扩展」**，点击本扩展的 **「设置」** 按钮，可统一配置：

- 自定义 CDN 地址（留空使用本地资源）
- 默认编辑模式、默认预览设备（`preview_device`）、主题、语言、高度
- 工具栏固定、字数统计、大纲、XSS 过滤开关
- 文件上传开关、默认 Disk、上传目录、大小上限、扩展名白名单
- 高级 JSON 配置（深度合并到全局初始化参数）

## 路由与权限说明

- 扩展自动注册后台上传路由：`POST /{admin_prefix}/dcat-vditor/upload`
- 扩展同时注册可选外链/Base64 图片转存路由：`POST /{admin_prefix}/dcat-vditor/fetch-image`（默认带 `throttle:30,1` 限流，且仅对显式调用 `->enableLinkToImg()` 签发的 HMAC 令牌放行，普通表单令牌会被 403 拒绝）
- 上述路由均位于 Dcat Admin 认证与 CSRF 中间件组内（未登录用户无法访问），并配置了 `exceptRoutes['permission']` 跳过细粒度 RBAC 权限拦截，确保拥有表单访问权限的非超级管理员也能正常上传或转存图片。

## 运行测试

```bash
# PHP 单元测试与安全集成测试
composer install
vendor/bin/phpunit --testdox

# 前端 JS 集成测试
node tests/frontend/vditor-dcat.test.mjs
```

## License

MIT License. Bundled Vditor assets are copyright Vanessa219 under the MIT License.
