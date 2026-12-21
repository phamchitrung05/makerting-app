<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thêm cột `brand_name` (thương hiệu / tên quán) vào bảng `customers`.
 * =====================================================================
 *
 * Phân tách rõ `name` (tên người liên hệ, VD: "Thùy") và `brand_name`
 * (thương hiệu / tên quán, VD: "Ship Coffee") để tìm kiếm & AI nhận diện chính xác.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'brand_name')) {
                $table->string('brand_name', 191)
                    ->nullable()
                    ->after('name')
                    ->index('customers_brand_name_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'brand_name')) {
                $table->dropIndex('customers_brand_name_index');
                $table->dropColumn('brand_name');
            }
        });
    }
};
