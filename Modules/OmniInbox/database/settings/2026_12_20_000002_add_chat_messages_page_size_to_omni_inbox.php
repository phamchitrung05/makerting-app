<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung tham số `chat_messages_page_size`
 * (số tin nhắn hiển thị ban đầu & mỗi đợt tự động tải thêm khi cuộn lên
 * trên ô chat OmniInbox: 100 / 150 / 200, mặc định 100).
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $fullKey = 'omni_inbox.chat_messages_page_size';
        if (! $this->migrator->exists($fullKey)) {
            $this->migrator->add($fullKey, 100);
        }
    }

    public function down(): void
    {
        $fullKey = 'omni_inbox.chat_messages_page_size';
        if ($this->migrator->exists($fullKey)) {
            $this->migrator->delete($fullKey);
        }
    }
};
