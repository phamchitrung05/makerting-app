<?php

use Modules\OmniInbox\Settings\OmniInboxSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Seed giá trị mặc định cho nhóm cài đặt `'omni_inbox'`
 * vào bảng `settings` (Spatie Laravel Settings).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm `omni_inbox.version` và toàn bộ khóa trong `OmniInboxSettings::defaults()`.
 * - down(): xóa các khóa settings của `'omni_inbox'` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách giá trị mặc định từ `OmniInboxSettings::defaults()`.
 * - OUTPUT: Dòng cấu hình được ghi/xóa trên bảng `settings`.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    /**
     * CHỨC NĂNG: Thêm bản ghi cấu hình mặc định nhóm `'omni_inbox'` vào bảng `settings`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: INSERT bảng `settings`.
     */
    public function up(): void
    {
        $this->migrator->add('omni_inbox.version', 1);

        foreach (OmniInboxSettings::defaults() as $name => $value) {
            $this->migrator->add("omni_inbox.{$name}", $value);
        }
    }

    /**
     * CHỨC NĂNG: Xóa toàn bộ khóa cấu hình nhóm `'omni_inbox'` khi rollback.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DELETE khỏi bảng `settings`.
     */
    public function down(): void
    {
        $this->migrator->delete('omni_inbox.version');

        foreach (array_keys(OmniInboxSettings::defaults()) as $name) {
            $this->migrator->delete("omni_inbox.{$name}");
        }
    }
};
