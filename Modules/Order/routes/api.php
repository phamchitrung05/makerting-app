<?php

use Illuminate\Support\Facades\Route;
use Modules\Order\Http\Controllers\OrderController;
use Modules\Order\Http\Controllers\OrderWorkflowController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API cho module Order.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/order` (`RouteServiceProvider` gắn `api`).
 * Middleware: `auth:sanctum` và kiểm soát quyền chi tiết:
 * - `order.view`   : xem options, danh sách và chi tiết đơn hàng.
 * - `order.create` : tạo đơn hàng mới (kèm lookup khách & sản phẩm).
 * - `order.update` : cập nhật thông tin & chuyển trạng thái đơn hàng.
 * - `order.manage` : xóa đơn hàng.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/order')->name('order.')->group(function () {
    Route::get('orders/options', [OrderController::class, 'options'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.options');

    Route::get('orders/lookup-shipping', [OrderController::class, 'lookupShipping'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.lookup-shipping');

    Route::get('orders/lookup-customers', [OrderController::class, 'lookupCustomers'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.lookup-customers');

    Route::get('orders/lookup-products', [OrderController::class, 'lookupProducts'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.lookup-products');

    Route::get('orders/{order}/print', [OrderController::class, 'printDocument'])
        ->middleware('permission:order.view')
        ->name('orders.print');

    Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus'])
        ->middleware('permission:order.update')
        ->name('orders.update-status');

    Route::post('orders/{order}/workflow/collect-payment', [OrderWorkflowController::class, 'collectPayment'])
        ->middleware('permission:order.update')
        ->name('orders.workflow.collect-payment');

    Route::post('orders/{order}/workflow/confirm-delivery', [OrderWorkflowController::class, 'confirmDelivery'])
        ->middleware('permission:order.update')
        ->name('orders.workflow.confirm-delivery');

    Route::apiResource('orders', OrderController::class)
        ->middlewareFor('index', 'permission:order.view')
        ->middlewareFor('show', 'permission:order.view')
        ->middlewareFor('store', 'permission:order.create')
        ->middlewareFor('update', 'permission:order.update')
        ->middlewareFor('destroy', 'permission:order.manage');
});
