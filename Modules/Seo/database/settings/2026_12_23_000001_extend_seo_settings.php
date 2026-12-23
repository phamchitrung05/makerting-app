<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * =====================================================================
 * MIGRATION (Spatie settings): Mở rộng nhóm `seo` (Modules/Seo) với đầy đủ
 * trường chuẩn SEO Google (Trang chủ, Admin, OG, Twitter, Schema, Page Overrides).
 * =====================================================================
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $defaults = [
            'seo.og_image_media_id' => null,
            'seo.twitter_card'      => 'summary_large_image',
            'seo.home_title'        => 'Malibu Print — Thiết kế & In ấn chuyên nghiệp',
            'seo.home_description'  => 'Malibu Print — Thiết kế & In ấn bao bì, tem nhãn chuyên nghiệp.',
            'seo.home_keywords'     => null,
            'seo.admin_title'       => 'Quản trị — Malibu Print',
            'seo.admin_index'       => false,
            'seo.admin_follow'      => false,
            'seo.og_type'           => 'website',
            'seo.og_locale'         => 'vi_VN',
            'seo.schema_org_type'   => 'LocalBusiness',
            'seo.page_overrides'    => [],
        ];

        foreach ($defaults as $key => $value) {
            if (! $this->migrator->exists($key)) {
                $this->migrator->add($key, $value);
            }
        }
    }

    public function down(): void
    {
        $keys = [
            'seo.og_image_media_id',
            'seo.twitter_card',
            'seo.home_title',
            'seo.home_description',
            'seo.home_keywords',
            'seo.admin_title',
            'seo.admin_index',
            'seo.admin_follow',
            'seo.og_type',
            'seo.og_locale',
            'seo.schema_org_type',
            'seo.page_overrides',
        ];

        foreach ($keys as $key) {
            if ($this->migrator->exists($key)) {
                $this->migrator->delete($key);
            }
        }
    }
};
