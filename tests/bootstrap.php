<?php

require_once __DIR__.'/../vendor/autoload.php';

if (! class_exists(\Dcat\Admin\Extend\ServiceProvider::class)) {
    require_once __DIR__.'/stubs/dcat-stubs.php';
}
