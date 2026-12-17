<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung liên kết danh mục phương thức & snapshot tài xế vào `shipments`.
 * =====================================================================
 *
 * Giúp phiếu giao kế thừa trọn vẹn `shipping_method_id`, `shipping_driver_id`
 * cùng snapshot `driver_name`, `driver_phone`, `driver_vehicle_plate` từ `Order`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Lệnh migrate của Laravel.
 * - OUTPUT: Thêm hoặc gỡ 5 cột liên quan danh mục vận chuyển trên `shipments`.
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
     * SIDE EFFECT: Cập nhật cấu trúc bảng `shipments`.
     * =====================================================================
     */
    public function up(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            if (! Schema::hasColumn('shipments', 'shipping_method_id')) {
                $table->unsignedBigInteger('shipping_method_id')->nullable()->index()->after('shipping_method');
            }
            if (! Schema::hasColumn('shipments', 'shipping_driver_id')) {
                $table->unsignedBigInteger('shipping_driver_id')->nullable()->index()->after('shipping_method_id');
            }
            if (! Schema::hasColumn('shipments', 'driver_name')) {
                $table->string('driver_name', 150)->nullable()->after('shipping_driver_id');
            }
            if (! Schema::hasColumn('shipments', 'driver_phone')) {
                $table->string('driver_phone', 50)->nullable()->after('driver_name');
            }
            if (! Schema::hasColumn('shipments', 'driver_vehicle_plate')) {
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
     * SIDE EFFECT: Gỡ cột khỏi bảng `shipments`.
     * =====================================================================
     */
    public function down(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            $drop = array_values(array_filter(
                ['driver_vehicle_plate', 'driver_phone', 'driver_name', 'shipping_driver_id', 'shipping_method_id'],
                static fn (string $col): bool => Schema::hasColumn('shipments', $col),
            ));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
