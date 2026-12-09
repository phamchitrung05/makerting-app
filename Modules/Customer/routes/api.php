<?php

use Illuminate\Support\Facades\Route;
use Modules\Customer\Http\Controllers\CustomerController;
use Modules\Customer\Http\Controllers\CustomerNoteController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API cho module Customer.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/customer` (RouteServiceProvider gắn `api`).
 * Middleware: `auth:sanctum` và kiểm soát quyền chi tiết theo từng thao tác:
 * - `customer.view`   : xem options, danh sách, chi tiết và nhật ký chăm sóc.
 * - `customer.create` : tạo khách hàng mới và thêm ghi chú chăm sóc.
 * - `customer.update` : cập nhật thông tin khách hàng và ghim ghi chú.
 * - `customer.manage` : xóa mềm, khôi phục khách hàng và xóa ghi chú.
 *
 * Route tĩnh `customers/options` được đặt trước `apiResource('customers')`
 * để tránh bị parameter `{customer}` nuốt mất.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/customer')->name('customer.')->group(function () {
    Route::get('customers/options', [CustomerController::class, 'options'])
        ->middleware('permission:customer.view')
        ->name('customers.options');

    Route::post('customers/{id}/restore', [CustomerController::class, 'restore'])
        ->whereNumber('id')
        ->middleware('permission:customer.manage')
        ->name('customers.restore');

    Route::apiResource('customers', CustomerController::class)
        ->middlewareFor('index', 'permission:customer.view')
        ->middlewareFor('show', 'permission:customer.view')
        ->middlewareFor('store', 'permission:customer.create')
        ->middlewareFor('update', 'permission:customer.update')
        ->middlewareFor('destroy', 'permission:customer.manage');

    Route::get('customers/{customer}/notes', [CustomerNoteController::class, 'index'])
        ->middleware('permission:customer.view')
        ->name('customers.notes.index');
    Route::post('customers/{customer}/notes', [CustomerNoteController::class, 'store'])
        ->middleware('permission:customer.create')
        ->name('customers.notes.store');
    Route::patch('customers/{customer}/notes/{note}/pin', [CustomerNoteController::class, 'togglePin'])
        ->middleware('permission:customer.update')
        ->name('customers.notes.pin');
    Route::delete('customers/{customer}/notes/{note}', [CustomerNoteController::class, 'destroy'])
        ->middleware('permission:customer.manage')
        ->name('customers.notes.destroy');
});
