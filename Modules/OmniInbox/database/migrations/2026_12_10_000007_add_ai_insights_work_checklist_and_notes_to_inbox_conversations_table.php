<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung các ngăn lưu JSON riêng trên `inbox_conversations`
 * cho AI Assistant (`ai_insights_json`), Bộ sườn Công việc 3 chặng
 * (`work_checklist_json`) và Ghi chú nội bộ (`internal_notes_json`).
 * =====================================================================
 *
 * Tách hoàn toàn dữ liệu phân tích AI, tiến độ công việc và ghi chú nội bộ
 * khỏi `pending_ai_draft_*` để không bị mất khi duyệt/hủy nháp hoặc AI Auto gửi tin.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm 3 cột JSON nullable lên bảng `inbox_conversations`.
 * - down(): xóa 3 cột JSON khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema mở rộng bảng `inbox_conversations`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm `ai_insights_json`, `work_checklist_json` và `internal_notes_json`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL ALTER TABLE `inbox_conversations`.
     */
    public function up(): void
    {
        Schema::table('inbox_conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('inbox_conversations', 'ai_insights_json')) {
                $table->json('ai_insights_json')
                    ->nullable()
                    ->after('staff_last_seen_at');
            }

            if (! Schema::hasColumn('inbox_conversations', 'work_checklist_json')) {
                $table->json('work_checklist_json')
                    ->nullable()
                    ->after('ai_insights_json');
            }

            if (! Schema::hasColumn('inbox_conversations', 'internal_notes_json')) {
                $table->json('internal_notes_json')
                    ->nullable()
                    ->after('work_checklist_json');
            }
        });
    }

    /**
     * CHỨC NĂNG: Xóa 3 cột JSON khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL ALTER TABLE `inbox_conversations`.
     */
    public function down(): void
    {
        Schema::table('inbox_conversations', function (Blueprint $table) {
            foreach (['internal_notes_json', 'work_checklist_json', 'ai_insights_json'] as $column) {
                if (Schema::hasColumn('inbox_conversations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
