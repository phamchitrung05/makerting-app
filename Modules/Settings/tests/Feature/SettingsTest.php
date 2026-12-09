<?php

namespace Modules\Settings\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\Settings\Registries\SettingsRegistry;
use Modules\Settings\Services\ModularSettingsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho module Settings.
 * =====================================================================
 * Kiểm chứng SettingsRegistry, GET/PUT /v1/admin/settings/{group}, khóa
 * version 409, che secret *_configured và phân quyền động theo group.
 * =====================================================================
 */
class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->runSettingsMigrations(); // Chạy settings migration của module.
        foreach ([
            'settings.site.view', 'settings.site.manage',
            'settings.security.view', 'settings.security.manage',
            'settings.mail.view', 'settings.mail.manage',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    private function runSettingsMigrations(): void
    {
        // Chạy settings migration của module (seed 3 nhóm).
        $this->artisan('migrate', ['--path' => 'Modules/Settings/database/settings', '--realpath' => true]);
    }

    private function admin(array $perms): User
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo($perms);

        return $user;
    }

    private function token(User $u): array
    {
        return ['Authorization' => 'Bearer '.$u->createToken('admin')->plainTextToken];
    }

    public function test_registry_nap_3_nhom(): void
    {
        $reg = app(SettingsRegistry::class);
        $groups = $reg->groups(); foreach (['site', 'security', 'mail'] as $g) { $this->assertContains($g, $groups); }
    }

    public function test_index_tra_danh_sach_nhom(): void
    {
        $user = $this->admin(['settings.site.view']);
        $res = $this->getJson('/api/v1/admin/settings', $this->token($user));
        $res->assertOk()->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['groups']]);
        $groups = collect($res->json('data.groups'))->pluck('group');
        $this->assertContains('site', $groups);
    }

    public function test_get_nhom_che_secret(): void
    {
        $user = $this->admin(['settings.mail.view', 'settings.mail.manage']);
        // Đặt mật khẩu SMTP trước.
        app(ModularSettingsService::class)->update('mail', ['mail_password' => 's3cret'], 1);

        $res = $this->getJson('/api/v1/admin/settings/mail', $this->token($user));
        $res->assertOk();
        $values = $res->json('data.values');
        $this->assertArrayNotHasKey('mail_password', $values, 'không được lộ giá trị secret');
        $this->assertTrue($values['mail_password_configured']);
    }

    public function test_update_tang_version_va_409(): void
    {
        $user = $this->admin(['settings.site.view', 'settings.site.manage']);
        $h = $this->token($user);

        // Lấy version hiện tại.
        $cur = $this->getJson('/api/v1/admin/settings/site', $h)->json('data.version');
        $this->assertSame(1, $cur);

        // Cập nhật đúng version.
        $ok = $this->putJson('/api/v1/admin/settings/site', [
            'expected_version' => 1,
            'values' => ['site_name' => 'Makerting Pro'],
        ], $h);
        $ok->assertOk()->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.values.site_name', 'Makerting Pro');

        // Gửi lại version cũ -> 409.
        $stale = $this->putJson('/api/v1/admin/settings/site', [
            'expected_version' => 1,
            'values' => ['site_name' => 'Hack'],
        ], $h);
        $stale->assertStatus(409);
    }

    public function test_update_giu_secret_khi_bo_trong(): void
    {
        $user = $this->admin(['settings.mail.view', 'settings.mail.manage']);
        $svc = app(ModularSettingsService::class);
        $svc->update('mail', ['mail_password' => 'keep-me'], 1);

        $h = $this->token($user);
        // Gửi mail_password rỗng -> phải giữ 'keep-me'.
        $res = $this->putJson('/api/v1/admin/settings/mail', [
            'expected_version' => 2,
            'values' => ['mail_host' => 'smtp.test', 'mail_password' => ''],
        ], $h);
        $res->assertOk();
        $this->assertSame('smtp.test', $res->json('data.values.mail_host'));
        $this->assertTrue($res->json('data.values.mail_password_configured'));
    }

    public function test_user_khong_quyen_bi_403(): void
    {
        $user = $this->admin([]); // Không cấp quyền.
        $res = $this->getJson('/api/v1/admin/settings/site', $this->token($user));
        $res->assertStatus(403);
    }

    public function test_group_khong_ton_tai_404(): void
    {
        $user = $this->admin(['settings.site.view']);
        $res = $this->getJson('/api/v1/admin/settings/khong-ton-tai', $this->token($user));
        $res->assertStatus(404);
    }

    public function test_mail_password_duoc_ma_hoa_trong_db(): void
    {
        $user = $this->admin(['settings.mail.view', 'settings.mail.manage']);
        $svc = app(ModularSettingsService::class);
        $svc->update('mail', ['mail_password' => 'my-smtp-secret'], 1);

        $payload = \DB::table('settings')
            ->where('group', 'mail')->where('name', 'mail_password')
            ->value('payload');

        // Phải là chuỗi mã hóa (Laravel Crypto base64 json) chứ không plaintext.
        $this->assertNotSame('"my-smtp-secret"', $payload);
        $this->assertStringNotContainsString('my-smtp-secret', (string) $payload);
        // Giải mã lại phải trả đúng giá trị (Spatie serialize khi encrypt).
        $this->assertSame('my-smtp-secret', unserialize(\Crypt::decryptString(json_decode($payload, true))));
    }

    public function test_update_tu_choi_key_la_khong_khai_bao(): void
    {
        $user = $this->admin(['settings.site.view', 'settings.site.manage']);
        $h = $this->token($user);

        // Gửi key lạ trùng tên property nội bộ của Settings + key rác.
        $res = $this->putJson('/api/v1/admin/settings/site', [
            'expected_version' => 1,
            'values' => [
                'site_name' => 'Hợp lệ',
                'config' => ['x' => 1],
                'mapper' => 'hack',
                'loaded' => true,
                'mail_password_configured' => true,
                'khong_khai_bao' => 'abc',
            ],
        ], $h);

        $res->assertOk();
        // Key lạ bị lọc — chỉ site_name ghi.
        $this->assertSame('Hợp lệ', $res->json('data.values.site_name'));
        $this->assertArrayNotHasKey('config', $res->json('data.values'));
        $this->assertArrayNotHasKey('mapper', $res->json('data.values'));
    }

    public function test_update_ghi_audit_log_thay_doi(): void
    {
        $user = $this->admin(['settings.site.view', 'settings.site.manage']);
        $svc = app(ModularSettingsService::class);

        // Gán causer = user đăng nhập để log ghi đúng ai sửa.
        $this->actingAs($user, 'admin');
        $svc->update('site', ['site_name' => 'Tên mới ABC'], 1);

        $log = \DB::table('activity_log')->latest('id')->first();
        $this->assertNotNull($log, 'phải ghi activity_log khi đổi config');
        $this->assertSame('updated', $log->event);
        $this->assertSame('settings.site.updated', $log->description);
        $this->assertSame($user->id, (int) $log->causer_id);

        $props = json_decode($log->properties, true);
        $this->assertSame('site', $props['settings_group']);
        $this->assertContains('site_name', $props['changed_fields']);
        $this->assertSame('Tên mới ABC', $props['changes']['site_name']['new']);
    }

    public function test_audit_log_khong_lo_gia_tri_secret(): void
    {
        $user = $this->admin(['settings.mail.view', 'settings.mail.manage']);
        $this->actingAs($user, 'admin');
        $svc = app(ModularSettingsService::class);

        $svc->update('mail', ['mail_password' => 'super-secret-pass'], 1);

        $raw = (string) \DB::table('activity_log')->latest('id')->value('properties');
        $this->assertStringNotContainsString('super-secret-pass', $raw, 'log không được chứa secret thật');

        $props = json_decode($raw, true);
        // Secret chỉ lưu cờ configured + tên trong secrets_touched.
        $this->assertContains('mail_password', $props['secrets_touched']);
        $this->assertTrue($props['changes']['mail_password_configured']['new'] ?? false);
    }

    public function test_audit_log_bo_qua_khi_khong_co_thay_doi(): void
    {
        $this->admin(['settings.site.view', 'settings.site.manage']);
        $svc = app(ModularSettingsService::class);

        $svc->update('site', ['site_name' => 'Giống y hệt'], 1);
        $countAfterFirst = \DB::table('activity_log')->count();
        $this->assertSame(1, $countAfterFirst, 'lần đổi đầu phải ghi 1 log');

        // Ghi đúng giá trị y hệt -> chỉ bump version, không log nghiệp vụ.
        $svc->update('site', ['site_name' => 'Giống y hệt'], 2);
        $this->assertSame(1, \DB::table('activity_log')->count(), 'không đổi gì thì không thêm log');
    }

    public function test_site_group_supports_extended_general_tab_fields(): void
    {
        $user = $this->admin(['settings.site.view', 'settings.site.manage']);
        $h = $this->token($user);

        $res = $this->putJson('/api/v1/admin/settings/site', [
            'expected_version' => 1,
            'values' => [
                'site_name'            => 'Malibu Print Admin',
                'website_url'          => 'https://malibuprint.vn',
                'tagline'              => 'In nhanh Quy Nhơn',
                'site_description'     => 'Hệ thống quản trị tiếp thị và in ấn',
                'contact_email'        => 'hello@malibuprint.vn',
                'contact_phone'        => '0931948343',
                'contact_address'      => 'Quy Nhơn, Bình Định',
                'timezone'             => 'Asia/Ho_Chi_Minh',
                'locale'               => 'vi',
                'logo_url'             => 'https://malibuprint.vn/logo.png',
                'allow_register'       => false,
                'maintenance_mode'     => true,
                'multi_device_login'   => false,
                'show_landing_page'    => false,
                'enable_notifications' => true,
                'activity_log'         => true,
                'date_format'          => 'YYYY-MM-DD',
                'time_format'          => '12h',
                'number_format'        => '1.234.567,89',
                'currency'             => 'USD',
            ],
        ], $h);

        $res->assertOk()
            ->assertJsonPath('data.values.site_name', 'Malibu Print Admin')
            ->assertJsonPath('data.values.logo_url', 'https://malibuprint.vn/logo.png')
            ->assertJsonPath('data.values.maintenance_mode', true)
            ->assertJsonPath('data.values.number_format', '1.234.567,89')
            ->assertJsonPath('data.values.currency', 'USD');
    }

    public function test_get_public_site_info_returns_whitelisted_keys_only(): void
    {
        $svc = app(ModularSettingsService::class);
        $svc->update('site', [
            'site_name'        => 'Malibu Print',
            'contact_phone'    => '0931948343',
            'contact_address'  => 'Quy Nhơn, Bình Định',
            'activity_log'     => false,
        ], 1);

        // 1. Lấy tất cả public keys -> có site_name/contact_phone, KHÔNG chứa key nội bộ.
        $all = $svc->getPublicSiteInfo();
        $this->assertSame('Malibu Print', $all['site_name']);
        $this->assertSame('0931948343', $all['contact_phone']);
        $this->assertSame('Quy Nhơn, Bình Định', $all['contact_address']);
        $this->assertArrayNotHasKey('version', $all);
        $this->assertArrayNotHasKey('activity_log', $all);
        $this->assertArrayNotHasKey('multi_device_login', $all);

        // 2. Truyền danh sách key có lẫn key nội bộ / key lạ -> chỉ giữ key hợp lệ trong whitelist.
        $filtered = $svc->getPublicSiteInfo(['site_name', 'contact_address', 'activity_log', 'mail_password']);
        $this->assertSame([
            'site_name'       => 'Malibu Print',
            'contact_address' => 'Quy Nhơn, Bình Định',
        ], $filtered);

        // 3. Truyền 1 key chuỗi đơn.
        $single = $svc->getPublicSiteInfo('contact_phone');
        $this->assertSame(['contact_phone' => '0931948343'], $single);

        // 4. Schema từ config/setting.php & hàm getAiReadableSettings() cho AI Agent.
        $schema = $svc->getSettingsSchema('site');
        $this->assertSame('site', $schema['group']);
        $this->assertArrayHasKey('contact_address', $schema['fields']);

        $aiSettings = $svc->getAiReadableSettings('site');
        $this->assertArrayHasKey('contact_address', $aiSettings);
        $this->assertSame('Quy Nhơn, Bình Định', $aiSettings['contact_address']['value']);
        $this->assertNotEmpty($aiSettings['contact_address']['description']);
        $this->assertArrayNotHasKey('logo_media_id', $aiSettings);
        $this->assertArrayNotHasKey('allow_register', $aiSettings);
        $this->assertArrayNotHasKey('activity_log', $aiSettings);

        $publicGrouped = $svc->getPublicSettings();
        $this->assertSame('Malibu Print', $publicGrouped['site']['site_name']);
        $this->assertArrayHasKey('allow_register', $publicGrouped['site']);
        $this->assertArrayNotHasKey('activity_log', $publicGrouped['site']);
    }

    public function test_automation_catalog_lists_module_commands_jobs_and_contract_status(): void
    {
        $admin = $this->admin(['settings.site.view']);

        $res = $this->withHeaders($this->token($admin))
            ->getJson('/api/v1/admin/settings/automation/catalog')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.architecture.has_shared_worker_contract', false);

        $modules = collect($res->json('data.modules'))->keyBy('module');

        $this->assertTrue($modules->has('Media'));
        $this->assertTrue($modules->has('AiAgentStudio'));
        $this->assertTrue($modules->has('OmniInbox'));
        $this->assertTrue($modules->has('VisualStyle'));
        $this->assertTrue($modules->has('WritingStyle'));

        $mediaCommands = collect($modules->get('Media')['commands'] ?? [])->pluck('name')->all();
        $this->assertContains('media:sync-google-drive', $mediaCommands);
        $this->assertContains('media:cleanup-ai-previews', $mediaCommands);

        $mediaJobs = collect($modules->get('Media')['jobs'] ?? [])->pluck('short_name')->all();
        $this->assertContains('GenerateAiImageJob', $mediaJobs);
        $this->assertContains('SyncAllMediaToGoogleDriveJob', $mediaJobs);

        $this->assertFalse($modules->get('Media')['has_task_center_contract']);
        $this->assertTrue($modules->get('AiAgentStudio')['has_task_center_contract']);
    }

    public function test_head_meta_tags_validate_render_safely_and_escape_xss(): void
    {
        $admin = $this->admin(['settings.site.view', 'settings.site.manage']);
        $h = $this->token($admin);

        // Name chứa ký tự nguy hiểm XSS -> chặn 422.
        $this->putJson('/api/v1/admin/settings/site', [
            'expected_version' => 1,
            'values'           => [
                'head_meta_tags' => [
                    ['attr' => 'name', 'name' => 'bad"><script>', 'content' => 'abc', 'enabled' => true],
                ],
            ],
        ], $h)->assertStatus(422);

        // Lưu thẻ Zalo OA (enabled) + thẻ Facebook (disabled) + thẻ có ký tự đặc biệt trong content.
        $this->putJson('/api/v1/admin/settings/site', [
            'expected_version' => 1,
            'values'           => [
                'head_meta_tags' => [
                    [
                        'attr'    => 'name',
                        'name'    => 'zalo-platform-site-verification',
                        'content' => 'ZALO_VERIFY_12345',
                        'enabled' => true,
                    ],
                    [
                        'attr'    => 'name',
                        'name'    => 'facebook-domain-verification',
                        'content' => 'FB_DISABLED_999',
                        'enabled' => false,
                    ],
                    [
                        'attr'    => 'property',
                        'name'    => 'og:custom_verify',
                        'content' => '"><script>alert(1)</script>',
                        'enabled' => true,
                    ],
                ],
            ],
        ], $h)->assertOk();

        // Đảm bảo không lộ vào public/AI settings.
        $svc = app(ModularSettingsService::class);
        $this->assertArrayNotHasKey('head_meta_tags', $svc->getPublicSiteInfo());
        $this->assertArrayNotHasKey('head_meta_tags', $svc->getAiReadableSettings('site'));

        // Render Blade layout chính và kiểm tra thẻ hợp lệ + escape XSS.
        $html = $this->withoutVite()->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="zalo-platform-site-verification" content="ZALO_VERIFY_12345" />', $html);
        $this->assertStringNotContainsString('FB_DISABLED_999', $html);
        $this->assertStringNotContainsString('"><script>alert(1)</script>', $html);
        $this->assertStringContainsString('<meta property="og:custom_verify" content="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;" />', $html);
    }

    /**
     * =====================================================================
     * TEST: ModularSettingsService tự đồng bộ các property bị thiếu trong bảng
     * `settings` khi gặp `MissingSettings`, không làm mất các giá trị cũ.
     * =====================================================================
     */
    public function test_load_auto_syncs_missing_properties_without_throwing(): void
    {
        $svc = app(ModularSettingsService::class);
        $svc->update('site', ['site_name' => 'Shop Giữ Nguyên'], 1);

        // Mô phỏng DB cũ bị thiếu 4 trường liên hệ của GeneralSettings.
        \Spatie\LaravelSettings\Models\SettingsProperty::query()
            ->where('group', 'site')
            ->whereIn('name', ['tagline', 'website_url', 'contact_phone', 'contact_address'])
            ->delete();

        app()->forgetInstance(\Modules\Settings\Settings\GeneralSettings::class);
        app()->forgetInstance(ModularSettingsService::class);

        $freshSvc = app(ModularSettingsService::class);
        $data = $freshSvc->get('site');

        $this->assertSame('Shop Giữ Nguyên', $data['values']['site_name']);
        $this->assertArrayHasKey('tagline', $data['values']);
        $this->assertArrayHasKey('website_url', $data['values']);
        $this->assertArrayHasKey('contact_phone', $data['values']);
        $this->assertArrayHasKey('contact_address', $data['values']);
        $this->assertDatabaseHas('settings', ['group' => 'site', 'name' => 'tagline']);
        $this->assertDatabaseHas('settings', ['group' => 'site', 'name' => 'contact_address']);
    }

    /**
     * =====================================================================
     * TEST: Tự đồng bộ property bí mật có mã hóa (`mail.mail_password`)
     * không gây DecryptException và vẫn trả cờ `mail_password_configured=false`.
     * =====================================================================
     */
    public function test_load_auto_syncs_missing_encrypted_secret_property(): void
    {
        \Spatie\LaravelSettings\Models\SettingsProperty::query()
            ->where('group', 'mail')
            ->where('name', 'mail_password')
            ->delete();

        app()->forgetInstance(\Modules\Settings\Settings\MailSettings::class);
        app()->forgetInstance(ModularSettingsService::class);

        $data = app(ModularSettingsService::class)->get('mail');

        $this->assertFalse($data['values']['mail_password_configured']);
        $this->assertArrayNotHasKey('mail_password', $data['values']);
        $this->assertDatabaseHas('settings', ['group' => 'mail', 'name' => 'mail_password']);
    }

    /**
     * =====================================================================
     * TEST: Lệnh `php artisan settings:sync` bổ sung các key còn thiếu cho
     * 1 group chỉ định và xử lý lỗi khi group không tồn tại.
     * =====================================================================
     */
    public function test_settings_sync_command_inserts_missing_keys(): void
    {
        \Spatie\LaravelSettings\Models\SettingsProperty::query()
            ->where('group', 'site')
            ->whereIn('name', ['tagline', 'website_url'])
            ->delete();

        $this->artisan('settings:sync', ['group' => 'site'])
            ->assertSuccessful();

        $this->assertDatabaseHas('settings', ['group' => 'site', 'name' => 'tagline']);
        $this->assertDatabaseHas('settings', ['group' => 'site', 'name' => 'website_url']);

        $this->artisan('settings:sync', ['group' => 'non_existent_group'])
            ->assertFailed();
    }

    /**
     * =====================================================================
     * TEST: User đã đăng nhập (không cần quyền settings.site) vẫn đọc được
     * endpoint công khai `/v1/admin/settings/public` để đồng bộ `date_format`.
     * =====================================================================
     */
    public function test_authenticated_user_can_read_public_site_settings_including_date_format(): void
    {
        $viewer = $this->admin([]);

        $this->getJson('/api/v1/admin/settings/public')
            ->assertUnauthorized();

        $this->getJson('/api/v1/admin/settings/public', $this->token($viewer))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.date_format', 'DD/MM/YYYY');
    }
}
