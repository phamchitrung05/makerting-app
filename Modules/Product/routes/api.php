<?php

use Illuminate\Support\Facades\Route;
use Modules\Product\Http\Controllers\ProductController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API cho module Product.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/product` (`RouteServiceProvider` gắn `api`).
 * Middleware: `auth:sanctum` và kiểm soát quyền chi tiết theo từng thao tác:
 * - `product.view`   : xem options, danh sách và chi tiết sản phẩm.
 * - `product.create` : tạo sản phẩm mới.
 * - `product.update` : cập nhật sản phẩm.
 * - `product.manage` : xóa sản phẩm.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/product')->name('product.')->group(function () {
    Route::get('products/options', [ProductController::class, 'options'])
        ->middleware('permission:product.view')
        ->name('products.options');

    Route::apiResource('products', ProductController::class)
        ->middlewareFor('index', 'permission:product.view')
        ->middlewareFor('show', 'permission:product.view')
        ->middlewareFor('store', 'permission:product.create')
        ->middlewareFor('update', 'permission:product.update')
        ->middlewareFor('destroy', 'permission:product.manage');
});
