<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung nhóm cấu hình điều phối AI,
 * chống bắn trùng tin & tối ưu đọc ảnh Vision cho `'omni_inbox'`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $fields = [
            'single_worker_per_conversation'  => true,
            'double_check_after_llm'          => true,
            'image_only_min_debounce_seconds' => 12,
            'vision_max_images_per_turn'      => 2,
            'vision_bulk_album_min_images'    => 5,
            'vision_bulk_album_gap_seconds'   => 30,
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
            'single_worker_per_conversation',
            'double_check_after_llm',
            'image_only_min_debounce_seconds',
            'vision_max_images_per_turn',
            'vision_bulk_album_min_images',
            'vision_bulk_album_gap_seconds',
        ];

        foreach ($keys as $key) {
            $fullKey = "omni_inbox.{$key}";
            if ($this->migrator->exists($fullKey)) {
                $this->migrator->delete($fullKey);
            }
        }
    }
};
