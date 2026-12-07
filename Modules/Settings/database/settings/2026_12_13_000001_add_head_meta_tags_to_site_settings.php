<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung trường `head_meta_tags` vào nhóm `site`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('site.head_meta_tags')) {
            $this->migrator->add('site.head_meta_tags', []);
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('site.head_meta_tags')) {
            $this->migrator->delete('site.head_meta_tags');
        }
    }
};
