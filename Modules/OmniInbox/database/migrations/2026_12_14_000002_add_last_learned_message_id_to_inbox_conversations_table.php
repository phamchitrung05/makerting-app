<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung mốc `last_learned_message_id` trên bảng
 * `inbox_conversations` để chống học lặp cùng một đoạn hội thoại.
 * =====================================================================
 *
 * Khi `ConversationLearningService` chắt lọc Q&A thành công tới tin nhắn ID `X`,
 * cột `last_learned_message_id` tiến đơn điệu lên `X` để các lần học sau
 * (hoặc khi bấm Retry) chỉ xử lý đúng phần tin nhắn mới phát sinh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm cột `last_learned_message_id` kèm index.
 * - down(): xóa index và cột khi rollback.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('inbox_conversations', 'last_learned_message_id')) {
                $table->unsignedBigInteger('last_learned_message_id')
                    ->nullable()
                    ->after('staff_last_seen_message_id');
                $table->index('last_learned_message_id', 'inbox_conv_last_learned_msg_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('inbox_conversations', function (Blueprint $table) {
            if (Schema::hasColumn('inbox_conversations', 'last_learned_message_id')) {
                $table->dropIndex('inbox_conv_last_learned_msg_index');
                $table->dropColumn('last_learned_message_id');
            }
        });
    }
};
