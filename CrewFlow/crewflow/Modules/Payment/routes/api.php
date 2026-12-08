<?php

use Illuminate\Support\Facades\Route;
use Modules\Payment\Http\Controllers\Api\AccountingSettingsController;
use Modules\Payment\Http\Controllers\Api\AssignmentCompletionController;
use Modules\Payment\Http\Controllers\Api\WorkConfirmationController;
use Modules\Payment\Http\Controllers\Api\WorkCostController;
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

    // The company's accounting settings: everyone logged in may read them (currency), settings.manage changes them.
    Route::get('accounting-settings', [AccountingSettingsController::class, 'show']);
    Route::put('accounting-settings', [AccountingSettingsController::class, 'update'])->middleware('permission:settings.manage');

    // The company: review the handed-in hours, correct and approve them.
    Route::middleware('permission:shifts.dispatch')->group(function () {
        Route::get('work-confirmations/review', [WorkConfirmationController::class, 'review']);
        Route::post('work-confirmations/{confirmation}/approve', [WorkConfirmationController::class, 'approve']);
        // Already approved hours can still be corrected (until the client paid for them).
        Route::post('work-confirmations/{confirmation}/correct', [WorkConfirmationController::class, 'correct']);
        // The small accounting: monthly costs of the approved shifts, with extra costs the company can add.
        Route::get('work-costs', [WorkCostController::class, 'index']);
        Route::get('work-costs/export', [WorkCostController::class, 'export']);
        Route::post('work-logs/bulk-pay', [WorkCostController::class, 'bulkPay']);
        Route::post('work-logs/{workLog}/pay', [WorkCostController::class, 'setPay']);
        Route::post('work-logs/{workLog}/costs', [WorkCostController::class, 'store']);
        Route::delete('work-log-costs/{cost}', [WorkCostController::class, 'destroy']);
        // Shifts that started where the worker handed in nothing: the company enters the hours (and approves) itself.
        Route::get('work-confirmations/missing', [WorkConfirmationController::class, 'missing']);
        Route::post('assignments/{assignment}/work-confirmation/enter', [WorkConfirmationController::class, 'enter']);
    });
});
