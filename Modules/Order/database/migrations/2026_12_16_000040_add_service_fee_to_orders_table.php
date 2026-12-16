<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `service_fee` (tiền dịch vụ in ly) vào bảng `orders`.
 * =====================================================================
 *
 * - up(): thêm `service_fee` (`decimal(15,2)`, mặc định `0`) sau `shipping_fee`.
 * - down(): xóa cột `service_fee` nếu tồn tại.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'service_fee')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('service_fee', 15, 2)->default(0)->after('shipping_fee');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'service_fee')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('service_fee');
        });
    }
};
