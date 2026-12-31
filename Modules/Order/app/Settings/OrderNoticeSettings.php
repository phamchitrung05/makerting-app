<?php

namespace Modules\Order\Settings;

use Modules\Settings\Contracts\ModularSettingsContract;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt tin báo đơn hàng (`group = 'order_notices'`)
 * đăng ký vào `SettingsRegistry` theo hợp đồng `ModularSettingsContract`.
 * =====================================================================
 *
 * Code nghiệp vụ KHÔNG đọc thẳng class này mà đọc qua `OrderNoticeConfig`,
 * nơi có giá trị dự phòng khi bảng settings chưa được seed.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - group(): trả khóa nhóm `'order_notices'`.
 * - fieldDefinitions(): nạp định nghĩa field từ `config/setting.php`.
 * - defaults() / validationRules() / secretProperties() / permission(): đáp ứng contract.
 * =====================================================================
 */
class OrderNoticeSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan chống hai người sửa đè lên nhau. */
    public int $version;

    public string $completed_mode;

    public string $delivered_mode;

    public int $delay_minutes;

    public bool $quiet_hours_enabled;

    public string $quiet_hours_start;

    public string $quiet_hours_end;

    public string $template_completed_pickup;

    public string $template_completed_shipping;

    public string $template_delivered_unpaid;

    public string $template_delivered_unpaid_without_image;

    public string $template_delivered_paid;

    public bool $debt_alert_enabled;

    public int $debt_alert_days;

    /** CHỨC NĂNG: Khóa nhóm trong bảng settings. INPUT: không. OUTPUT: string. */
    public static function group(): string
    {
        return 'order_notices';
    }

    /**
     * CHỨC NĂNG: Đọc định nghĩa field từ `Modules/Order/config/setting.php`.
     * INPUT: không. OUTPUT: array<string, array<string, mixed>>.
     */
    public static function fieldDefinitions(): array
    {
        $schema = config('settings_schemas.order_notices');
        if (! is_array($schema) || ! isset($schema['fields'])) {
            $schema = (array) require __DIR__ . '/../../config/setting.php';
        }

        return is_array($schema['fields'] ?? null) ? $schema['fields'] : [];
    }

    /** CHỨC NĂNG: Giá trị mặc định của mọi field. INPUT: không. OUTPUT: array<string, mixed>. */
    public static function defaults(): array
    {
        return array_map(static fn (array $def): mixed => $def['default'] ?? null, self::fieldDefinitions());
    }

    /** CHỨC NĂNG: Rule validate khi lưu. INPUT: không. OUTPUT: array<string, mixed>. */
    public static function validationRules(): array
    {
        return array_map(static fn (array $def): array => $def['rules'] ?? ['nullable'], self::fieldDefinitions());
    }

    /** CHỨC NĂNG: Nhóm này không có trường bí mật. INPUT: không. OUTPUT: array. */
    public static function secretProperties(): array
    {
        return [];
    }

    /** CHỨC NĂNG: Tiền tố quyền xem/sửa nhóm. INPUT: không. OUTPUT: string. */
    public static function permission(): string
    {
        return 'settings.order_notices';
    }
}
