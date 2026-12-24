<?php

use Illuminate\Support\Facades\Route;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowCatalogController;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowController;
use Modules\AiWorkflow\Http\Controllers\AiWorkflowVersionController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API cho module AiWorkflow.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/ai-workflow` (RouteServiceProvider gắn `api`).
 * Middleware: `auth:sanctum` và kiểm soát quyền `workflow.*`.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/ai-workflow')->name('ai_workflow.')->group(function () {
    Route::get('catalog', [AiWorkflowCatalogController::class, 'index'])
        ->middleware('permission:workflow.view')
        ->name('catalog');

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
        ->middleware('permission:workflow.publish')
        ->name('workflows.versions.rollback');
});
