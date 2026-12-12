<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung cấu hình Model AI riêng cho
 * nhóm `'omni_inbox'` (tư vấn khách hàng, phân tích ngầm, sinh ảnh, timeout).
 * =====================================================================
 *
 * Bảo đảm tương thích cả DB mới lẫn DB đã chạy migration khởi tạo trước đó.
 */
return new class extends SettingsMigration
{
    private const FIELDS = [
        'chat_ai_model_id'     => null,
        'analysis_ai_model_id' => null,
        'image_ai_model_id'    => null,
        'ai_timeout_seconds'   => 45,
    ];

    public function up(): void
    {
        foreach (self::FIELDS as $name => $default) {
            if (! $this->migrator->exists("omni_inbox.{$name}")) {
                $this->migrator->add("omni_inbox.{$name}", $default);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::FIELDS) as $name) {
            if ($this->migrator->exists("omni_inbox.{$name}")) {
                $this->migrator->delete("omni_inbox.{$name}");
            }
        }
    }
};
