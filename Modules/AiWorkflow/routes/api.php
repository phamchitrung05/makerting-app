<?php

use Illuminate\Support\Facades\Route;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowCatalogController;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowController;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowRunController;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowScheduleController;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowVersionController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API cho module AiWorkflow.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/ai-workflow` (RouteServiceProvider gắn `api`).
 * Middleware: `auth:sanctum` và kiểm soát quyền `workflow.*`.
 * CÁC HÀM/METHOD TRONG FILE: closure đăng ký nhóm route quản trị.
 * INPUT/OUTPUT CỦA FILE: cấu hình router → route có phân quyền; version rollback chỉ nhận số.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/ai-workflow')->name('ai_workflow.')->group(function () {
    Route::get('catalog', [AiWorkflowCatalogController::class, 'index'])
        ->middleware('permission:workflow.view')
        ->name('catalog');

    Route::get('schedule/rooms', [AiWorkflowScheduleController::class, 'rooms'])
        ->middleware('permission:workflow.view')
        ->name('schedule.rooms');

    Route::post('schedule/preview', [AiWorkflowScheduleController::class, 'preview'])
        ->middleware('permission:workflow.view')
        ->name('schedule.preview');

    Route::post('workflows/validate-graph', [AiWorkflowController::class, 'validateGraph'])
        ->middleware('permission:workflow.view')
        ->name('workflows.validate_graph');

    Route::apiResource('workflows', AiWorkflowController::class)
        ->middlewareFor('index', 'permission:workflow.view')
        ->middlewareFor('show', 'permission:workflow.view')
        ->middlewareFor('store', 'permission:workflow.create')
        ->middlewareFor('update', 'permission:workflow.update')
        ->middlewareFor('destroy', 'permission:workflow.manage');

    Route::post('workflows/{workflow}/duplicate', [AiWorkflowController::class, 'duplicate'])
        ->middleware('permission:workflow.create')
        ->name('workflows.duplicate');

    Route::post('workflows/{workflow}/archive', [AiWorkflowController::class, 'archive'])
        ->middleware('permission:workflow.manage')
        ->name('workflows.archive');

    Route::post('workflows/{workflow}/publish', [AiWorkflowController::class, 'publish'])
        ->middleware('permission:workflow.publish')
        ->name('workflows.publish');

    Route::get('workflows/{workflow}/versions', [AiWorkflowVersionController::class, 'index'])
        ->middleware('permission:workflow.view')
        ->name('workflows.versions.index');

    Route::post('workflows/{workflow}/versions/{version}/rollback', [AiWorkflowVersionController::class, 'rollback'])
        ->whereNumber('version')
        ->middleware('permission:workflow.publish')
        ->name('workflows.versions.rollback');

    Route::post('workflows/{workflow}/simulate', [AiWorkflowRunController::class, 'simulate'])
        ->middleware('permission:workflow.update')
        ->name('workflows.simulate');

    Route::get('workflows/{workflow}/runs', [AiWorkflowRunController::class, 'index'])
        ->middleware('permission:workflow.view')
        ->name('workflows.runs.index');

    Route::get('workflows/{workflow}/runs/{run}', [AiWorkflowRunController::class, 'show'])
        ->middleware('permission:workflow.view')
        ->name('workflows.runs.show');

    Route::post('workflows/{workflow}/runs/{run}/simulate-timeout', [AiWorkflowRunController::class, 'simulateTimeout'])
        ->middleware('permission:workflow.update')
        ->name('workflows.runs.simulate_timeout');

    Route::post('workflows/{workflow}/runs/{run}/approve', [AiWorkflowRunController::class, 'approve'])
        ->middleware('permission:workflow.manage|workflow.update')
        ->name('workflows.runs.approve');

    Route::post('workflows/{workflow}/runs/{run}/cancel', [AiWorkflowRunController::class, 'cancel'])
        ->middleware('permission:workflow.manage|workflow.update')
        ->name('workflows.runs.cancel');

    Route::post('workflows/{workflow}/runs/{run}/escalate', [AiWorkflowRunController::class, 'escalate'])
        ->middleware('permission:workflow.manage|workflow.update')
        ->name('workflows.runs.escalate');
});
