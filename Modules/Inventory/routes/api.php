<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\InventoryController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API Admin cho module Tồn kho (`Inventory`).
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/inventory`.
 * Phân quyền Spatie:
 * - `inventory.view`   : xem tùy chọn, bảng tồn kho và sổ cái biến động.
 * - `inventory.manage` : nhập kho, xuất nội bộ, kiểm kê điều chỉnh và đặt ngưỡng cảnh báo.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/inventory')->name('inventory.')->group(function () {
    Route::get('products', [InventoryController::class, 'productsIndex'])
        ->middleware('permission:inventory.view')
        ->name('products.index');

    Route::get('products/{product}', [InventoryController::class, 'productShow'])
        ->middleware('permission:inventory.view')
        ->name('products.show');

    Route::get('items/options', [InventoryController::class, 'options'])
        ->middleware('permission:inventory.view')
        ->name('items.options');

    Route::get('items', [InventoryController::class, 'index'])
        ->middleware('permission:inventory.view')
        ->name('items.index');

    Route::post('items/bulk-import', [InventoryController::class, 'bulkImportStock'])
        ->middleware('permission:inventory.manage')
        ->name('items.bulk-import');

    Route::get('items/{item}/movements', [InventoryController::class, 'movements'])
        ->middleware('permission:inventory.view')
        ->name('items.movements');

    Route::get('items/{item}/reservations', [InventoryController::class, 'reservations'])
        ->middleware('permission:inventory.view')
        ->name('items.reservations');

    Route::post('items/{item}/import', [InventoryController::class, 'importStock'])
        ->middleware('permission:inventory.manage')
        ->name('items.import');

    Route::post('items/{item}/export', [InventoryController::class, 'exportStock'])
        ->middleware('permission:inventory.manage')
        ->name('items.export');

    Route::post('items/{item}/adjust', [InventoryController::class, 'adjustStock'])
        ->middleware('permission:inventory.manage')
        ->name('items.adjust');

    Route::patch('items/{item}/threshold', [InventoryController::class, 'updateThreshold'])
        ->middleware('permission:inventory.manage')
        ->name('items.threshold');
});
