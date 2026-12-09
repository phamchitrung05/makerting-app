<?php

use Illuminate\Support\Facades\Route;
use Modules\Customer\Http\Controllers\CustomerController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API cho module Customer.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/customer` (RouteServiceProvider gắn `api`).
 * Middleware: `auth:sanctum` và kiểm soát quyền chi tiết theo từng thao tác:
 * - `customer.view`   : xem danh sách và chi tiết khách hàng.
 * - `customer.create` : tạo khách hàng mới.
 * - `customer.update` : cập nhật thông tin khách hàng.
 * - `customer.manage` : xóa khách hàng.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/customer')->name('customer.')->group(function () {
    Route::apiResource('customers', CustomerController::class)
        ->middlewareFor('index', 'permission:customer.view')
        ->middlewareFor('show', 'permission:customer.view')
        ->middlewareFor('store', 'permission:customer.create')
        ->middlewareFor('update', 'permission:customer.update')
        ->middlewareFor('destroy', 'permission:customer.manage');
});
