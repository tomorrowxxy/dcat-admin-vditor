<?php

use Illuminate\Support\Facades\Route;
use Ugeek\DcatAdminVditor\Http\Controllers\UploadController;

Route::post('dcat-vditor/upload', [UploadController::class, 'upload'])
    ->middleware('throttle:60,1')
    ->name('dcat-vditor.upload');

Route::post('dcat-vditor/fetch-image', [UploadController::class, 'fetchImage'])
    ->middleware('throttle:30,1')
    ->name('dcat-vditor.fetch-image');
