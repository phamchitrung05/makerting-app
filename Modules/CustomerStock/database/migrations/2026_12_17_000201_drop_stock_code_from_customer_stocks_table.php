<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xóa bỏ hoàn toàn cột `stock_code` khỏi bảng `customer_stocks`.
 * =====================================================================
 *
 * Hệ thống quản lý hàng ký gửi theo Đơn hàng (`order_id`) và từng mặt hàng
 * (`order_item_id`), không sử dụng mã số lô riêng `stock_code`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): gỡ unique index `customer_stocks_stock_code_unique` rồi xóa cột `stock_code`.
 * - down(): khôi phục lại cột `stock_code` (nullable) nếu rollback.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer_stocks') || ! Schema::hasColumn('customer_stocks', 'stock_code')) {
            return;
        }

        Schema::table('customer_stocks', function (Blueprint $table): void {
            $table->dropUnique('customer_stocks_stock_code_unique');
            $table->dropColumn('stock_code');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('customer_stocks') || Schema::hasColumn('customer_stocks', 'stock_code')) {
            return;
        }

        Schema::table('customer_stocks', function (Blueprint $table): void {
            $table->string('stock_code', 40)->nullable()->after('id');
        });
    }
};
