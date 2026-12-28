<?php

use Illuminate\Support\Facades\Route;
use Modules\VisualStyle\Http\Controllers\ImageDnaAnalyzeController;
use Modules\VisualStyle\Http\Controllers\VisualReferenceController;
use Modules\VisualStyle\Http\Controllers\VisualStyleController;
use Modules\VisualStyle\Http\Controllers\VisualStyleDnaLabController;
use Modules\VisualStyle\Http\Controllers\VisualStyleV2Controller;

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

    // Visual Style V2 — Quản lý Ảnh tham chiếu độc lập (multi-reference, crop, duplicates, analyze V2).
    Route::get('visual-references', [VisualReferenceController::class, 'index'])
        ->middleware('permission:visual.style.view')
        ->name('visual-references.index');
    Route::post('visual-references', [VisualReferenceController::class, 'store'])
        ->middleware('permission:visual.style.create')
        ->name('visual-references.store');
    Route::patch('visual-references/{reference}/crop', [VisualReferenceController::class, 'updateCrop'])
        ->middleware('permission:visual.style.create')
        ->name('visual-references.crop');
    Route::get('visual-references/{reference}/duplicates', [VisualReferenceController::class, 'duplicates'])
        ->middleware('permission:visual.style.view')
        ->name('visual-references.duplicates');
    Route::post('visual-references/{reference}/analyze', [VisualReferenceController::class, 'analyze'])
        ->middleware('permission:visual.style.create')
        ->name('visual-references.analyze');

    // Visual Style V2 — Liên kết ảnh, khóa trường/preset, tổng hợp DNA nháp, phát hành & rollback.
    Route::get('styles/{visual_style}/references', [VisualStyleV2Controller::class, 'listReferences'])
        ->middleware('permission:visual.style.view')
        ->name('styles.references.index');
    Route::post('styles/{visual_style}/references', [VisualStyleV2Controller::class, 'attachReference'])
        ->middleware('permission:visual.style.create')
        ->name('styles.references.attach');
    Route::delete('styles/{visual_style}/references/{reference}', [VisualStyleV2Controller::class, 'detachReference'])
        ->middleware('permission:visual.style.create')
        ->name('styles.references.detach');
    Route::patch('styles/{visual_style}/locks', [VisualStyleV2Controller::class, 'updateLocksAndPreset'])
        ->middleware('permission:visual.style.create')
        ->name('styles.locks.update');
    Route::post('styles/{visual_style}/aggregate', [VisualStyleV2Controller::class, 'aggregate'])
        ->middleware('permission:visual.style.create')
        ->name('styles.aggregate');
    Route::post('styles/{visual_style}/publish', [VisualStyleV2Controller::class, 'publish'])
        ->middleware('permission:visual.style.manage')
        ->name('styles.publish');
    Route::get('styles/{visual_style}/versions', [VisualStyleV2Controller::class, 'listVersions'])
        ->middleware('permission:visual.style.view')
        ->name('styles.versions.index');
    Route::post('styles/{visual_style}/rollback/{version}', [VisualStyleV2Controller::class, 'rollback'])
        ->whereNumber('version')
        ->middleware('permission:visual.style.manage')
        ->name('styles.rollback');

    Route::apiResource('styles', VisualStyleController::class)
        ->parameters(['styles' => 'visual_style'])
        ->middlewareFor('index', 'permission:visual.style.view')
        ->middlewareFor('show', 'permission:visual.style.view')
        ->middlewareFor('store', 'permission:visual.style.create')
        ->middlewareFor('update', 'permission:visual.style.create')
        ->middlewareFor('destroy', 'permission:visual.style.manage');
});
