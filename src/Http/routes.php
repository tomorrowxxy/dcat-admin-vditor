<?php

use Illuminate\Support\Facades\Route;
use Tomorrowxxy\DcatAdminVditor\Http\Controllers\UploadController;

Route::post('dcat-vditor/upload', [UploadController::class, 'upload'])
    ->name('dcat-vditor.upload');
