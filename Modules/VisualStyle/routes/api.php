<?php

use Illuminate\Support\Facades\Route;
use Modules\VisualStyle\Http\Controllers\ImageDnaAnalyzeController;
use Modules\VisualStyle\Http\Controllers\VisualStyleController;
use Modules\VisualStyle\Http\Controllers\VisualStyleGenerateController;

/*
 * =====================================================================
 * Route API module VisualStyle — prefix /api/v1/admin/visual-style
 * =====================================================================
 * - GET    /styles/options                : cấu hình schema 5 nhóm DNA & shot presets
 * - POST   /styles/analyze                : giải mã DNA từ ảnh tham chiếu (202 + job)
 * - GET    /styles/analyses/{taskRun}     : poll trạng thái giải mã DNA ảnh
 * - GET    /styles/generations/{taskRun}  : poll trạng thái sinh ảnh thử DNA
 * - POST   /styles/{id}/preview-prompt    : biên dịch trước Prompt 7 lớp (không gọi AI)
 * - POST   /styles/{id}/generate          : sinh ảnh thử từ DNA (202 + queue ai-media)
 * - GET/POST/PUT/DELETE /styles           : CRUD hồ sơ Visual Style
 *
 * Route tĩnh (options/analyze/analyses/generations) khai báo TRƯỚC apiResource
 * để tránh bị parameter `{visual_style}` nuốt.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/visual-style')->name('visual-style.')->group(function () {
    // Static routes trước resource (tránh {visual_style} nuốt).
    Route::get('styles/options', [VisualStyleController::class, 'options'])
        ->middleware('permission:visual.style.view')
        ->name('styles.options');

    Route::post('styles/analyze', [ImageDnaAnalyzeController::class, 'store'])
        ->middleware('permission:visual.style.create')
        ->name('styles.analyze');

    Route::get('styles/analyses/{taskRun}', [ImageDnaAnalyzeController::class, 'show'])
        ->middleware('permission:visual.style.view')
        ->name('styles.analyses.show');

    Route::get('styles/generations/{taskRun}', [VisualStyleGenerateController::class, 'show'])
        ->middleware('permission:visual.style.view')
        ->name('styles.generations.show');

    Route::post('styles/{visual_style}/preview-prompt', [VisualStyleGenerateController::class, 'previewPrompt'])
        ->middleware('permission:visual.style.view')
        ->name('styles.preview-prompt');

    Route::post('styles/{visual_style}/generate', [VisualStyleGenerateController::class, 'store'])
        ->middleware('permission:visual.generate')
        ->name('styles.generate');

    Route::apiResource('styles', VisualStyleController::class)
        ->parameters(['styles' => 'visual_style'])
        ->middlewareFor('index', 'permission:visual.style.view')
        ->middlewareFor('show', 'permission:visual.style.view')
        ->middlewareFor('store', 'permission:visual.style.create')
        ->middlewareFor('update', 'permission:visual.style.create')
        ->middlewareFor('destroy', 'permission:visual.style.manage');
});
