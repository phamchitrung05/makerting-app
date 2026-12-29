<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Migrations\AiMigration;

return new class extends AiMigration
{
    /**
     * CHỨC NĂNG: Mở rộng cột `attachments` và `content` của bảng `agent_conversation_messages`
     * sang `LONGTEXT` để hỗ trợ các tác vụ Vision AI có đính kèm ảnh base64 lớn mà không bị
     * lỗi `SQLSTATE[22001] Data too long for column 'attachments'` trên MySQL.
     */
    public function up(): void
    {
        $messagesTable = config('ai.conversations.tables.messages', 'agent_conversation_messages');

        if (! Schema::hasTable($messagesTable)) {
            return;
        }

        Schema::table($messagesTable, function (Blueprint $table): void {
            $table->longText('content')->change();
            $table->longText('attachments')->change();
        });
    }

    public function down(): void
    {
        $messagesTable = config('ai.conversations.tables.messages', 'agent_conversation_messages');

        if (! Schema::hasTable($messagesTable)) {
            return;
        }

        Schema::table($messagesTable, function (Blueprint $table): void {
            $table->text('content')->change();
            $table->text('attachments')->change();
        });
    }
};
