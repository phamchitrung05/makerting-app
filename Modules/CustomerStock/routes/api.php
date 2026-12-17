<?php

use Illuminate\Support\Facades\Route;
use Modules\CustomerStock\Http\Controllers\CustomerStockController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API Admin cho module CustomerStock.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/customer-stock`.
 * Phân quyền Spatie:
 * - `customer_stock.view` : xem options, danh sách và ngữ cảnh xuất hàng ký gửi.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/customer-stock')->name('customer-stock.')->group(function () {
    Route::get('stocks/options', [CustomerStockController::class, 'options'])
        ->middleware('permission:customer_stock.view')
        ->name('stocks.options');

    Route::get('stocks', [CustomerStockController::class, 'index'])
        ->middleware('permission:customer_stock.view')
        ->name('stocks.index');

    Route::get('stocks/{stock}/dispatch-context', [CustomerStockController::class, 'dispatchContext'])
        ->middleware('permission:customer_stock.view')
        ->name('stocks.dispatch-context');
});
