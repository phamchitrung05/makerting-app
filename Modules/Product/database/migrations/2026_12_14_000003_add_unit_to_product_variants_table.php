<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `unit` (đơn vị tính) vào bảng `product_variants`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm cột `unit` sau `compare_at_price`.
 * - down(): xóa cột `unit` khi rollback.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->string('unit', 50)->nullable()->after('compare_at_price');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropColumn('unit');
        });
    }
};
