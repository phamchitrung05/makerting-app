<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Bổ sung cấu hình Web & Image Search
 * (`web_search_driver`, `serper_api_key` mã hóa, `serper_base_url`)
 * vào nhóm `ai`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('ai.web_search_driver')) {
            $this->migrator->add('ai.web_search_driver', 'serper');
        }
        if (! $this->migrator->exists('ai.serper_api_key')) {
            $this->migrator->addEncrypted('ai.serper_api_key', null);
        }
        if (! $this->migrator->exists('ai.serper_base_url')) {
            $this->migrator->add('ai.serper_base_url', 'https://google.serper.dev');
        }
    }

    public function down(): void
    {
        foreach (['web_search_driver', 'serper_api_key', 'serper_base_url'] as $name) {
            if ($this->migrator->exists("ai.{$name}")) {
                $this->migrator->delete("ai.{$name}");
            }
        }
    }
};
