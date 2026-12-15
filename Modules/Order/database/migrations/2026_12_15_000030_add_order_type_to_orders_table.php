<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột phân loại `order_type` vào bảng `orders`.
 * =====================================================================
 *
 * Phân biệt đơn hàng lấy 1 lần (`one_time`) và đơn hàng in sẵn gửi kho
 * ký gửi lấy dần (`consignment`). Mọi đơn hàng cũ mặc định nhận `'one_time'`
 * để đảm bảo tương thích ngược không tự đổ nhầm vào kho ký gửi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm cột `order_type` và chỉ mục `orders_order_type_index`.
 * - down(): gỡ bỏ chỉ mục và cột `order_type` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Schema bảng `orders` hiện tại.
 * - OUTPUT: Cột `order_type` kiểu `string(30)` mặc định `'one_time'` được đánh index.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Thêm cột `order_type` vào bảng `orders`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Thay đổi schema bảng `orders` và tạo index `orders_order_type_index`.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'order_type')) {
                $table->string('order_type', 30)
                    ->default('one_time')
                    ->after('source')
                    ->index('orders_order_type_index');
            }
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gỡ bỏ cột `order_type` khỏi bảng `orders` khi rollback.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Xóa index `orders_order_type_index` và cột `order_type`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (Schema::hasColumn('orders', 'order_type')) {
                $table->dropIndex('orders_order_type_index');
                $table->dropColumn('order_type');
            }
        });
    }
};
