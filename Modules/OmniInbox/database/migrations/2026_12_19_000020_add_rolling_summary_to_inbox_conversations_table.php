<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `rolling_summary_json` vào bảng `inbox_conversations`.
 * =====================================================================
 *
 * Lưu trữ bản Tóm tắt cuốn chiếu dài hạn (Rolling Summary) theo cấu trúc
 * `summary_text`, `facts`, `summarized_until_message_id`, `summarized_messages_count`
 * để AI giữ ngữ cảnh xuyên suốt hội thoại dài mà không cần nạp hàng trăm tin gốc.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up()  : thêm cột `rolling_summary_json` (JSON nullable) sau `ai_insights_json`.
 * - down(): gỡ bỏ cột `rolling_summary_json` an toàn khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Schema bảng `inbox_conversations`.
 * - OUTPUT: Cột `rolling_summary_json` sẵn sàng lưu trạng thái cuốn chiếu.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `rolling_summary_json` vào bảng `inbox_conversations`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: ALTER TABLE `inbox_conversations`.
     */
    public function up(): void
    {
        if (! Schema::hasTable('inbox_conversations') || Schema::hasColumn('inbox_conversations', 'rolling_summary_json')) {
            return;
        }

        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $table->json('rolling_summary_json')
                ->nullable()
                ->after('ai_insights_json');
        });
    }

    /**
     * CHỨC NĂNG: Xóa cột `rolling_summary_json` khỏi bảng `inbox_conversations`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: ALTER TABLE `inbox_conversations`.
     */
    public function down(): void
    {
        if (! Schema::hasTable('inbox_conversations') || ! Schema::hasColumn('inbox_conversations', 'rolling_summary_json')) {
            return;
        }

        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $table->dropColumn('rolling_summary_json');
        });
    }
};
