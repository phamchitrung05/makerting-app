<?php

use Illuminate\Support\Facades\Route;
use Modules\VisualStyle\Http\Controllers\ImageDnaAnalyzeController;
use Modules\VisualStyle\Http\Controllers\VisualStyleController;
use Modules\VisualStyle\Http\Controllers\VisualStyleDnaLabController;

/*
 * =====================================================================
 * Route API module VisualStyle — prefix /api/v1/admin/visual-style
 * =====================================================================
 * - GET    /styles/options                : cấu hình schema 5 nhóm DNA & shot presets
 * - POST   /styles/analyze                : giải mã DNA từ ảnh tham chiếu (202 + job)
 * - GET    /styles/analyses/{taskRun}     : poll trạng thái giải mã DNA ảnh
 * - POST   /styles/{visual_style}/dna-lab : chạy Phòng thử DNA qua Agent (202 + job)
 * - GET    /styles/dna-lab/{taskRun}      : poll trạng thái & ảnh Phòng thử DNA
 * - GET/POST/PUT/DELETE /styles           : CRUD hồ sơ Visual Style
 *
 * Route tĩnh (options/analyze/analyses/dna-lab/{taskRun}) khai báo TRƯỚC
 * apiResource để tránh bị parameter `{visual_style}` nuốt.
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

    Route::get('styles/dna-lab/{taskRun}', [VisualStyleDnaLabController::class, 'show'])
        ->middleware('permission:visual.style.view')
        ->name('styles.dna-lab.show');

    Route::post('styles/{visual_style}/dna-lab', [VisualStyleDnaLabController::class, 'store'])
        ->middleware('permission:visual.style.create')
        ->name('styles.dna-lab.store');

    Route::apiResource('styles', VisualStyleController::class)
        ->parameters(['styles' => 'visual_style'])
        ->middlewareFor('index', 'permission:visual.style.view')
        ->middlewareFor('show', 'permission:visual.style.view')
        ->middlewareFor('store', 'permission:visual.style.create')
        ->middlewareFor('update', 'permission:visual.style.create')
        ->middlewareFor('destroy', 'permission:visual.style.manage');
});
