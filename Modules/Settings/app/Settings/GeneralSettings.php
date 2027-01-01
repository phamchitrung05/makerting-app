<?php

namespace Modules\Settings\Settings;

use Illuminate\Validation\Rule;
use Modules\Settings\Contracts\ModularSettingsContract;
use Modules\Settings\Services\AdminPathResolver;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt Chung (group 'site') — thông tin nhận diện
 * và hành vi mặc định của toàn ứng dụng.
 * =====================================================================
 * Đọc định nghĩa fields, giá trị mặc định, rules và phân quyền public/AI
 * trực tiếp từ `Modules/Settings/config/setting.php`.
 * =====================================================================
 */
class GeneralSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan — client gửi expected_version, hệ thống so khớp. */
    public int $version;

    /** @var string Tên hiển thị của ứng dụng/site. */
    public string $site_name;

    /** @var string|null Mô tả ngắn dùng cho SEO mặc định & meta tag. */
    public ?string $site_description;

    /** @var string Múi giờ mặc định cho scheduler/hiển thị ngày giờ. */
    public string $timezone;

    /** @var string Ngôn ngữ mặc định của nội dung (locale). */
    public string $locale;

    /** @var string|null Email liên hệ hiển thị trên trang public. */
    public ?string $contact_email;

    /** @var string|null Khẩu hiệu / slogan ngắn. */
    public ?string $tagline;

    /** @var string|null Địa chỉ website public. */
    public ?string $website_url;

    /** @var string|null Số điện thoại liên hệ. */
    public ?string $contact_phone;

    /** @var string|null Địa chỉ liên hệ hiển thị. */
    public ?string $contact_address;

    /** @var int|null MediaAsset ID logo ứng dụng. */
    public ?int $logo_media_id;

    /** @var string|null URL logo ứng dụng. */
    public ?string $logo_url;

    /** @var bool Cho phép người dùng tự đăng ký tài khoản mới. */
    public bool $allow_register;

    /** @var bool Bật chế độ bảo trì hệ thống. */
    public bool $maintenance_mode;

    /** @var bool Cho phép đăng nhập cùng lúc nhiều thiết bị. */
    public bool $multi_device_login;

    /** @var bool Hiển thị trang giới thiệu công khai. */
    public bool $show_landing_page;

    /** @var bool Bật thông báo hệ thống. */
    public bool $enable_notifications;

    /** @var bool Ghi nhật ký hoạt động quan trọng. */
    public bool $activity_log;

    /** @var string Định dạng hiển thị ngày. */
    public string $date_format;

    /** @var string Định dạng hiển thị giờ ('24h' | '12h'). */
    public string $time_format;

    /** @var string Định dạng hiển thị số. */
    public string $number_format;

    /** @var string Đơn vị tiền tệ mặc định ('VND' | 'USD'). */
    public string $currency;

    /** @var string Đường dẫn mở trang quản trị, không có dấu `/`. Đọc qua AdminPathResolver. */
    public string $admin_path;

    /** Danh sách thẻ meta chèn vào <head> (lưu mảng JSON). */
    public array $head_meta_tags;

    public static function group(): string
    {
        return 'site';
    }

    /**
     * Trả toàn bộ schema từ `Modules/Settings/config/setting.php`.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $fromConfig = config('settings_schemas.site');
        if (is_array($fromConfig) && isset($fromConfig['fields'])) {
            return $fromConfig;
        }

        $path = __DIR__ . '/../../config/setting.php';

        return is_file($path) ? (array) require $path : ['group' => 'site', 'fields' => []];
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
            if ($key === 'admin_path') {
                $fieldRules[] = function (string $attribute, mixed $value, \Closure $fail): void {
                    $paths = app(AdminPathResolver::class);
                    if (! is_string($value) || ! $paths->isValidFormat($value)) {
                        $fail('Đường dẫn quản trị dài 3-40 ký tự, chỉ gồm chữ thường không dấu, số và dấu gạch ngang ở giữa.');
                    } elseif ($paths->isReserved($value)) {
                        $fail('Đường dẫn này đã dành cho trang khác. Hãy chọn tên khác.');
                    }
                };
            }
            if ($key === 'head_meta_tags') {
                $fieldRules[] = function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null) {
                        return;
                    }
                    if (! is_array($value)) {
                        $fail('Danh sách thẻ meta phải là mảng hợp lệ.');

                        return;
                    }

                    foreach ($value as $idx => $item) {
                        if (! is_array($item)) {
                            $fail("Thẻ meta dòng #" . ($idx + 1) . ' không đúng định dạng.');

                            return;
                        }

                        $attr = (string) ($item['attr'] ?? 'name');
                        if (! in_array($attr, ['name', 'property'], true)) {
                            $fail("Thuộc tính thẻ meta dòng #" . ($idx + 1) . ' chỉ chấp nhận name hoặc property.');

                            return;
                        }

                        $name = trim((string) ($item['name'] ?? ''));
                        if ($name === '' || ! preg_match('/^[a-zA-Z0-9._:-]{1,120}$/', $name)) {
                            $fail("Tên thẻ meta dòng #" . ($idx + 1) . ' chỉ được chứa chữ, số và ký tự . _ : - (tối đa 120 ký tự).');

                            return;
                        }

                        $content = (string) ($item['content'] ?? '');
                        if (trim($content) === '' || mb_strlen($content) > 500 || str_contains($content, "\0")) {
                            $fail("Giá trị content dòng #" . ($idx + 1) . ' không được để trống và tối đa 500 ký tự.');

                            return;
                        }
                    }
                };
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

    public static function permission(): string
    {
        return 'settings.site';
    }

    /**
     * Danh sách key công khai an toàn được phép đọc cho Public Frontend.
     *
     * @return list<string>
     */
    public static function publicKeys(): array
    {
        $keys = [];
        foreach (self::fieldDefinitions() as $key => $def) {
            if (! empty($def['public']) && empty($def['secret'])) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Danh sách key được phép trả cho AI Agent.
     *
     * @return list<string>
     */
    public static function aiReadableKeys(): array
    {
        $keys = [];
        foreach (self::fieldDefinitions() as $key => $def) {
            if (! empty($def['ai_readable']) && empty($def['secret'])) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Trả danh sách thẻ <meta> đã lọc an toàn để render vào <head> của Blade layout.
     *
     * @return list<array{attr: string, name: string, content: string}>
     */
    public static function safeHeadMetaTags(): array
    {
        try {
            $registered = config('settings.settings', []);
            if (! in_array(self::class, $registered, true)) {
                config(['settings.settings' => array_merge($registered, [self::class])]);
            }

            $raw = app(self::class)->head_meta_tags;
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($raw)) {
            return [];
        }

        $safe = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (array_key_exists('enabled', $item) && ! (bool) $item['enabled']) {
                continue;
            }

            $attr = ($item['attr'] ?? 'name') === 'property' ? 'property' : 'name';
            $name = trim((string) ($item['name'] ?? ''));
            $content = trim((string) ($item['content'] ?? ''));

            if ($name === '' || $content === '' || ! preg_match('/^[a-zA-Z0-9._:-]{1,120}$/', $name)) {
                continue;
            }

            $safe[] = [
                'attr'    => $attr,
                'name'    => $name,
                'content' => mb_substr($content, 0, 500),
            ];
        }

        return $safe;
    }

    /**
     * CHỨC NĂNG: Đọc an toàn thông tin liên hệ công khai cho trang public.
     * INPUT : không. OUTPUT: array{name, email, phone, address}, thiếu thì chuỗi rỗng.
     * SIDE EFFECT: không. EXCEPTION: không ném lỗi, kể cả khi CSDL chưa migrate.
     *
     * @return array{name: string, email: string, phone: string, address: string}
     */
    public static function safePublicContact(): array
    {
        try {
            $site = app(self::class);

            return [
                'name'    => trim((string) $site->site_name) ?: 'Malibu Print',
                'email'   => trim((string) $site->contact_email),
                'phone'   => trim((string) $site->contact_phone),
                'address' => trim((string) $site->contact_address),
            ];
        } catch (\Throwable) {
            return ['name' => 'Malibu Print', 'email' => '', 'phone' => '', 'address' => ''];
        }
    }
}
