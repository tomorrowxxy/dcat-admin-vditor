<?php

/**
 * 仅在测试环境未安装 Dcat Admin 时加载的轻量桩类，用于脱离宿主框架运行单元测试。
 */

namespace Dcat\Admin\Support {
    if (! class_exists(Helper::class)) {
        class Helper
        {
            public static function array($value, bool $filter = true): array
            {
                if ($value === null || $value === '' || $value === []) {
                    return [];
                }
                if (is_array($value)) {
                    return $filter ? array_filter($value, function ($v) {
                        return $v !== '' && $v !== null;
                    }) : $value;
                }

                return (array) $value;
            }
        }
    }
}

namespace Dcat\Admin\Extend {
    if (! class_exists(ServiceProvider::class)) {
        abstract class ServiceProvider
        {
            public $composerProperty;
            protected $app;
            protected $name;
            protected $packageName;
            protected $js = [];
            protected $css = [];
            protected $config = [];
            protected $exceptRoutes = [];

            public function __construct($app = null)
            {
                $this->app = $app;
            }

            final public function boot()
            {
                $this->init();
            }

            public function init()
            {
                $this->aliasAssets();
            }

            protected function aliasAssets()
            {
            }

            public function getName()
            {
                return $this->name ?: 'tomorrowxxy.dcat-admin-vditor';
            }

            public function getAlias()
            {
                if (! $this->composerProperty) {
                    return null;
                }

                return $this->composerProperty->alias ?? null;
            }

            public function config($key = null, $default = null)
            {
                if ($key === null) {
                    return $this->config;
                }

                return $this->config[$key] ?? $default;
            }

            public static function setting($key = null, $value = null)
            {
                return null;
            }

            public static function trans($key, $replace = [], $locale = null)
            {
                return $key;
            }

            public static function instance()
            {
                return new static();
            }
        }
    }

    if (! class_exists(Setting::class)) {
        abstract class Setting
        {
            protected $extension;

            public function __construct(?ServiceProvider $extension = null)
            {
                $this->extension = $extension;
            }

            protected function formatInput(array $input)
            {
                return $input;
            }

            protected function trans($key, $replace = [], $locale = null)
            {
                return $key;
            }

            abstract public function form();
        }
    }
}

namespace Dcat\Admin\Form {
    use Dcat\Admin\Support\Helper;
    use Illuminate\Support\Fluent;

    if (! class_exists(Field::class)) {
        class Field
        {
            protected $column;
            protected $label = '';
            protected $value;
            protected $data;
            protected $options = [];
            protected $attributes = [];
            protected $variables = [];
            protected $elementClass = [];
            protected $placeholder;
            protected $view = '';

            public function __construct($column, $arguments = [])
            {
                $this->column = $column;
                $this->label = $arguments[0] ?? (is_string($column) ? $column : '');
            }

            public function options($options = [])
            {
                $this->options = array_merge($this->options, Helper::array($options));

                return $this;
            }

            public function value($value = null)
            {
                if ($value === null) {
                    return $this->value;
                }
                $this->value = $value;

                return $this;
            }

            public function data(?array $data = null)
            {
                if ($data === null) {
                    return $this->data instanceof Fluent ? $this->data : new Fluent((array) $this->data);
                }
                $this->data = new Fluent($data);

                return $this;
            }

            public function placeholder($placeholder = null)
            {
                if ($placeholder === null) {
                    return $this->placeholder ?: 'Input '.$this->label;
                }
                $this->placeholder = $placeholder;

                return $this;
            }

            public function addElementClass($class, bool $normalize = false)
            {
                $this->elementClass = array_values(array_unique(array_merge($this->elementClass, (array) $class)));

                return $this;
            }

            public function addVariables(array $variables = [])
            {
                $this->variables = array_merge($this->variables, $variables);

                return $this;
            }

            public function variables(): array
            {
                return $this->variables;
            }

            public function render()
            {
                return '';
            }
        }
    }
}

namespace Dcat\Admin\Show {
    if (! class_exists(AbstractField::class)) {
        abstract class AbstractField
        {
            protected $value;
            protected $model;
            public $border = true;
            public $escape = false;

            public function setValue($value)
            {
                $this->value = $value;

                return $this;
            }

            abstract public function render();
        }
    }
}

namespace Dcat\Admin {
    use DOMDocument;
    use DOMElement;

    if (! class_exists(Admin::class)) {
        class Admin
        {
            public static function resolveHtml(string $content, array $options = []): array
            {
                $dom = new DOMDocument();
                libxml_use_internal_errors(true);
                $dom->loadHTML('<?xml encoding="utf-8" ?>'.$content);
                libxml_use_internal_errors(false);

                $html = '';
                $script = '';

                foreach (['head', 'body'] as $section) {
                    $node = $dom->getElementsByTagName($section)->item(0);
                    if (! $node) {
                        continue;
                    }
                    foreach ($node->childNodes as $child) {
                        if ($child instanceof DOMElement && $child->tagName === 'script') {
                            $code = trim($child->nodeValue);
                            if ($init = $child->getAttribute('init')) {
                                $init = str_replace("'", "\\'", $init);
                                $script .= "Dcat.init('{$init}', function (\$this, id) { {$code}\n });";
                            } elseif ($code !== '') {
                                $script .= "(function () {{$code}\n})();";
                            }
                            continue;
                        }
                        $html .= trim($dom->saveHTML($child));
                    }
                }

                return ['html' => $html, 'script' => $script];
            }
        }
    }
}

namespace {
    use Illuminate\Container\Container;
    use Illuminate\Http\JsonResponse;

    if (! function_exists('config')) {
        function config($key = null, $default = null)
        {
            $app = Container::getInstance();
            if (! $app || ! $app->bound('config')) {
                return $default;
            }
            $config = $app->make('config');

            return $key === null ? $config : $config->get($key, $default);
        }
    }

    if (! function_exists('response')) {
        function response()
        {
            $app = Container::getInstance();
            if ($app && $app->bound(\Illuminate\Contracts\Routing\ResponseFactory::class)) {
                return $app->make(\Illuminate\Contracts\Routing\ResponseFactory::class);
            }

            return new class {
                public function json($data = [], $status = 200, array $headers = [], $options = 0): JsonResponse
                {
                    return new JsonResponse($data, $status, $headers, $options);
                }
            };
        }
    }

    if (! function_exists('admin_url')) {
        function admin_url($path = '')
        {
            if (preg_match('#^https?://#i', (string) $path)) {
                return (string) $path;
            }
            $prefix = trim((string) config('admin.route.prefix', 'admin'), '/');

            return '/'.trim($prefix.'/'.ltrim((string) $path, '/'), '/');
        }
    }

    if (! function_exists('admin_asset')) {
        function admin_asset($path = '')
        {
            return (string) $path;
        }
    }
}
