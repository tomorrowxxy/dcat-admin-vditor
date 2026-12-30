<?php

/**
 * 仅在未安装 Laravel/Symfony/Dcat 宿主框架的独立测试环境中按需加载的轻量桩类。
 * 文件 MIME 检测仍调用真实的 PHP ext-fileinfo (finfo_file)。
 */

namespace Ugeek\DcatAdminVditor\Tests\Support {
    class TestRegistry
    {
        /** @var array */
        public static array $config = [];

        /** @var array<string, object> */
        public static array $disks = [];

        /** @var object|null */
        public static $user = null;

        public static function reset(): void
        {
            self::$config = [];
            self::$disks = [];
            self::$user = null;
        }

        public static function getConfig(string $key, $default = null)
        {
            $segments = explode('.', $key);
            $value = self::$config;
            foreach ($segments as $segment) {
                if (! is_array($value) || ! array_key_exists($segment, $value)) {
                    return $default;
                }
                $value = $value[$segment];
            }

            return $value;
        }
    }
}

namespace Symfony\Component\HttpFoundation\File {
    if (! class_exists(UploadedFile::class)) {
        class UploadedFile
        {
            protected string $path;
            protected string $originalName;
            protected ?string $mimeType;
            protected int $error;
            protected bool $test;

            public function __construct(
                string $path,
                string $originalName,
                ?string $mimeType = null,
                ?int $error = null,
                bool $test = false
            ) {
                $this->path = $path;
                $this->originalName = $originalName;
                $this->mimeType = $mimeType;
                $this->error = $error ?? UPLOAD_ERR_OK;
                $this->test = $test;
            }

            public function isValid(): bool
            {
                return $this->error === UPLOAD_ERR_OK && is_file($this->path);
            }

            public function getSize(): int
            {
                return is_file($this->path) ? (int) filesize($this->path) : 0;
            }

            public function getClientOriginalName(): string
            {
                return $this->originalName;
            }

            public function getClientOriginalExtension(): string
            {
                return (string) pathinfo($this->originalName, PATHINFO_EXTENSION);
            }

            public function getRealPath()
            {
                return realpath($this->path);
            }

            public function getMimeType(): ?string
            {
                if (! is_file($this->path)) {
                    return null;
                }
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo === false) {
                    return $this->mimeType;
                }
                $detected = finfo_file($finfo, $this->path);
                if (PHP_VERSION_ID < 80500) {
                    finfo_close($finfo);
                }

                return is_string($detected) ? $detected : $this->mimeType;
            }
        }
    }
}

namespace Illuminate\Http {
    use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;

    if (! class_exists(UploadedFile::class)) {
        class UploadedFile extends SymfonyUploadedFile
        {
        }
    }

    if (! class_exists(JsonResponse::class)) {
        class JsonResponse
        {
            /** @var mixed */
            protected $data;
            protected int $status;
            protected array $headers;
            protected int $encodingOptions;

            public function __construct($data = [], int $status = 200, array $headers = [], int $options = 0)
            {
                $this->data = $data;
                $this->status = $status;
                $this->headers = $headers;
                $this->encodingOptions = $options;
            }

            public function getStatusCode(): int
            {
                return $this->status;
            }

            public function getContent(): string
            {
                return (string) json_encode($this->data, $this->encodingOptions);
            }

            public function getData(bool $assoc = false)
            {
                return json_decode($this->getContent(), $assoc);
            }
        }
    }

    if (! class_exists(Request::class)) {
        class Request
        {
            protected array $inputs = [];
            protected array $files = [];
            protected array $headers = [];
            protected string $content = '';

            public static function create(
                string $uri,
                string $method = 'GET',
                array $parameters = [],
                array $cookies = [],
                array $files = [],
                array $server = [],
                ?string $content = null
            ): self {
                $instance = new self();
                $instance->inputs = $parameters;
                $instance->files = $files;
                $instance->content = (string) ($content ?? '');
                foreach ($server as $k => $v) {
                    if (strpos($k, 'HTTP_') === 0) {
                        $headerName = strtolower(str_replace('_', '-', substr($k, 5)));
                        $instance->headers[$headerName] = (string) $v;
                    }
                }

                return $instance;
            }

            public function input(?string $key = null, $default = null)
            {
                if ($key === null) {
                    return $this->inputs;
                }

                return array_key_exists($key, $this->inputs) ? $this->inputs[$key] : $default;
            }

            public function header(?string $key = null, $default = null)
            {
                if ($key === null) {
                    return $this->headers;
                }
                $normalized = strtolower($key);

                return array_key_exists($normalized, $this->headers) ? $this->headers[$normalized] : $default;
            }

            public function getContent(): string
            {
                return $this->content;
            }

            public function file(?string $key = null, $default = null)
            {
                if ($key === null) {
                    return $this->files;
                }

                return array_key_exists($key, $this->files) ? $this->files[$key] : $default;
            }
        }
    }
}

namespace Illuminate\Support {
    if (! class_exists(Fluent::class)) {
        class Fluent
        {
            protected array $attributes = [];

            public function __construct(array $attributes = [])
            {
                $this->attributes = $attributes;
            }
        }
    }
}

namespace Illuminate\Support\Facades {
    use RuntimeException;
    use Ugeek\DcatAdminVditor\Tests\Support\TestRegistry;

    if (! class_exists(Storage::class)) {
        class Storage
        {
            public static function disk(string $name)
            {
                if (! isset(TestRegistry::$disks[$name])) {
                    throw new RuntimeException("Disk [{$name}] not configured in test registry.");
                }

                return TestRegistry::$disks[$name];
            }
        }
    }
}

namespace Illuminate\Contracts\Filesystem {
    if (! interface_exists(Filesystem::class)) {
        interface Filesystem
        {
        }
    }
}

namespace Illuminate\Contracts\Support {
    if (! interface_exists(Renderable::class)) {
        interface Renderable
        {
            public function render();
        }
    }
}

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

            protected function formatAssetFiles($files)
            {
                if (is_array($files)) {
                    return array_map([$this, 'formatAssetFiles'], $files);
                }

                if (is_string($files) && preg_match('#^https?://#i', $files)) {
                    return $files;
                }

                return '@'.$this->getName().'.path/'.trim((string) $files, '/');
            }

            public function getName()
            {
                return $this->name ?: 'ugeek.dcat-admin-vditor';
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
                return array_merge($this->defaultVariables(), $this->variables);
            }

            public function defaultVariables()
            {
                return [
                    'attributes' => '',
                    'options'    => $this->options,
                ];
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
    use Ugeek\DcatAdminVditor\Tests\Support\TestRegistry;

    if (! class_exists(Admin::class)) {
        class Admin
        {
            public static function user()
            {
                return TestRegistry::$user;
            }

            public static function view(string $view, array $data = [])
            {
                return json_encode(['view' => $view, 'data' => $data]);
            }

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
    use Illuminate\Http\JsonResponse;
    use Ugeek\DcatAdminVditor\Tests\Support\TestRegistry;

    if (! function_exists('config')) {
        function config($key = null, $default = null)
        {
            if ($key === null) {
                return TestRegistry::$config;
            }

            return TestRegistry::getConfig((string) $key, $default);
        }
    }

    if (! function_exists('response')) {
        function response()
        {
            return new class {
                public function json($data = [], int $status = 200, array $headers = [], int $options = 0): JsonResponse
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
