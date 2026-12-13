<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `is_training` (có index) vào bảng
 * `inbox_conversations` để cô lập Phòng Train AI qua Group Zalo.
 * =====================================================================
 *
 * Khi `is_training = true`:
 * - Hội thoại được loại khỏi bộ đếm `unread_total`, `attention_total`.
 * - Chủ shop nhắn không đặt `ai_paused_until`, không chạy học thụ động.
 * - Chat bình thường (không `/` và không `@tag` Bot) giữ Bot im lặng.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `is_training` mặc định false kèm index.
     */
    public function up(): void
    {
        if (! Schema::hasTable('inbox_conversations') || Schema::hasColumn('inbox_conversations', 'is_training')) {
            return;
        }

        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $column = $table->boolean('is_training')->default(false)->index();
            if (Schema::hasColumn('inbox_conversations', 'thread_type')) {
                $column->after('thread_type');
            }
        });
    }

    /**
     * CHỨC NĂNG: Gỡ cột `is_training` khi rollback migration.
     */
    public function down(): void
    {
        if (! Schema::hasTable('inbox_conversations') || ! Schema::hasColumn('inbox_conversations', 'is_training')) {
            return;
        }

        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $table->dropIndex(['is_training']);
            $table->dropColumn('is_training');
        });
    }
};
