<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung các trường còn thiếu của nhóm 'site'
 * (Logo, Cài đặt cơ bản, Định dạng hiển thị) vào bảng `settings`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    private const ADDED = [
        'logo_media_id'        => null,
        'logo_url'             => null,
        'allow_register'       => true,
        'maintenance_mode'     => false,
        'multi_device_login'   => true,
        'show_landing_page'    => true,
        'enable_notifications' => true,
        'activity_log'         => true,
        'date_format'          => 'DD/MM/YYYY',
        'time_format'          => '24h',
        'number_format'        => '1,234,567.89',
        'currency'             => 'VND',
    ];

    public function up(): void
    {
        foreach (self::ADDED as $name => $default) {
            if (! $this->migrator->exists("site.{$name}")) {
                $this->migrator->add("site.{$name}", $default);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::ADDED) as $name) {
            if ($this->migrator->exists("site.{$name}")) {
                $this->migrator->delete("site.{$name}");
            }
        }
    }
};
