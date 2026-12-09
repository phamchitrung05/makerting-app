<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Đảm bảo 4 trường thông tin liên hệ/nhận diện
 * của nhóm `site` (`tagline`, `website_url`, `contact_phone`, `contact_address`)
 * luôn tồn tại trên cả các DB cũ đã chạy `2026_10_29_000001_seed_base_settings`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    private const FIELDS = [
        'tagline'         => null,
        'website_url'     => null,
        'contact_phone'   => null,
        'contact_address' => null,
    ];

    public function up(): void
    {
        foreach (self::FIELDS as $name => $default) {
            if (! $this->migrator->exists("site.{$name}")) {
                $this->migrator->add("site.{$name}", $default);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::FIELDS) as $name) {
            if ($this->migrator->exists("site.{$name}")) {
                $this->migrator->delete("site.{$name}");
            }
        }
    }
};
