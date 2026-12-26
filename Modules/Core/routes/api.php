<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\CoreBulkActionController;
use Modules\Core\Http\Controllers\CoreTableController;
use Modules\Core\Http\Controllers\PythonEngineHealthController;
use Modules\Core\Http\Controllers\SlugPreviewController;

/*
 * Route API module Core — prefix /api/v1/admin (do RouteServiceProvider gắn
 * middleware 'api' + prefix 'api' + name 'api.', file này thêm 'v1/admin').
 */
Route::middleware(['auth:sanctum'])->prefix('v1/admin/core')->name('core.')->group(function () {
    Route::get('slug-preview', [SlugPreviewController::class, 'show'])->name('slug-preview');
    Route::post('slug-suggest', [SlugPreviewController::class, 'suggest'])->name('slug-suggest');
    Route::get('tables/{scope}', [CoreTableController::class, 'show'])
        ->where('scope', '[a-z0-9_-]+')
        ->name('tables.show');
    Route::post('tables/{scope}/bulk', [CoreBulkActionController::class, 'execute'])
        ->where('scope', '[a-z0-9_-]+')
        ->name('tables.bulk');
    Route::get('python-engine/health', [PythonEngineHealthController::class, 'show'])
        ->name('python-engine.health');
});
