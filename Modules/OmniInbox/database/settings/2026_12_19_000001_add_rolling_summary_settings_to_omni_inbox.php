<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung cấu hình Rolling Summary
 * (tóm tắt cuốn chiếu dài hạn) cho nhóm `'omni_inbox'`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $fields = [
            'rolling_summary_enabled'       => true,
            'rolling_summary_recent_window' => 25,
            'rolling_summary_batch_size'    => 15,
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
            'rolling_summary_enabled',
            'rolling_summary_recent_window',
            'rolling_summary_batch_size',
        ];

        foreach ($keys as $key) {
            $fullKey = "omni_inbox.{$key}";
            if ($this->migrator->exists($fullKey)) {
                $this->migrator->delete($fullKey);
            }
        }
    }
};
