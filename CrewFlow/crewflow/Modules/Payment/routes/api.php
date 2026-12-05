<?php

use Illuminate\Support\Facades\Route;
use Modules\Payment\Http\Controllers\Api\AssignmentCompletionController;
use Modules\Payment\Http\Controllers\Api\WorkConfirmationController;
use Modules\Payment\Http\Controllers\Api\WorkerRatingController;
use Modules\Payment\Http\Controllers\Api\WorkLogController;

Route::middleware('auth:sanctum')->group(function () {
    Route::post('assignments/{assignment}/complete', [AssignmentCompletionController::class, 'store']);
    Route::post('assignments/{assignment}/rate', [WorkerRatingController::class, 'store']);

    Route::get('users/{user}/work-logs', [WorkLogController::class, 'index']);

    // The worker: hand in the hours of a shift with the client's signed confirmation; see approved hours.
    Route::get('work-confirmations', [WorkConfirmationController::class, 'index']);
    Route::post('assignments/{assignment}/work-confirmation', [WorkConfirmationController::class, 'store']);
    // The worker changes what they handed in (times / break / a file) until the company approves it.
    Route::post('work-confirmations/{confirmation}', [WorkConfirmationController::class, 'update']);
    Route::get('work-hours', [WorkConfirmationController::class, 'hours']);
    // The file: the worker themselves, or someone with shifts.dispatch (checked inside).
    Route::get('work-confirmations/{confirmation}/file', [WorkConfirmationController::class, 'download']);

    // The company: review the handed-in hours, correct and approve them.
    Route::middleware('permission:shifts.dispatch')->group(function () {
        Route::get('work-confirmations/review', [WorkConfirmationController::class, 'review']);
        Route::post('work-confirmations/{confirmation}/approve', [WorkConfirmationController::class, 'approve']);
    });
});
