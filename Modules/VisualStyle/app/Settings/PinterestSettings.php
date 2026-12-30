<?php

namespace Modules\VisualStyle\Settings;

use Illuminate\Validation\Rule;
use Modules\Settings\Contracts\ModularSettingsContract;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt Pinterest & Kho Chất liệu (`group = 'pinterest'`)
 * đăng ký từ `Modules/VisualStyle` vào `SettingsRegistry` (đồng bộ chuẩn
 * với `MediaStorageSettings` của Google Drive).
 * =====================================================================
 *
 * Toàn bộ khóa bí mật (`pinterest_app_secret`, `pinterest_access_token`)
 * được Spatie mã hóa DB qua `encrypted()` và tự động che thành
 * `*_configured` khi trả qua API `/api/v1/admin/settings/pinterest`.
 */
class PinterestSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan — client gửi expected_version để chống ghi đè. */
    public int $version;

    public bool $pinterest_enabled;

    public string $pinterest_auth_mode;

    public ?string $pinterest_app_id;

    public ?string $pinterest_app_secret;

    public ?string $pinterest_redirect_uri;

    public ?string $pinterest_access_token;

    public string $pinterest_scopes;

    public int $pinterest_sync_max_pins;

    public bool $pinterest_include_secret_boards;

    /** CHỨC NĂNG: Trả tên nhóm cài đặt. */
    public static function group(): string
    {
        return 'pinterest';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $fromConfig = config('settings_schemas.pinterest');
        if (is_array($fromConfig) && isset($fromConfig['fields'])) {
            return $fromConfig;
        }

        $path = __DIR__ . '/../../config/setting.php';

        return is_file($path) ? (array) require $path : ['group' => 'pinterest', 'fields' => []];
    }

    /** @return array<string, array<string, mixed>> */
    public static function fieldDefinitions(): array
    {
        $fields = self::schema()['fields'] ?? [];

        return is_array($fields) ? $fields : [];
    }

    /** CHỨC NĂNG: Trả giá trị mặc định của các cài đặt. */
    public static function defaults(): array
    {
        $defaults = [];
        foreach (self::fieldDefinitions() as $key => $def) {
            $defaults[$key] = $def['default'] ?? null;
        }

        return $defaults;
    }

    /** CHỨC NĂNG: Trả luật kiểm tra của các cài đặt. */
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

    /** CHỨC NĂNG: Trả các trường bí mật cần mã hóa và che khi hiển thị. */
    public static function secretProperties(): array
    {
        $secrets = [];
        foreach (self::fieldDefinitions() as $key => $def) {
            if (! empty($def['secret'])) {
                $secrets[] = $key;
            }
        }

        return $secrets;
    }

    /** @return list<string> */
    public static function encrypted(): array
    {
        return self::secretProperties();
    }

    /** CHỨC NĂNG: Trả nhóm quyền của màn hình cài đặt. */
    public static function permission(): string
    {
        return 'settings.pinterest';
    }
}
