<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung trường `admin_path` vào nhóm `site`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    /** CHỨC NĂNG: Thêm đường dẫn quản trị, mặc định giữ `/admin`. SIDE EFFECT: INSERT 1 dòng settings. */
    public function up(): void
    {
        if (! $this->migrator->exists('site.admin_path')) {
            $this->migrator->add('site.admin_path', 'admin');
        }
    }

    /** CHỨC NĂNG: Gỡ cài đặt khi rollback. SIDE EFFECT: DELETE 1 dòng settings. */
    public function down(): void
    {
        if ($this->migrator->exists('site.admin_path')) {
            $this->migrator->delete('site.admin_path');
        }
    }
};
