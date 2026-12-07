<?php

namespace Modules\Media\Settings;

use Illuminate\Validation\Rule;
use Modules\Settings\Contracts\ModularSettingsContract;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt Lưu trữ & Tài nguyên (`group = 'storage'`)
 * đăng ký từ `Modules/Media` vào `SettingsRegistry`.
 * =====================================================================
 * Toàn bộ khóa bí mật (`google_drive_service_account_json`,
 * `google_drive_client_secret`, `google_drive_refresh_token`) được Spatie
 * mã hóa DB qua `encrypted()` và che thành `*_configured` khi trả API.
 * =====================================================================
 */
class MediaStorageSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan — client gửi expected_version để chống ghi đè. */
    public int $version;

    public string $default_storage_driver;

    public bool $google_drive_enabled;

    public string $google_drive_auth_mode;

    public ?string $google_drive_folder_id;

    public ?string $google_drive_shared_drive_id;

    public ?string $google_drive_service_account_json;

    public ?string $google_drive_client_id;

    public ?string $google_drive_client_secret;

    public ?string $google_drive_refresh_token;

    public bool $google_drive_sync_media;

    public bool $google_drive_sync_backups;

    public bool $google_drive_make_public_link;

    public static function group(): string
    {
        return 'storage';
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $fromConfig = config('settings_schemas.storage');
        if (is_array($fromConfig) && isset($fromConfig['fields'])) {
            return $fromConfig;
        }

        $path = __DIR__ . '/../../config/setting.php';

        return is_file($path) ? (array) require $path : ['group' => 'storage', 'fields' => []];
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
        $secrets = [];
        foreach (self::fieldDefinitions() as $key => $def) {
            if (! empty($def['secret'])) {
                $secrets[] = $key;
            }
        }

        return $secrets;
    }

    /**
     * @return list<string>
     */
    public static function encrypted(): array
    {
        return self::secretProperties();
    }

    public static function permission(): string
    {
        return 'settings.storage';
    }
}
