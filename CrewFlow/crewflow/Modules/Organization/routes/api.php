<?php

use Illuminate\Support\Facades\Route;
use Modules\Organization\Http\Controllers\Api\BranchController;
use Modules\Organization\Http\Controllers\Api\UserBranchController;
use Modules\Organization\Http\Controllers\Api\WorkerBranchController;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('branches', [BranchController::class, 'index']);

    // Besides the home branch, the branches a worker may also see shifts of (whoever edits the worker).
    Route::middleware('permission:users.manage')->group(function () {
        Route::get('users/{user}/extra-branches', [WorkerBranchController::class, 'index']);
        Route::put('users/{user}/extra-branches', [WorkerBranchController::class, 'update']);
    });

    Route::middleware('permission:branches.manage')->group(function () {
        Route::post('branches', [BranchController::class, 'store']);
        Route::put('branches/{branch}', [BranchController::class, 'update']);
        Route::delete('branches/{branch}', [BranchController::class, 'destroy']);

        Route::get('branch-restrictions', [UserBranchController::class, 'all']);
        Route::put('users/{user}/branch-restrictions', [UserBranchController::class, 'replace']);
        Route::get('users/{user}/branch-restrictions', [UserBranchController::class, 'index']);
        Route::post('users/{user}/branch-restrictions', [UserBranchController::class, 'store']);
        Route::delete('users/{user}/branch-restrictions/{branch}', [UserBranchController::class, 'destroy']);
    });
});
