<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung trường `vision_ai_model_id` cho
 * nhóm `'omni_inbox'` để cấu hình Model AI Đọc ảnh (Vision) riêng.
 * =====================================================================
 *
 * Dùng cho luồng 2 chặng: Vision Model mô tả ảnh khách gửi (cache 1 lần)
 * -> Model AI Tư vấn đọc mô tả để trả lời khách ngay cả khi LLM tư vấn
 * không có capability `vision`.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('omni_inbox.vision_ai_model_id')) {
            $this->migrator->add('omni_inbox.vision_ai_model_id', null);
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('omni_inbox.vision_ai_model_id')) {
            $this->migrator->delete('omni_inbox.vision_ai_model_id');
        }
    }
};
