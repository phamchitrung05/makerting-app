<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * MIGRATION: Bổ sung cột `reply_to_message_id` cho bảng `inbox_messages`
 * để lưu liên kết tin nhắn gốc khi AI / Nhân viên / Khách hàng Reply Quote.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inbox_messages', 'reply_to_message_id')) {
            Schema::table('inbox_messages', function (Blueprint $table): void {
                $table->unsignedBigInteger('reply_to_message_id')
                    ->nullable()
                    ->after('external_message_id')
                    ->index();

                $table->foreign('reply_to_message_id')
                    ->references('id')
                    ->on('inbox_messages')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inbox_messages', 'reply_to_message_id')) {
            Schema::table('inbox_messages', function (Blueprint $table): void {
                $table->dropForeign(['reply_to_message_id']);
                $table->dropColumn('reply_to_message_id');
            });
        }
    }
};
