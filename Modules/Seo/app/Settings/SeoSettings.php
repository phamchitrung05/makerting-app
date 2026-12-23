<?php

namespace Modules\Seo\Settings;

use Illuminate\Validation\Rule;
use Modules\Settings\Contracts\ModularSettingsContract;
use Modules\Settings\Settings\GeneralSettings;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt SEO (group 'seo') thuộc `Modules/Seo`.
 * =====================================================================
 *
 * Nguồn sự thật duy nhất (Single Source of Truth) cho toàn bộ SEO toàn site:
 * - Quy tắc title mẫu (`title_template`: `%title% | %site_name%`) & fallback
 *   mô tả, ảnh OG, Twitter, robots (`global_index`, `global_follow`), canonical.
 * - SEO Trang chủ (`home_title`, `home_description`, `home_keywords`).
 * - SEO khu vực quản trị (`admin_title`, `admin_index`, `admin_follow`).
 * - Dữ liệu cấu trúc Schema.org (`schema_org_type`) & ghi đè theo từng URL
 *   (`page_overrides`: `/gioi-thieu`, `/san-pham`, `/blog/...`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - group()             : khóa nhóm 'seo'.
 * - defaults()          : giá trị mặc định an toàn.
 * - validationRules()   : rule validate khi PUT /v1/admin/settings/seo.
 * - secretProperties()  : không có trường bí mật.
 * - permission()        : tiền tố 'settings.seo'.
 * - normalizePath()     : chuẩn hóa đường dẫn URL để khớp `page_overrides`.
 * - safeAdminSeo()      : trả title & robots an toàn cho layout Admin SPA.
 * - safeSeoForPath()    : tổng hợp full meta tags + OG + Twitter + JSON-LD.
 * =====================================================================
 */
class SeoSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan — client gửi expected_version, hệ thống so khớp. */
    public int $version;

    /** @var string Mẫu thẻ title mặc định, có %title% và %site_name%. */
    public string $title_template;

    /** @var string|null Mô tả mặc định dùng khi model/trang thiếu seo_description. */
    public ?string $default_description;

    /** @var string|null URL ảnh OG mặc định toàn site khi không có og_image. */
    public ?string $default_og_image_url;

    /** @var int|null MediaAsset ID ảnh OG mặc định trong thư viện Media. */
    public ?int $og_image_media_id;

    /** @var string|null Handle Twitter/X (vd: '@malibuprint'). */
    public ?string $twitter_site;

    /** @var string Kiểu Twitter Card ('summary_large_image' | 'summary'). */
    public string $twitter_card;

    /** @var bool Cho phép index toàn cục (noindex site-wide khi tắt). */
    public bool $global_index;

    /** @var bool Cho phép follow link toàn cục. */
    public bool $global_follow;

    /** @var string|null Canonical base URL (vd https://malibuprint.cloud) nối slug. */
    public ?string $canonical_base_url;

    /** @var string|null Tiêu đề SEO trang chủ (`/`). */
    public ?string $home_title;

    /** @var string|null Mô tả SEO trang chủ (`/`). */
    public ?string $home_description;

    /** @var string|null Từ khóa SEO trang chủ (`meta keywords`). */
    public ?string $home_keywords;

    /** @var string|null Tiêu đề tab khu vực quản trị (`/admin`). */
    public ?string $admin_title;

    /** @var bool Cho phép Google index khu vực `/admin` (luôn khuyên false). */
    public bool $admin_index;

    /** @var bool Cho phép Google follow liên kết trong `/admin` (luôn khuyên false). */
    public bool $admin_follow;

    /** @var string Loại Open Graph mặc định ('website' | 'article'). */
    public string $og_type;

    /** @var string Ngôn ngữ Open Graph (mặc định 'vi_VN'). */
    public string $og_locale;

    /** @var string Loại thực thể JSON-LD Schema.org. */
    public string $schema_org_type;

    /** Ghi đè SEO riêng theo từng đường dẫn trang/bài viết (lưu mảng JSON). */
    public array $page_overrides;

    public static function group(): string
    {
        return 'seo';
    }

    public static function defaults(): array
    {
        return [
            'title_template'       => '%title% | %site_name%',
            'default_description'  => 'Malibu Print — Thiết kế & In ấn bao bì, tem nhãn chuyên nghiệp.',
            'default_og_image_url' => null,
            'og_image_media_id'    => null,
            'twitter_site'         => null,
            'twitter_card'         => 'summary_large_image',
            'global_index'         => true,
            'global_follow'        => true,
            'canonical_base_url'   => null,
            'home_title'           => 'Malibu Print — Thiết kế & In ấn chuyên nghiệp',
            'home_description'     => 'Malibu Print — Thiết kế & In ấn bao bì, tem nhãn chuyên nghiệp.',
            'home_keywords'        => null,
            'admin_title'          => 'Quản trị — Malibu Print',
            'admin_index'          => false,
            'admin_follow'         => false,
            'og_type'              => 'website',
            'og_locale'            => 'vi_VN',
            'schema_org_type'      => 'LocalBusiness',
            'page_overrides'       => [],
        ];
    }

    public static function validationRules(): array
    {
        return [
            'title_template'       => ['sometimes', 'required', 'string', 'max:255'],
            'default_description'  => ['nullable', 'string', 'max:500'],
            'default_og_image_url' => ['nullable', 'url', 'max:2048'],
            'og_image_media_id'    => ['nullable', 'integer', 'exists:media_assets,id'],
            'twitter_site'         => ['nullable', 'string', 'max:60'],
            'twitter_card'         => ['sometimes', 'required', 'string', Rule::in(['summary_large_image', 'summary'])],
            'global_index'         => ['sometimes', 'boolean'],
            'global_follow'        => ['sometimes', 'boolean'],
            'canonical_base_url'   => ['nullable', 'url', 'max:255'],
            'home_title'           => ['nullable', 'string', 'max:120'],
            'home_description'     => ['nullable', 'string', 'max:320'],
            'home_keywords'        => ['nullable', 'string', 'max:500'],
            'admin_title'          => ['nullable', 'string', 'max:120'],
            'admin_index'          => ['sometimes', 'boolean'],
            'admin_follow'         => ['sometimes', 'boolean'],
            'og_type'              => ['sometimes', 'required', 'string', Rule::in(['website', 'article'])],
            'og_locale'            => ['nullable', 'string', 'max:20'],
            'schema_org_type'      => ['sometimes', 'required', 'string', Rule::in(['Organization', 'LocalBusiness', 'Store', 'WebSite'])],
            'page_overrides'       => [
                'nullable',
                'array',
                'max:100',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null) {
                        return;
                    }
                    if (! is_array($value)) {
                        $fail('Danh sách SEO theo trang phải là mảng hợp lệ.');

                        return;
                    }

                    $allowedRobots = ['', 'index, follow', 'noindex, follow', 'index, nofollow', 'noindex, nofollow'];
                    $seenPaths = [];

                    foreach ($value as $idx => $item) {
                        if (! is_array($item)) {
                            $fail('Cấu hình SEO trang dòng #' . ($idx + 1) . ' không đúng định dạng.');

                            return;
                        }

                        $path = trim((string) ($item['path'] ?? ''));
                        if ($path === '' || mb_strlen($path) > 255 || ! str_starts_with($path, '/') || str_contains($path, "\0")) {
                            $fail('Đường dẫn dòng #' . ($idx + 1) . ' phải bắt đầu bằng dấu "/" (ví dụ: /gioi-thieu).');

                            return;
                        }

                        $normPath = self::normalizePath($path);
                        if (isset($seenPaths[$normPath])) {
                            $fail('Đường dẫn "' . $normPath . '" bị trùng lặp trong cấu hình SEO theo trang.');

                            return;
                        }
                        $seenPaths[$normPath] = true;

                        $robots = trim((string) ($item['robots'] ?? ''));
                        if (! in_array($robots, $allowedRobots, true)) {
                            $fail('Chỉ thị robots dòng #' . ($idx + 1) . ' không hợp lệ.');

                            return;
                        }

                        $title = (string) ($item['title'] ?? '');
                        if (mb_strlen($title) > 160 || str_contains($title, "\0")) {
                            $fail('Tiêu đề SEO dòng #' . ($idx + 1) . ' tối đa 160 ký tự.');

                            return;
                        }

                        $description = (string) ($item['description'] ?? '');
                        if (mb_strlen($description) > 320 || str_contains($description, "\0")) {
                            $fail('Mô tả SEO dòng #' . ($idx + 1) . ' tối đa 320 ký tự.');

                            return;
                        }

                        $canonical = trim((string) ($item['canonical_url'] ?? ''));
                        if ($canonical !== '' && ! filter_var($canonical, FILTER_VALIDATE_URL)) {
                            $fail('Canonical URL dòng #' . ($idx + 1) . ' không hợp lệ.');

                            return;
                        }

                        $ogImage = trim((string) ($item['og_image_url'] ?? ''));
                        if ($ogImage !== '' && ! str_starts_with($ogImage, '/') && ! filter_var($ogImage, FILTER_VALIDATE_URL)) {
                            $fail('URL ảnh OG dòng #' . ($idx + 1) . ' không hợp lệ.');

                            return;
                        }
                    }
                },
            ],
        ];
    }

    public static function secretProperties(): array
    {
        return [];
    }

    public static function permission(): string
    {
        return 'settings.seo';
    }

    /**
     * Chuẩn hóa đường dẫn trang để khớp `page_overrides` (`/` hoặc `/slug` không dấu `/` cuối).
     */
    public static function normalizePath(?string $path): string
    {
        $clean = trim((string) $path);
        if ($clean === '' || $clean === '/') {
            return '/';
        }

        $parsed = parse_url($clean, PHP_URL_PATH);
        $clean = is_string($parsed) ? $parsed : $clean;
        $clean = '/' . ltrim($clean, '/');

        return strlen($clean) > 1 ? rtrim($clean, '/') : '/';
    }

    /**
     * Đọc an toàn thông tin cơ bản từ `GeneralSettings` (tránh crash nếu DB chưa seed `site`).
     *
     * @return array<string, string>
     */
    private static function safeSiteInfo(): array
    {
        $fallback = [
            'site_name'       => (string) config('app.name', 'Malibu Print'),
            'website_url'     => '',
            'logo_url'        => '',
            'site_description' => '',
            'contact_phone'   => '',
            'contact_email'   => '',
            'contact_address' => '',
        ];

        try {
            $site = app(GeneralSettings::class);

            return [
                'site_name'        => trim((string) ($site->site_name ?? '')) ?: $fallback['site_name'],
                'website_url'      => trim((string) ($site->website_url ?? '')),
                'logo_url'         => trim((string) ($site->logo_url ?? '')),
                'site_description' => trim((string) ($site->site_description ?? '')),
                'contact_phone'    => trim((string) ($site->contact_phone ?? '')),
                'contact_email'    => trim((string) ($site->contact_email ?? '')),
                'contact_address'  => trim((string) ($site->contact_address ?? '')),
            ];
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * Đọc mảng giá trị `SeoSettings` an toàn (fallback `defaults()` nếu DB chưa migrate).
     *
     * @return array<string, mixed>
     */
    private static function safeValues(): array
    {
        try {
            $registered = config('settings.settings', []);
            if (! in_array(self::class, $registered, true)) {
                config(['settings.settings' => array_merge($registered, [self::class])]);
            }

            return array_merge(self::defaults(), app(self::class)->toArray());
        } catch (\Throwable) {
            return self::defaults();
        }
    }

    /**
     * Trả tiêu đề & chỉ thị robots an toàn cho layout Admin SPA (`/admin`).
     *
     * @return array{title: string, robots: string}
     */
    public static function safeAdminSeo(): array
    {
        $values = self::safeValues();
        $site = self::safeSiteInfo();
        $title = trim((string) ($values['admin_title'] ?? ''));
        if ($title === '') {
            $title = "Quản trị — {$site['site_name']}";
        }

        $robots = ((bool) ($values['admin_index'] ?? false) ? 'index' : 'noindex')
            . ', '
            . ((bool) ($values['admin_follow'] ?? false) ? 'follow' : 'nofollow');

        return [
            'title'  => $title,
            'robots' => $robots,
        ];
    }

    /**
     * Tổng hợp bộ metadata SEO chuẩn Google (kèm OG, Twitter, Canonical, JSON-LD)
     * cho mọi trang public theo đường dẫn `$path`.
     *
     * @param  array<string, mixed>  $pageFallback
     * @return array<string, mixed>
     */
    public static function safeSeoForPath(?string $path = null, array $pageFallback = []): array
    {
        $currentPath = self::normalizePath($path ?? request()->getPathInfo());
        $values = self::safeValues();
        $site = self::safeSiteInfo();

        $override = null;
        if (is_array($values['page_overrides'] ?? null)) {
            foreach ($values['page_overrides'] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (array_key_exists('enabled', $row) && ! (bool) $row['enabled']) {
                    continue;
                }
                if (self::normalizePath($row['path'] ?? '') === $currentPath) {
                    $override = $row;
                    break;
                }
            }
        }

        $isHome = $currentPath === '/';
        $template = trim((string) ($values['title_template'] ?? '%title% | %site_name%')) ?: '%title% | %site_name%';
        $fallbackTitle = trim((string) ($pageFallback['title'] ?? ''));
        $overrideTitle = trim((string) ($override['title'] ?? ''));
        $homeTitle = trim((string) ($values['home_title'] ?? ''));

        if ($overrideTitle !== '') {
            $title = $overrideTitle;
        } elseif ($isHome && $homeTitle !== '') {
            $title = $homeTitle;
        } elseif ($fallbackTitle !== '') {
            $title = str_contains($fallbackTitle, $site['site_name'])
                ? $fallbackTitle
                : str_replace(['%title%', '%site_name%'], [$fallbackTitle, $site['site_name']], $template);
        } else {
            $title = $site['site_name'];
        }

        $overrideDesc = trim((string) ($override['description'] ?? ''));
        $homeDesc = trim((string) ($values['home_description'] ?? ''));
        $fallbackDesc = trim((string) ($pageFallback['description'] ?? ''));
        $defaultDesc = trim((string) ($values['default_description'] ?? ''));

        $description = match (true) {
            $overrideDesc !== '' => $overrideDesc,
            $isHome && $homeDesc !== '' => $homeDesc,
            $fallbackDesc !== '' => $fallbackDesc,
            $defaultDesc !== '' => $defaultDesc,
            default => $site['site_description'],
        };

        $overrideKeywords = trim((string) ($override['keywords'] ?? ''));
        $homeKeywords = trim((string) ($values['home_keywords'] ?? ''));
        $fallbackKeywords = trim((string) ($pageFallback['keywords'] ?? ''));
        $keywords = $overrideKeywords !== '' ? $overrideKeywords : ($isHome ? $homeKeywords : $fallbackKeywords);

        $overrideRobots = trim((string) ($override['robots'] ?? ''));
        $defaultRobots = ((bool) ($values['global_index'] ?? true) ? 'index' : 'noindex')
            . ', '
            . ((bool) ($values['global_follow'] ?? true) ? 'follow' : 'nofollow');
        $robots = $overrideRobots !== '' ? $overrideRobots : $defaultRobots;

        $baseUrl = rtrim(trim((string) ($values['canonical_base_url'] ?? '')) ?: $site['website_url'], '/');
        $overrideCanonical = trim((string) ($override['canonical_url'] ?? ''));
        if ($overrideCanonical !== '' && filter_var($overrideCanonical, FILTER_VALIDATE_URL)) {
            $canonical = $overrideCanonical;
        } elseif ($baseUrl !== '' && filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            $canonical = $baseUrl . ($currentPath === '/' ? '/' : $currentPath);
        } else {
            $canonical = url()->current();
        }

        $ogType = trim((string) ($values['og_type'] ?? 'website'));
        $ogType = in_array($ogType, ['website', 'article'], true) ? $ogType : 'website';
        $ogLocale = trim((string) ($values['og_locale'] ?? 'vi_VN')) ?: 'vi_VN';

        $overrideImage = trim((string) ($override['og_image_url'] ?? ''));
        $fallbackImage = trim((string) ($pageFallback['og_image'] ?? ''));
        $defaultImage = trim((string) ($values['default_og_image_url'] ?? ''));
        $rawImage = match (true) {
            $overrideImage !== '' => $overrideImage,
            $fallbackImage !== '' => $fallbackImage,
            $defaultImage !== '' => $defaultImage,
            default => $site['logo_url'],
        };
        $ogImage = $rawImage !== ''
            ? (str_starts_with($rawImage, 'http') ? $rawImage : url($rawImage))
            : '';

        $twitterCard = trim((string) ($values['twitter_card'] ?? 'summary_large_image'));
        $twitterCard = in_array($twitterCard, ['summary_large_image', 'summary'], true)
            ? $twitterCard
            : 'summary_large_image';
        $twitterSite = trim((string) ($values['twitter_site'] ?? ''));

        $schemaType = trim((string) ($values['schema_org_type'] ?? 'LocalBusiness'));
        if (! in_array($schemaType, ['Organization', 'LocalBusiness', 'Store', 'WebSite'], true)) {
            $schemaType = 'LocalBusiness';
        }

        $schema = array_filter([
            '@context'    => 'https://schema.org',
            '@type'       => $schemaType,
            'name'        => $site['site_name'],
            'url'         => $baseUrl !== '' ? $baseUrl : url('/'),
            'description' => $description !== '' ? $description : null,
            'logo'        => $site['logo_url'] !== '' ? (str_starts_with($site['logo_url'], 'http') ? $site['logo_url'] : url($site['logo_url'])) : null,
            'image'       => $ogImage !== '' ? $ogImage : null,
            'telephone'   => $site['contact_phone'] !== '' ? $site['contact_phone'] : null,
            'email'       => $site['contact_email'] !== '' ? $site['contact_email'] : null,
            'address'     => $site['contact_address'] !== '' ? $site['contact_address'] : null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        return [
            'site_name'    => $site['site_name'],
            'title'        => $title,
            'description'  => $description,
            'keywords'     => $keywords,
            'robots'       => $robots,
            'canonical'    => $canonical,
            'og_type'      => $ogType,
            'og_locale'    => $ogLocale,
            'og_image'     => $ogImage,
            'twitter_card' => $twitterCard,
            'twitter_site' => $twitterSite,
            'schema_json'  => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }
}
