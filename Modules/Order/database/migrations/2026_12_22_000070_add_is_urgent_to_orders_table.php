<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thêm cột cờ ưu tiên đơn gấp (`is_urgent`) vào bảng `orders`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'is_urgent')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('is_urgent')
                ->default(false)
                ->after('order_type')
                ->comment('Đánh dấu đơn gấp để ưu tiên đưa lên đầu danh sách xử lý');

            $table->index(['is_urgent', 'status', 'expected_delivery_at'], 'orders_urgent_active_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'is_urgent')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_urgent_active_idx');
            $table->dropColumn('is_urgent');
        });
    }
};
