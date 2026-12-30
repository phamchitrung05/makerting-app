<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột mô tả tìm kiếm (`search_description`) và
 * dấu thời gian đồng bộ vector (`indexed_at`) cho bảng `visual_references`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up()  : thêm cột `search_description`, `indexed_at` và chỉ mục ngắn
 *           `vr_indexed_at_idx` (kiểm tra tồn tại cột trước khi thêm).
 * - down(): xóa chỉ mục `vr_indexed_at_idx` trước rồi mới xóa cột để
 *           tương thích cả SQLite và MySQL.
 * =====================================================================
 */
return new class extends Migration
{
    private const INDEX_NAME = 'vr_indexed_at_idx';

    /**
     * =====================================================================
     * CHỨC NĂNG: Thêm cột `search_description`, `indexed_at` và index trên `indexed_at`.
     * =====================================================================
     * INPUT : không.
     * OUTPUT: void.
     * SIDE EFFECT: thay đổi cấu trúc bảng `visual_references`.
     * =====================================================================
     */
    public function up(): void
    {
        if (! Schema::hasTable('visual_references')) {
            return;
        }

        $hasSearchDescription = Schema::hasColumn('visual_references', 'search_description');
        $hasIndexedAt = Schema::hasColumn('visual_references', 'indexed_at');
        $indexName = self::INDEX_NAME;

        if (! $hasSearchDescription || ! $hasIndexedAt) {
            Schema::table('visual_references', static function (Blueprint $table) use ($hasSearchDescription, $hasIndexedAt, $indexName): void {
                if (! $hasSearchDescription) {
                    $table->text('search_description')->nullable()->after('source_note');
                }
                if (! $hasIndexedAt) {
                    $table->timestamp('indexed_at')->nullable()->after('status');
                    $table->index('indexed_at', $indexName);
                }
            });
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa chỉ mục `vr_indexed_at_idx` trước rồi xóa 2 cột vừa thêm.
     * =====================================================================
     * INPUT : không.
     * OUTPUT: void.
     * SIDE EFFECT: thay đổi cấu trúc bảng `visual_references`.
     * =====================================================================
     */
    public function down(): void
    {
        if (! Schema::hasTable('visual_references')) {
            return;
        }

        $hasIndexedAt = Schema::hasColumn('visual_references', 'indexed_at');
        $hasSearchDescription = Schema::hasColumn('visual_references', 'search_description');
        $indexName = self::INDEX_NAME;

        if ($hasIndexedAt) {
            Schema::table('visual_references', static function (Blueprint $table) use ($indexName): void {
                $table->dropIndex($indexName);
            });
        }

        if ($hasSearchDescription || $hasIndexedAt) {
            Schema::table('visual_references', static function (Blueprint $table) use ($hasSearchDescription, $hasIndexedAt): void {
                $columns = [];
                if ($hasSearchDescription) {
                    $columns[] = 'search_description';
                }
                if ($hasIndexedAt) {
                    $columns[] = 'indexed_at';
                }
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
