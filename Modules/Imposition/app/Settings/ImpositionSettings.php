<?php

namespace Modules\Imposition\Settings;

use Illuminate\Validation\Rule;
use Modules\Settings\Contracts\ModularSettingsContract;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt Bình file & Phôi in (`group = 'imposition'`)
 * đăng ký vào `SettingsRegistry` theo hợp đồng `ModularSettingsContract`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - group(): trả khóa nhóm `'imposition'`.
 * - schema() / fieldDefinitions(): nạp định nghĩa field từ `config/setting.php`.
 * - defaults() / validationRules() / secretProperties(): đáp ứng `ModularSettingsContract`.
 * - permission(): tiền tố phân quyền `'settings.imposition'`.
 * =====================================================================
 */
class ImpositionSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan — client gửi expected_version để chống ghi đè. */
    public int $version;

    /** @var int Số ngày giữ file bình bài (PDF/PLT/SVG & phiên nháp chưa gắn đơn); 0 = tắt tự động xóa. */
    public int $file_retention_days;

    public static function group(): string
    {
        return 'imposition';
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $fromConfig = config('settings_schemas.imposition');
        if (is_array($fromConfig) && isset($fromConfig['fields'])) {
            return $fromConfig;
        }

        $path = __DIR__ . '/../../config/setting.php';

        return is_file($path) ? (array) require $path : ['group' => 'imposition', 'fields' => []];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function fieldDefinitions(): array
    {
        $fields = self::schema()['fields'] ?? [];

        return is_array($fields) ? $fields : [];
    }

    public static function defaults(): array
    {
        $defaults = [];
        foreach (self::fieldDefinitions() as $key => $def) {
            $defaults[$key] = $def['default'] ?? null;
        }

        return $defaults;
    }

    public static function validationRules(): array
    {
        $rules = [];
        foreach (self::fieldDefinitions() as $key => $def) {
            $fieldRules = is_array($def['rules'] ?? null) ? $def['rules'] : ['nullable'];
            if (is_array($def['options'] ?? null) && $def['options'] !== []) {
                $fieldRules[] = Rule::in($def['options']);
            }
            $rules[$key] = $fieldRules;
        }

        return $rules;
    }

    public static function secretProperties(): array
    {
        return [];
    }

    public static function permission(): string
    {
        return 'settings.imposition';
    }
}
