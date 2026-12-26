<?php

use Illuminate\Support\Facades\Route;
use Modules\Imposition\Http\Controllers\ImpositionPresetController;
use Modules\Imposition\Http\Controllers\ImpositionProjectController;
use Modules\Imposition\Http\Controllers\ImpositionQuoteController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API cho module Imposition.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/imposition` (RouteServiceProvider gắn `api`).
 * Middleware: `auth:sanctum` và kiểm soát quyền `imposition.*`.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/imposition')->name('imposition.')->group(function () {
    Route::get('engine-health', [ImpositionPresetController::class, 'engineHealth'])
        ->middleware('permission:imposition.view|imposition.manage_presets')
        ->name('engine_health');

    Route::post('quote', [ImpositionQuoteController::class, 'quote'])
        ->middleware('permission:imposition.view|imposition.create')
        ->name('quote');

    // Quản trị Phôi Khổ Giấy & Bon máy bế (Cài đặt → Bình file & Phôi in)
    Route::get('presets', [ImpositionPresetController::class, 'index'])
        ->middleware('permission:imposition.view|imposition.manage_presets')
        ->name('presets.index');
    Route::get('presets/{preset}', [ImpositionPresetController::class, 'show'])
        ->middleware('permission:imposition.view|imposition.manage_presets')
        ->name('presets.show');
    Route::post('presets', [ImpositionPresetController::class, 'store'])
        ->middleware('permission:imposition.manage_presets')
        ->name('presets.store');
    Route::match(['put', 'patch', 'post'], 'presets/{preset}', [ImpositionPresetController::class, 'update'])
        ->middleware('permission:imposition.manage_presets')
        ->name('presets.update');
    Route::post('presets/{preset}/set-default', [ImpositionPresetController::class, 'setDefault'])
        ->middleware('permission:imposition.manage_presets')
        ->name('presets.set_default');
    Route::delete('presets/{preset}', [ImpositionPresetController::class, 'destroy'])
        ->middleware('permission:imposition.manage_presets')
        ->name('presets.destroy');

    // Phiên bình file (Imposition Studio), mẫu tem, bố cục & xuất file sản xuất
    Route::get('projects', [ImpositionProjectController::class, 'index'])
        ->middleware('permission:imposition.view')
        ->name('projects.index');
    Route::post('projects', [ImpositionProjectController::class, 'store'])
        ->middleware('permission:imposition.create')
        ->name('projects.store');
    Route::get('projects/{project}', [ImpositionProjectController::class, 'show'])
        ->middleware('permission:imposition.view')
        ->name('projects.show');
    Route::match(['put', 'patch'], 'projects/{project}', [ImpositionProjectController::class, 'update'])
        ->middleware('permission:imposition.create')
        ->name('projects.update');
    Route::delete('projects/{project}', [ImpositionProjectController::class, 'destroy'])
        ->middleware('permission:imposition.create')
        ->name('projects.destroy');
    Route::post('projects/{project}/save', [ImpositionProjectController::class, 'save'])
        ->middleware('permission:imposition.create')
        ->name('projects.save');
    Route::post('projects/{project}/link-order', [ImpositionProjectController::class, 'linkOrder'])
        ->middleware('permission:imposition.create')
        ->name('projects.link_order');

    Route::post('projects/{project}/items/analyze', [ImpositionProjectController::class, 'analyzeItem'])
        ->middleware('permission:imposition.create')
        ->name('projects.items.analyze');
    Route::match(['put', 'patch'], 'projects/{project}/items/{item}', [ImpositionProjectController::class, 'updateItem'])
        ->middleware('permission:imposition.create')
        ->name('projects.items.update');
    Route::delete('projects/{project}/items/{item}', [ImpositionProjectController::class, 'deleteItem'])
        ->middleware('permission:imposition.create')
        ->name('projects.items.destroy');
    Route::get('projects/{project}/items/{item}/preview', [ImpositionProjectController::class, 'previewItemImage'])
        ->middleware('permission:imposition.view')
        ->name('projects.items.preview');

    Route::post('projects/{project}/preview-layout', [ImpositionProjectController::class, 'previewLayout'])
        ->middleware('permission:imposition.view|imposition.create')
        ->name('projects.preview_layout');
    Route::post('projects/{project}/export', [ImpositionProjectController::class, 'export'])
        ->middleware('permission:imposition.export')
        ->name('projects.export');
    Route::post('projects/{project}/download-link/{format}', [ImpositionProjectController::class, 'issueDownloadLink'])
        ->whereIn('format', ['pdf', 'plt', 'svg'])
        ->middleware('permission:imposition.export')
        ->name('projects.download_link');
    Route::get('projects/{project}/download/{format}', [ImpositionProjectController::class, 'download'])
        ->whereIn('format', ['pdf', 'plt', 'svg'])
        ->middleware('permission:imposition.export')
        ->name('projects.download');
});

// Tải thẳng qua trình quản lý download native của trình duyệt (URL tương đối ký HMAC 5 phút, an toàn qua mọi proxy HTTPS/Nginx)
Route::middleware(['signed:relative'])->prefix('v1/admin/imposition')->name('imposition.')->group(function () {
    Route::get('signed-download/{project}/{format}', [ImpositionProjectController::class, 'signedDownload'])
        ->whereIn('format', ['pdf', 'plt', 'svg'])
        ->name('projects.signed_download');
});
