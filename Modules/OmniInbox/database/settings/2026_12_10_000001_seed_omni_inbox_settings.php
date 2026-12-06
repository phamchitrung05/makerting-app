<?php

use Modules\OmniInbox\Settings\OmniInboxSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Seed giá trị mặc định nhóm 'omni_inbox'
 * vào bảng `settings`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('omni_inbox.version', 1);

        foreach (OmniInboxSettings::defaults() as $name => $value) {
            $this->migrator->add("omni_inbox.{$name}", $value);
        }
    }

    public function down(): void
    {
        $this->migrator->delete('omni_inbox.version');

        foreach (array_keys(OmniInboxSettings::defaults()) as $name) {
            $this->migrator->delete("omni_inbox.{$name}");
        }
    }
};
