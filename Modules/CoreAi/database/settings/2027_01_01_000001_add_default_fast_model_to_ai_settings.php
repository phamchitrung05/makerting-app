<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cấu hình model nhanh/nhẹ cho nhóm cài đặt AI.
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm khóa nếu chưa tồn tại.
 * - down(): xóa khóa nếu còn tồn tại.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): kho Spatie Settings → thêm/xóa khóa AI.
 * SIDE EFFECT: Ghi bảng settings qua migrator, tương thích SQLite/MySQL.
 * =====================================================================
 */
return new class extends SettingsMigration
{
    /** INPUT: Kho settings. OUTPUT: void; SIDE EFFECT: thêm khóa với giá trị null. */
    public function up(): void
    {
        if (! $this->migrator->exists('ai.default_fast_model_id')) {
            $this->migrator->add('ai.default_fast_model_id', null);
        }
    }

    /** INPUT: Kho settings. OUTPUT: void; SIDE EFFECT: xóa khóa model nhanh khi hoàn tác. */
    public function down(): void
    {
        if ($this->migrator->exists('ai.default_fast_model_id')) {
            $this->migrator->delete('ai.default_fast_model_id');
        }
    }
};
