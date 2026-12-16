<?php

use App\Http\Controllers\SystemChangeController;
use Illuminate\Support\Facades\Route;

Route::prefix('system-changes')->controller(SystemChangeController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'post')->middleware('throttle:30,1,system-changes:');
    Route::post('{id}/replies', 'post')->whereUlid('id')->middleware('throttle:30,1,system-changes:');
    Route::patch('{id}', 'status')->whereUlid('id');
    Route::get('{id}/images/{imageId}', 'image')->whereUlid(['id', 'imageId']);
});
