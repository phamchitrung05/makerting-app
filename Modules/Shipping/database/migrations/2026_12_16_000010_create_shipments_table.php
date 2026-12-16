<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `shipments` lưu thông tin từng đợt xuất/giao hàng.
 * =====================================================================
 *
 * Lưu phiếu giao từ kho ký gửi (`consignment_dispatch`) hoặc giao thẳng đơn
 * lấy 1 lần (`direct_order`), thông tin người nhận riêng từng chuyến, cước
 * phí tách biệt không ghi đè `orders.shipping_fee` và cờ `is_stock_deducted`
 * bảo vệ chống trừ/hoàn kho trùng lặp.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Lệnh migrate của Laravel.
 * - OUTPUT: Tạo/xóa bảng `shipments`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `shipments` kèm các index tra cứu nhanh.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo bảng `shipments` trong database.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->string('shipment_code', 50)->unique();
            $table->string('shipment_type', 30)->default('consignment_dispatch')->index();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->string('shipping_method', 40)->default('local_courier')->index();
            $table->string('carrier_name', 120)->nullable();
            $table->string('tracking_code', 120)->nullable()->index();
            $table->string('recipient_name', 150)->nullable();
            $table->string('recipient_phone', 50)->nullable();
            $table->text('shipping_address')->nullable();
            $table->decimal('shipping_fee', 15, 2)->default(0);
            $table->string('status', 30)->default('pending')->index();
            $table->boolean('is_stock_deducted')->default(false)->index();
            $table->timestamp('expected_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `shipments` khi rollback migration.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Drop bảng `shipments`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('shipments');
    }
};
