<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\R34WorkflowController as W;
use App\Http\Controllers\TaskServicesController;
use App\Http\Controllers\SalesTaskBillingController;
use App\Http\Controllers\KeyAccountTaskController;
Route::prefix('r34')->group(function(){
    Route::get('hierarchy',[W::class,'hierarchy']);Route::put('hierarchy',[W::class,'saveHierarchy']);
    Route::get('approvals',[W::class,'inbox']);Route::post('approvals/hr',[W::class,'hrDecision']);
    Route::post('damage',[W::class,'damage']);Route::post('damage/{id}/decision',[W::class,'damageDecision']);Route::post('damage/{id}/execute',[W::class,'damageExecute']);
    Route::get('chat',[W::class,'chat']);Route::post('chat/send',[W::class,'send']);Route::post('chat/change',[W::class,'change']);
    Route::get('cancellations',[W::class,'cancellations']);
    Route::post('cancellations',[W::class,'cancelRequest'])->middleware('throttle:20,60,r34-cancel-request:');
    Route::get('cancellations/{id}/code',[W::class,'code'])->middleware('throttle:10,1,r34-cancel-code:');
    Route::post('cancellations/{id}/confirm',[W::class,'confirm'])->middleware('throttle:6,1,r34-cancel-confirm:');
    Route::post('cancellations/{id}/approve',[W::class,'approveCancellation']);
    Route::post('cancellations/{id}/reject',[W::class,'reject']);
    Route::get('cancelled-tasks',[W::class,'cancelled']);
    Route::post('cancelled-tasks/cancel',[W::class,'cancelDirectly']);
    Route::post('cancelled-tasks/restore',[W::class,'restoreCancelled']);
    Route::get('deadline',[W::class,'deadline']);
    Route::get('task-services', [TaskServicesController::class, 'show']);
    Route::post('task-services', [TaskServicesController::class, 'store']);
    Route::post('task-services/create-task', [TaskServicesController::class, 'createTask']);
    Route::get('sales-task-billing', [SalesTaskBillingController::class, 'index']);
    Route::post('sales-task-billing/{task}/draft', [SalesTaskBillingController::class, 'draft'])->where('task', '.+');
    Route::get('key-account/tasks', [KeyAccountTaskController::class, 'index']);
    Route::post('key-account/tasks/{task}', [KeyAccountTaskController::class, 'perform'])->where('task', '.+');
});
