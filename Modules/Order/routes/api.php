<?php

use Illuminate\Support\Facades\Route;
use Modules\Order\Http\Controllers\OrderController;
use Modules\Order\Http\Controllers\OrderCustomerNoticeController;
use Modules\Order\Http\Controllers\OrderDebtAlertController;
use Modules\Order\Http\Controllers\OrderLookupController;
use Modules\Order\Http\Controllers\OrderPrintController;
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
    Route::get('orders/options', [OrderLookupController::class, 'options'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.options');

    Route::get('orders/lookup-shipping', [OrderLookupController::class, 'lookupShipping'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.lookup-shipping');

    Route::get('orders/lookup-customers', [OrderLookupController::class, 'lookupCustomers'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.lookup-customers');

    Route::get('orders/lookup-products', [OrderLookupController::class, 'lookupProducts'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('orders.lookup-products');

    Route::post('orders/print-batch', [OrderPrintController::class, 'printBatch'])
        ->middleware('permission:order.view')
        ->name('orders.print-batch');

    Route::get('orders/{order}/print', [OrderPrintController::class, 'printDocument'])
        ->middleware('permission:order.view')
        ->name('orders.print');

    Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus'])
        ->middleware('permission:order.update')
        ->name('orders.update-status');

    Route::patch('orders/{order}/attachments', [OrderController::class, 'updateAttachments'])
        ->middleware('permission:order.update')
        ->name('orders.update-attachments');

    Route::post('orders/{order}/workflow/collect-payment', [OrderWorkflowController::class, 'collectPayment'])
        ->middleware('permission:order.update')
        ->name('orders.workflow.collect-payment');

    Route::post('orders/{order}/workflow/confirm-delivery', [OrderWorkflowController::class, 'confirmDelivery'])
        ->middleware('permission:order.update')
        ->name('orders.workflow.confirm-delivery');

    Route::get('customer-notices', [OrderCustomerNoticeController::class, 'index'])
        ->middleware('permission:order.view')
        ->name('customer-notices.index');

    Route::post('customer-notices/{notice}/send', [OrderCustomerNoticeController::class, 'send'])
        ->middleware('permission:order.update')
        ->name('customer-notices.send');

    Route::post('customer-notices/{notice}/cancel', [OrderCustomerNoticeController::class, 'cancel'])
        ->middleware('permission:order.update')
        ->name('customer-notices.cancel');

    Route::get('customer-conversations', [OrderCustomerNoticeController::class, 'conversations'])
        ->middleware('permission:order.view|order.create|order.update')
        ->name('customer-conversations.index');

    Route::get('debt-alerts/status', [OrderDebtAlertController::class, 'status'])
        ->middleware('permission:settings.order_notices.view|order.manage')
        ->name('debt-alerts.status');

    Route::apiResource('orders', OrderController::class)
        ->middlewareFor('index', 'permission:order.view')
        ->middlewareFor('show', 'permission:order.view')
        ->middlewareFor('store', 'permission:order.create')
        ->middlewareFor('update', 'permission:order.update')
        ->middlewareFor('destroy', 'permission:order.manage');
});
