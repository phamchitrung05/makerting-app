<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung công tắc `allow_ai_silence`
 * (cho phép AI chủ động im lặng `should_reply = false`) cho nhóm `'omni_inbox'`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $fullKey = 'omni_inbox.allow_ai_silence';
        if (! $this->migrator->exists($fullKey)) {
            $this->migrator->add($fullKey, true);
        }
    }

    public function down(): void
    {
        $fullKey = 'omni_inbox.allow_ai_silence';
        if ($this->migrator->exists($fullKey)) {
            $this->migrator->delete($fullKey);
        }
    }
};
