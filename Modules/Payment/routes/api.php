<?php

use Illuminate\Support\Facades\Route;
use Modules\Payment\Http\Controllers\PaymentController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Route API Admin cho module Payment.
 * =====================================================================
 *
 * Prefix đầy đủ: `/api/v1/admin/payment`.
 * Phân quyền Spatie:
 * - `payment.view`   : xem options, tra cứu đơn/đợt giao, danh sách & chi tiết giao dịch.
 * - `payment.create` : tạo mới giao dịch thu tiền / đặt cọc / hoàn tiền.
 * - `payment.update` : cập nhật & xác nhận/hủy đối soát giao dịch.
 * - `payment.manage` : xóa mềm giao dịch và đồng bộ lại công nợ.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payment')->name('payment.')->group(function () {
    Route::get('payments/options', [PaymentController::class, 'options'])
        ->middleware('permission:payment.view|payment.create|payment.update')
        ->name('payments.options');

    Route::get('payments/lookup-orders', [PaymentController::class, 'lookupOrders'])
        ->middleware('permission:payment.view|payment.create|payment.update')
        ->name('payments.lookup-orders');

    Route::get('payments/lookup-shipments', [PaymentController::class, 'lookupShipments'])
        ->middleware('permission:payment.view|payment.create|payment.update')
        ->name('payments.lookup-shipments');

    Route::get('payments', [PaymentController::class, 'index'])
        ->middleware('permission:payment.view')
        ->name('payments.index');

    Route::get('payments/{payment}', [PaymentController::class, 'show'])
        ->middleware('permission:payment.view')
        ->name('payments.show');

    Route::post('payments', [PaymentController::class, 'store'])
        ->middleware('permission:payment.create')
        ->name('payments.store');

    Route::match(['put', 'patch'], 'payments/{payment}', [PaymentController::class, 'update'])
        ->middleware('permission:payment.update')
        ->name('payments.update');

    Route::patch('payments/{payment}/status', [PaymentController::class, 'updateStatus'])
        ->middleware('permission:payment.update')
        ->name('payments.update-status');

    Route::delete('payments/{payment}', [PaymentController::class, 'destroy'])
        ->middleware('permission:payment.manage')
        ->name('payments.destroy');
});
