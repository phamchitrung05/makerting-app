<?php

use Modules\VisualStyle\Settings\PinterestSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Seed giá trị mặc định nhóm 'pinterest'
 * (Pinterest API v5 & Kho Chất liệu) vào bảng `settings`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('pinterest.version')) {
            $this->migrator->add('pinterest.version', 1);
        }

        $secrets = PinterestSettings::secretProperties();

        foreach (PinterestSettings::defaults() as $name => $default) {
            if ($this->migrator->exists("pinterest.{$name}")) {
                continue;
            }

            if (in_array($name, $secrets, true)) {
                $this->migrator->addEncrypted("pinterest.{$name}", $default);
            } else {
                $this->migrator->add("pinterest.{$name}", $default);
            }
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('pinterest.version')) {
            $this->migrator->delete('pinterest.version');
        }

        foreach (array_keys(PinterestSettings::defaults()) as $name) {
            if ($this->migrator->exists("pinterest.{$name}")) {
                $this->migrator->delete("pinterest.{$name}");
            }
        }
    }
};
