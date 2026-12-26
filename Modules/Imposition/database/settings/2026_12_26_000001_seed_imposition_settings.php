<?php

use Modules\Imposition\Settings\ImpositionSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Seed giá trị mặc định nhóm 'imposition'
 * (số ngày giữ file bình bài `file_retention_days`) vào bảng `settings`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('imposition.version')) {
            $this->migrator->add('imposition.version', 1);
        }

        foreach (ImpositionSettings::defaults() as $name => $default) {
            if ($this->migrator->exists("imposition.{$name}")) {
                continue;
            }

            $this->migrator->add("imposition.{$name}", $default);
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('imposition.version')) {
            $this->migrator->delete('imposition.version');
        }

        foreach (array_keys(ImpositionSettings::defaults()) as $name) {
            if ($this->migrator->exists("imposition.{$name}")) {
                $this->migrator->delete("imposition.{$name}");
            }
        }
    }
};
