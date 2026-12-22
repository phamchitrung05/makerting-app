<?php

use Illuminate\Support\Facades\Route;
use Modules\Order\Http\Controllers\OrderPrintController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Web Route cho trang in đơn hàng của module Order.
 * =====================================================================
 * Giao diện quản trị chính thuộc Admin SPA (`/admin/order/*`); riêng trang in A4
 * dùng route Blade độc lập `/orders/{order}/print` bảo vệ bằng Signed URL
 * tạm thời để người dùng có thể F5 tải lại tab in trực tiếp mà không lộ dữ liệu.
 * =====================================================================
 */

Route::get('orders/print-batch', [OrderPrintController::class, 'showBatchPrintPage'])
    ->middleware('signed:relative')
    ->name('order.orders.print.batch.page');

Route::get('orders/{order}/print', [OrderPrintController::class, 'showPrintPage'])
    ->middleware('signed:relative')
    ->name('order.orders.print.page');
