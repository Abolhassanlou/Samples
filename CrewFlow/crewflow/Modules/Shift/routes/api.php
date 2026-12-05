<?php

use Illuminate\Support\Facades\Route;
use Modules\Shift\Http\Controllers\Api\AssignmentController;
use Modules\Shift\Http\Controllers\Api\CancellationRequestController;
use Modules\Shift\Http\Controllers\Api\EventBranchAccessController;
use Modules\Shift\Http\Controllers\Api\EventController;
use Modules\Shift\Http\Controllers\Api\EventFileController;
use Modules\Shift\Http\Controllers\Api\EventTeamController;
use Modules\Shift\Http\Controllers\Api\EventWorkerAccessController;
use Modules\Shift\Http\Controllers\Api\ShiftController;
use Modules\Shift\Http\Controllers\Api\ShiftInterestController;
use Modules\Shift\Http\Controllers\Api\ShiftPositionController;
use Modules\Shift\Http\Controllers\Api\ShiftQualificationController;
use Modules\Shift\Http\Controllers\Api\ShiftRoleController;
use Modules\Shift\Http\Controllers\Api\TransportGroupController;

Route::middleware('auth:sanctum')->group(function () {
    // Viewing: any authenticated company user.
    Route::get('events', [EventController::class, 'index']);
    Route::get('events/{event}', [EventController::class, 'show']);
    Route::get('events/{event}/shifts', [EventController::class, 'shifts']);

    // Files of an event: admins always, a worker once confirmed (the controller checks).
    Route::get('events/{event}/files', [EventFileController::class, 'index']);
    Route::get('events/{event}/files/{file}/download', [EventFileController::class, 'download']);

    Route::get('shift-roles', [ShiftRoleController::class, 'index']);

    Route::get('shifts', [ShiftController::class, 'index']);
    Route::get('shifts/{shift}', [ShiftController::class, 'show']);
    Route::get('shifts/{shift}/positions', [ShiftPositionController::class, 'index']);

    // Creating/editing: dispatcher or admin.
    Route::middleware('permission:shifts.create')->group(function () {
        Route::post('events', [EventController::class, 'store']);
        Route::put('events/{event}', [EventController::class, 'update']);
        Route::delete('events/{event}', [EventController::class, 'destroy']);
        Route::post('events/{event}/shifts', [EventController::class, 'addShifts']);
        Route::post('events/{event}/cancel', [EventController::class, 'cancel']);
        Route::post('events/{event}/files', [EventFileController::class, 'store']);
        Route::post('events/{event}/files/{file}', [EventFileController::class, 'update']);
        Route::delete('events/{event}/files/{file}', [EventFileController::class, 'destroy']);

        Route::post('shift-roles', [ShiftRoleController::class, 'store']);
        Route::put('shift-roles/{shift_role}', [ShiftRoleController::class, 'update']);
        Route::delete('shift-roles/{shift_role}', [ShiftRoleController::class, 'destroy']);

        Route::post('shifts', [ShiftController::class, 'store']);
        Route::put('shifts/{shift}', [ShiftController::class, 'update']);
        Route::delete('shifts/{shift}', [ShiftController::class, 'destroy']);

        Route::post('shifts/{shift}/positions', [ShiftPositionController::class, 'store']);
        Route::put('shifts/{shift}/positions/{position}', [ShiftPositionController::class, 'update']);
        Route::delete('shifts/{shift}/positions/{position}', [ShiftPositionController::class, 'destroy']);

        Route::post('shifts/{shift}/qualifications', [ShiftQualificationController::class, 'store']);
        Route::delete('shifts/{shift}/qualifications/{qualification}', [ShiftQualificationController::class, 'destroy']);
    });

    Route::get('shifts/{shift}/qualifications', [ShiftQualificationController::class, 'index']);

    // Expressing/withdrawing interest: any worker, no special permission.
    Route::post('shifts/{shift}/interest', [ShiftInterestController::class, 'store']);
    Route::delete('shifts/{shift}/interest', [ShiftInterestController::class, 'destroy']);

    // A worker's own interests/assignments across every shift — what
    // the Jobs tab uses. Self-scoped, no special permission.
    Route::get('my-interests', [ShiftInterestController::class, 'mine']);
    Route::get('my-assignments', [AssignmentController::class, 'mine']);
    // The teams (car, crew …) the signed-in worker is in.
    Route::get('my-teams', [EventTeamController::class, 'mine']);

    // Dispatching: viewing interested workers + assigning requires shifts.dispatch.
    Route::middleware('permission:shifts.dispatch')->group(function () {
        Route::get('shifts/{shift}/interests', [ShiftInterestController::class, 'index']);
        Route::get('shifts/{shift}/assignments', [AssignmentController::class, 'index']);
        // Who could fill this shift, best match first (qualifications + availability).
        Route::get('shifts/{shift}/candidates', [AssignmentController::class, 'candidates']);
        Route::post('shifts/{shift}/assignments', [AssignmentController::class, 'store']);
        Route::delete('assignments/{assignment}', [AssignmentController::class, 'destroy']);

        // Teams inside an event: a car, a crew, a station — per day, with a chat each.
        Route::get('events/{event}/teams', [EventTeamController::class, 'index']);
        Route::post('events/{event}/teams', [EventTeamController::class, 'store']);
        Route::post('events/{event}/teams/split', [EventTeamController::class, 'split']);
        Route::post('events/{event}/teams/copy', [EventTeamController::class, 'copy']);
        Route::put('events/{event}/teams/{team}', [EventTeamController::class, 'update']);
        Route::delete('events/{event}/teams/{team}', [EventTeamController::class, 'destroy']);
        Route::post('events/{event}/teams/{team}/members', [EventTeamController::class, 'addMember']);
        Route::delete('events/{event}/teams/{team}/members/{workerId}', [EventTeamController::class, 'removeMember'])->whereNumber('workerId');

        Route::get('events/{event}/transport-groups', [TransportGroupController::class, 'index']);
        Route::post('events/{event}/transport-groups', [TransportGroupController::class, 'store']);
        Route::put('events/{event}/transport-groups/{transportGroup}', [TransportGroupController::class, 'update']);
        Route::delete('events/{event}/transport-groups/{transportGroup}', [TransportGroupController::class, 'destroy']);

        Route::get('cancellation-requests', [CancellationRequestController::class, 'index']);
        Route::post('cancellation-requests/{cancellationRequest}/approve', [CancellationRequestController::class, 'approve']);
        Route::post('cancellation-requests/{cancellationRequest}/reject', [CancellationRequestController::class, 'reject']);

        Route::get('events/{event}/branch-access', [EventBranchAccessController::class, 'index']);
        Route::post('events/{event}/branch-access', [EventBranchAccessController::class, 'store']);
        Route::delete('events/{event}/branch-access/{branchAccess}', [EventBranchAccessController::class, 'destroy']);

        Route::get('events/{event}/worker-access', [EventWorkerAccessController::class, 'index']);
        Route::post('events/{event}/worker-access', [EventWorkerAccessController::class, 'store']);
        Route::delete('events/{event}/worker-access/{workerAccess}', [EventWorkerAccessController::class, 'destroy']);
    });

    // A worker requesting cancellation of their own assignment — no
    // special permission, the controller checks ownership.
    Route::post('assignments/{assignment}/cancellation-request', [CancellationRequestController::class, 'store']);

    // A worker confirming their own assignment — no special permission,
    // the controller checks the assignment belongs to the requester.
    Route::post('assignments/{assignment}/confirm', [AssignmentController::class, 'confirm']);
});
