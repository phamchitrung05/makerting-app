<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung liên kết phương thức & snapshot tài xế vào `orders`.
 * =====================================================================
 *
 * Cho phép nhân viên chọn trực tiếp Phương thức vận chuyển và Tài xế / Nhà xe
 * ngay trên Đơn hàng đồng thời giữ snapshot lịch sử chứng từ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Lệnh migrate của Laravel.
 * - OUTPUT: Thêm hoặc gỡ 5 cột liên kết vận chuyển trên bảng `orders`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Thêm cột `shipping_method_id`, `shipping_driver_id` và snapshot tài xế.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Cập nhật cấu trúc bảng `orders`.
     * =====================================================================
     */
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'shipping_method_id')) {
                $table->unsignedBigInteger('shipping_method_id')->nullable()->index()->after('shipping_method');
            }
            if (! Schema::hasColumn('orders', 'shipping_driver_id')) {
                $table->unsignedBigInteger('shipping_driver_id')->nullable()->index()->after('shipping_method_id');
            }
            if (! Schema::hasColumn('orders', 'driver_name')) {
                $table->string('driver_name', 150)->nullable()->after('shipping_driver_id');
            }
            if (! Schema::hasColumn('orders', 'driver_phone')) {
                $table->string('driver_phone', 50)->nullable()->after('driver_name');
            }
            if (! Schema::hasColumn('orders', 'driver_vehicle_plate')) {
                $table->string('driver_vehicle_plate', 40)->nullable()->after('driver_phone');
            }
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gỡ các cột liên kết phương thức & tài xế khi rollback.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Gỡ cột khỏi bảng `orders`.
     * =====================================================================
     */
    public function down(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $drop = array_values(array_filter(
                ['driver_vehicle_plate', 'driver_phone', 'driver_name', 'shipping_driver_id', 'shipping_method_id'],
                static fn (string $col): bool => Schema::hasColumn('orders', $col),
            ));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
