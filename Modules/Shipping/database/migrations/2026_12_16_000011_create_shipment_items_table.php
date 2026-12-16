<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `shipment_items` lưu chi tiết sản phẩm mỗi đợt giao.
 * =====================================================================
 *
 * Gắn từng dòng hàng với `customer_stock_id` (khi xuất từ kho ký gửi) hoặc
 * `order_item_id` (khi giao thẳng đơn lấy 1 lần) kèm snapshot tên/SKU/đơn vị.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Lệnh migrate của Laravel.
 * - OUTPUT: Tạo/xóa bảng `shipment_items`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `shipment_items` với FK cascade từ `shipments`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo bảng `shipment_items` trong database.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('shipment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->unsignedBigInteger('customer_stock_id')->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('order_item_id')->nullable()->index();
            $table->string('product_name', 255);
            $table->string('variant_name', 255)->nullable();
            $table->string('sku', 120)->nullable();
            $table->string('unit', 50)->default('cái');
            $table->unsignedInteger('quantity');
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `shipment_items` khi rollback migration.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Drop bảng `shipment_items`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('shipment_items');
    }
};
