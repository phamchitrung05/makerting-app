<?php

use Modules\Order\Settings\OrderNoticeSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Seed giá trị mặc định nhóm 'order_notices'.
 * Hai loại tin báo khách để 'manual': soạn sẵn, shop bấm gửi, chưa tự gửi.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    /** CHỨC NĂNG: Thêm các key còn thiếu. INPUT: không. OUTPUT: void. SIDE EFFECT: ghi bảng settings. */
    public function up(): void
    {
        foreach (['version' => 1] + OrderNoticeSettings::defaults() as $name => $default) {
            if (! $this->migrator->exists("order_notices.{$name}")) {
                $this->migrator->add("order_notices.{$name}", $default);
            }
        }
    }

    /** CHỨC NĂNG: Xóa nhóm khi rollback. INPUT: không. OUTPUT: void. SIDE EFFECT: xóa key trong bảng settings. */
    public function down(): void
    {
        foreach (['version', ...array_keys(OrderNoticeSettings::defaults())] as $name) {
            if ($this->migrator->exists("order_notices.{$name}")) {
                $this->migrator->delete("order_notices.{$name}");
            }
        }
    }
};
