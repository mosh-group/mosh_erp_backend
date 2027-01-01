<?php

use App\Http\Controllers\OperationsFinanceController;
use Illuminate\Support\Facades\Route;

Route::prefix('operations/finance')->controller(OperationsFinanceController::class)->group(function () {
    Route::get('settings', 'settings');
    Route::post('settings', 'configure');
    Route::get('inbox', 'inbox');
    Route::get('{id}', 'show')->whereUlid('id');
    Route::post('{id}/submit', 'submit')->whereUlid('id');
    Route::post('{id}/decision', 'decide')->whereUlid('id');
    Route::get('{id}/file/{key}', 'file')->whereUlid('id')->where('key', '[a-f0-9]{32}');
});
