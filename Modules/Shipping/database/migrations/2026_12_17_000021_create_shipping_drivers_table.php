<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `shipping_drivers` lưu danh mục tài xế / nhà xe.
 * =====================================================================
 *
 * Quản lý thông tin tài xế, chành xe hoặc shipper thường xuyên giao hàng cho
 * xưởng, hỗ trợ gắn tùy chọn với `shipping_method_id` để lọc nhanh trên Order.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Lệnh migrate của Laravel.
 * - OUTPUT: Tạo/xóa bảng `shipping_drivers`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `shipping_drivers` kèm các index tra cứu.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo bảng `shipping_drivers` trong database.
     * =====================================================================
     */
    public function up(): void
    {
        if (Schema::hasTable('shipping_drivers')) {
            return;
        }

        Schema::create('shipping_drivers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shipping_method_id')->nullable()->index();
            $table->string('name', 150);
            $table->string('phone', 50)->index();
            $table->string('vehicle_plate', 40)->nullable();
            $table->string('vehicle_type', 80)->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `shipping_drivers` khi rollback migration.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Drop bảng `shipping_drivers`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('shipping_drivers');
    }
};
