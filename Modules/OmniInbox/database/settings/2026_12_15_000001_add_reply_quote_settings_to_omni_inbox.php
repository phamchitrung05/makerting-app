<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung nhóm cấu hình chỉ dẫn Reply Quote
 * (trả lời trích dẫn tin nhắn) cho nhóm `'omni_inbox'`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $fields = [
            'reply_quote_enabled'      => false,
            'reply_quote_mode'         => 'multi_topic',
            'reply_quote_instructions' => null,
        ];

        foreach ($fields as $key => $default) {
            $fullKey = "omni_inbox.{$key}";
            if (! $this->migrator->exists($fullKey)) {
                $this->migrator->add($fullKey, $default);
            }
        }
    }

    public function down(): void
    {
        $keys = [
            'reply_quote_enabled',
            'reply_quote_mode',
            'reply_quote_instructions',
        ];

        foreach ($keys as $key) {
            $fullKey = "omni_inbox.{$key}";
            if ($this->migrator->exists($fullKey)) {
                $this->migrator->delete($fullKey);
            }
        }
    }
};
