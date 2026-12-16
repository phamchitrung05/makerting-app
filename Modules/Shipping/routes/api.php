<?php

use Illuminate\Support\Facades\Route;
use Modules\Shipping\Http\Controllers\ShippingController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API Admin cho module Shipping.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/shipping`.
 * Phân quyền Spatie:
 * - `shipping.view`   : xem options, ngữ cảnh tạo phiếu, danh sách và chi tiết phiếu giao.
 * - `shipping.create` : tạo mới phiếu xuất kho ký gửi / giao đơn hàng.
 * - `shipping.update` : cập nhật thông tin và chuyển trạng thái phiếu giao.
 * - `shipping.manage` : xóa mềm phiếu giao kèm hoàn kho nếu có.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/shipping')->name('shipping.')->group(function () {
    Route::get('shipments/options', [ShippingController::class, 'options'])
        ->middleware('permission:shipping.view|shipping.create|shipping.update')
        ->name('shipments.options');

    Route::get('shipments/lookup-customers', [ShippingController::class, 'lookupCustomers'])
        ->middleware('permission:shipping.view|shipping.create|shipping.update')
        ->name('shipments.lookup-customers');

    Route::get('shipments/lookup-orders', [ShippingController::class, 'lookupOrders'])
        ->middleware('permission:shipping.view|shipping.create|shipping.update')
        ->name('shipments.lookup-orders');

    Route::get('shipments/lookup-context', [ShippingController::class, 'lookupContext'])
        ->middleware('permission:shipping.view|shipping.create|shipping.update')
        ->name('shipments.lookup-context');

    Route::get('shipments', [ShippingController::class, 'index'])
        ->middleware('permission:shipping.view')
        ->name('shipments.index');

    Route::get('shipments/{shipment}', [ShippingController::class, 'show'])
        ->middleware('permission:shipping.view')
        ->name('shipments.show');

    Route::post('shipments', [ShippingController::class, 'store'])
        ->middleware('permission:shipping.create')
        ->name('shipments.store');

    Route::match(['put', 'patch'], 'shipments/{shipment}', [ShippingController::class, 'update'])
        ->middleware('permission:shipping.update')
        ->name('shipments.update');

    Route::patch('shipments/{shipment}/status', [ShippingController::class, 'updateStatus'])
        ->middleware('permission:shipping.update')
        ->name('shipments.update-status');

    Route::delete('shipments/{shipment}', [ShippingController::class, 'destroy'])
        ->middleware('permission:shipping.manage')
        ->name('shipments.destroy');
});
