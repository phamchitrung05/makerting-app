<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `max_qty` (nullable) vào bảng
 * `product_price_tiers` để hỗ trợ khai báo khoảng số lượng (`min_qty` - `max_qty`).
 * =====================================================================
 *
 * `max_qty = NULL` được hiểu là không giới hạn trên (áp dụng từ `min_qty` trở lên).
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_price_tiers', function (Blueprint $table): void {
            $table->unsignedInteger('max_qty')
                ->nullable()
                ->after('min_qty')
                ->comment('Mốc số lượng tối đa của khoảng giá (null = không giới hạn trên)');
        });
    }

    public function down(): void
    {
        Schema::table('product_price_tiers', function (Blueprint $table): void {
            $table->dropColumn('max_qty');
        });
    }
};
