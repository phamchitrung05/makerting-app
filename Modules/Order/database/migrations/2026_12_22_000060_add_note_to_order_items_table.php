<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thêm cột `note` (ghi chú riêng không tính phí dịch vụ)
 * vào bảng `order_items`.
 * =====================================================================
 *
 * Tách biệt rõ với `specifications_note` (trường cũ có tự tính phụ phí
 * in ly 170đ/sp), để nhân viên ghi chú tự do cho từng dòng sản phẩm.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('order_items', 'note')) {
                $table->text('note')
                    ->nullable()
                    ->after('specifications_note')
                    ->comment('Ghi chú riêng cho dòng sản phẩm (không tính phí dịch vụ)');
            }
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            if (Schema::hasColumn('order_items', 'note')) {
                $table->dropColumn('note');
            }
        });
    }
};
