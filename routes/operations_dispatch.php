<?php

use App\Http\Controllers\OperationsDispatchController;
use Illuminate\Support\Facades\Route;

Route::prefix('operations/dispatch')->controller(OperationsDispatchController::class)->group(function () {
    Route::get('/', 'show');
    Route::get('history', 'history');
    Route::post('/', 'update');
});
