<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa mặc định `stock_qty = 0` trên `products` và `product_variants`.
 * =====================================================================
 *
 * Backfill toàn bộ bản ghi đang có `stock_qty IS NULL` thành `0` và đặt
 * giá trị mặc định cột DB về `0` để đồng bộ 100% với module `Inventory`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'stock_qty')) {
            DB::table('products')->whereNull('stock_qty')->update(['stock_qty' => 0]);

            Schema::table('products', function (Blueprint $table): void {
                $table->unsignedInteger('stock_qty')->default(0)->change();
            });
        }

        if (Schema::hasTable('product_variants') && Schema::hasColumn('product_variants', 'stock_qty')) {
            DB::table('product_variants')->whereNull('stock_qty')->update(['stock_qty' => 0]);

            Schema::table('product_variants', function (Blueprint $table): void {
                $table->unsignedInteger('stock_qty')->default(0)->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'stock_qty')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->unsignedInteger('stock_qty')->nullable()->default(null)->change();
            });
        }

        if (Schema::hasTable('product_variants') && Schema::hasColumn('product_variants', 'stock_qty')) {
            Schema::table('product_variants', function (Blueprint $table): void {
                $table->unsignedInteger('stock_qty')->nullable()->default(null)->change();
            });
        }
    }
};
