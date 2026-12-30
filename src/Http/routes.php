<?php

use Illuminate\Support\Facades\Route;
use Ugeek\DcatAdminVditor\Http\Controllers\UploadController;

Route::post('dcat-vditor/upload', [UploadController::class, 'upload'])
    ->middleware('throttle:60,1')
    ->name('dcat-vditor.upload');
