<?php

use Modules\Media\Settings\MediaStorageSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Seed giá trị mặc định nhóm 'storage'
 * (Lưu trữ & Google Drive) vào bảng `settings`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('storage.version')) {
            $this->migrator->add('storage.version', 1);
        }

        $secrets = MediaStorageSettings::secretProperties();

        foreach (MediaStorageSettings::defaults() as $name => $default) {
            if ($this->migrator->exists("storage.{$name}")) {
                continue;
            }

            if (in_array($name, $secrets, true)) {
                $this->migrator->addEncrypted("storage.{$name}", $default);
            } else {
                $this->migrator->add("storage.{$name}", $default);
            }
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('storage.version')) {
            $this->migrator->delete('storage.version');
        }

        foreach (array_keys(MediaStorageSettings::defaults()) as $name) {
            if ($this->migrator->exists("storage.{$name}")) {
                $this->migrator->delete("storage.{$name}");
            }
        }
    }
};
