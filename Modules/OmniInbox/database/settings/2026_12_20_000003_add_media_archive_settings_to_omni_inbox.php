<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung cấu hình tự động lưu ảnh khách gửi
 * về thư viện Media theo danh mục mô tả AI Vision (`media_archive_enabled`,
 * `media_archive_rules`).
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('omni_inbox.media_archive_enabled')) {
            $this->migrator->add('omni_inbox.media_archive_enabled', false);
        }

        if (! $this->migrator->exists('omni_inbox.media_archive_rules')) {
            $this->migrator->add('omni_inbox.media_archive_rules', []);
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('omni_inbox.media_archive_enabled')) {
            $this->migrator->delete('omni_inbox.media_archive_enabled');
        }

        if ($this->migrator->exists('omni_inbox.media_archive_rules')) {
            $this->migrator->delete('omni_inbox.media_archive_rules');
        }
    }
};
