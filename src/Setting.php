<?php

namespace Ugeek\DcatAdminVditor;

use Dcat\Admin\Extend\Setting as Form;
use InvalidArgumentException;
use Ugeek\DcatAdminVditor\Support\FileValidator;

class Setting extends Form
{
    public function title()
    {
        return $this->trans('vditor.setting_title');
    }

    public function form()
    {
        $this->text('cdn', $this->trans('vditor.cdn'))
            ->help($this->trans('vditor.cdn_help'));

        $this->select('mode', $this->trans('vditor.mode'))
            ->options([
                'ir'      => $this->trans('vditor.mode_ir'),
                'wysiwyg' => $this->trans('vditor.mode_wysiwyg'),
                'sv'      => $this->trans('vditor.mode_sv'),
            ])
            ->default('ir')
            ->required();

        $this->select('theme', $this->trans('vditor.theme'))
            ->options([
                'auto'    => $this->trans('vditor.theme_auto'),
                'classic' => $this->trans('vditor.theme_classic'),
                'dark'    => $this->trans('vditor.theme_dark'),
            ])
            ->default('auto')
            ->required();

        $this->select('lang', $this->trans('vditor.lang'))
            ->options([
                'auto'  => $this->trans('vditor.lang_auto'),
                'zh_CN' => '简体中文 (zh_CN)',
                'zh_TW' => '繁體中文 (zh_TW)',
                'en_US' => 'English (en_US)',
                'ja_JP' => '日本語 (ja_JP)',
                'ko_KR' => '한국어 (ko_KR)',
                'de_DE' => 'Deutsch (de_DE)',
                'fr_FR' => 'Français (fr_FR)',
                'es_ES' => 'Español (es_ES)',
                'ru_RU' => 'Русский (ru_RU)',
                'pt_BR' => 'Português (pt_BR)',
                'sv_SE' => 'Svenska (sv_SE)',
                'vi_VN' => 'Tiếng Việt (vi_VN)',
            ])
            ->default('auto')
            ->required();

        $this->number('height', $this->trans('vditor.height'))
            ->min(180)
            ->max(2000)
            ->default(460)
            ->required();

        $this->switch('toolbar_pin', $this->trans('vditor.toolbar_pin'))
            ->default(true);

        $this->switch('counter', $this->trans('vditor.counter'))
            ->default(true);

        $this->switch('outline', $this->trans('vditor.outline'))
            ->default(false);

        $this->switch('sanitize', $this->trans('vditor.sanitize'))
            ->default(true)
            ->help($this->trans('vditor.sanitize_help'));

        $this->divider($this->trans('vditor.upload_section'));

        $this->switch('upload_enable', $this->trans('vditor.upload_enable'))
            ->default(true);

        $this->text('upload_disk', $this->trans('vditor.upload_disk'))
            ->help($this->trans('vditor.upload_disk_help'));

        $this->text('upload_directory', $this->trans('vditor.upload_directory'))
            ->default('vditor/images')
            ->help($this->trans('vditor.upload_directory_help'));

        $this->number('upload_max_size', $this->trans('vditor.upload_max_size'))
            ->min(1)
            ->max(100)
            ->default(10)
            ->help($this->trans('vditor.upload_max_size_help'));

        $this->text('upload_extensions', $this->trans('vditor.upload_extensions'))
            ->default(implode(',', FileValidator::DEFAULT_ALLOWED_EXTENSIONS))
            ->help($this->trans('vditor.upload_extensions_help'));

        $this->divider($this->trans('vditor.advanced_section'));

        $this->textarea('extra_options', $this->trans('vditor.extra_options'))
            ->rows(5)
            ->help($this->trans('vditor.extra_options_help'));
    }

    /**
     * 处理配置保存请求，捕获参数校验异常并转为友好的 Dcat 错误提示。
     *
     * @param  array  $input
     * @return \Dcat\Admin\Http\JsonResponse
     */
    public function handle(array $input)
    {
        try {
            $formatted = $this->formatInput($input);
        } catch (InvalidArgumentException $e) {
            return $this->response()->error($e->getMessage());
        }

        $this->extension()->config($formatted);

        return $this->response()->success(trans('admin.save_succeeded'))->refresh();
    }

    /**
     * 校验并规范化后台保存的配置项。
     *
     * @param  array  $input
     * @return array
     */
    protected function formatInput(array $input)
    {
        $cdn = trim((string) ($input['cdn'] ?? ''));
        if ($cdn !== '') {
            $cdn = VditorServiceProvider::normalizeCdn($cdn);
            $isRelative = strpos($cdn, '/') === 0 && strpos($cdn, '//') !== 0;
            $isHttpUrl = (bool) preg_match('#^https?://#i', $cdn) && filter_var($cdn, FILTER_VALIDATE_URL) !== false;
            if (! $isRelative && ! $isHttpUrl) {
                throw new InvalidArgumentException($this->trans('vditor.invalid_cdn'));
            }
        }
        $input['cdn'] = $cdn;

        $dir = trim((string) ($input['upload_directory'] ?? ''));
        $input['upload_directory'] = FileValidator::sanitizeDirectory($dir !== '' ? $dir : 'vditor/images');

        $extensions = FileValidator::normalizeAllowedExtensions($input['upload_extensions'] ?? '');
        $input['upload_extensions'] = implode(',', $extensions);

        $input['height'] = max(180, (int) ($input['height'] ?? 460));
        $input['upload_max_size'] = max(1, min(100, (int) ($input['upload_max_size'] ?? 10)));

        $extra = trim((string) ($input['extra_options'] ?? ''));
        if ($extra !== '') {
            $decoded = json_decode($extra, true);
            $isList = is_array($decoded) && $decoded !== [] && array_keys($decoded) === range(0, count($decoded) - 1);
            if (! is_array($decoded) || $isList || json_last_error() !== JSON_ERROR_NONE) {
                throw new InvalidArgumentException($this->trans('vditor.invalid_extra_options'));
            }
        }
        $input['extra_options'] = $extra;

        return $input;
    }
}
