<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Settings\Settings\GeneralSettings;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test kiểm chứng tách biệt hoàn toàn giữa
 * Public Website (`/`) và khu vực Admin SPA (`/admin/*`).
 * =====================================================================
 *
 * Kiểm chứng:
 * 1. `GET /` trả về giao diện Public Blade (`public.home`), không tải Admin SPA
 *    và không chứa bất kỳ đường link nào dẫn sang `/admin`.
 * 2. `GET /admin`, `GET /admin/login`, `GET /admin/omni-inbox/chat` trả về Admin SPA.
 * 3. `GET /privacy-policy` công khai, song ngữ, dùng thông tin liên hệ trong Cài đặt.
 * 4. `GET /login` và đường dẫn lạ ngoài `/admin` trả `404` (không lộ đường dẫn quản trị).
 * =====================================================================
 */
class PublicAndAdminRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_serves_public_home_without_admin_links_or_spa(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertViewIs('public.home')
            ->assertSee('Malibu Print')
            ->assertDontSee('/admin')
            ->assertDontSee('window.__REVERB_CONFIG__');
    }

    public function test_admin_paths_serve_admin_spa_application_view(): void
    {
        foreach (['/admin', '/admin/login', '/admin/omni-inbox/chat'] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertViewIs('application');
        }
    }

    public function test_legacy_login_and_unknown_public_paths_return_404_without_leaking_admin(): void
    {
        $this->get('/login')->assertNotFound();
        $this->get('/duong-dan-khong-ton-tai')->assertNotFound();
    }

    /**
     * CHỨC NĂNG: Trang chính sách mở được khi chưa đăng nhập, có đủ 2 ngôn ngữ, thông tin liên hệ
     *            lấy từ Cài đặt chung và không lộ đường dẫn quản trị; trang chủ có liên kết tới.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi cài đặt vào CSDL test.
     */
    public function test_privacy_policy_is_public_bilingual_and_uses_site_contact(): void
    {
        $settings = app(GeneralSettings::class);
        $settings->contact_email = 'lienhe@example.com';
        $settings->save();

        $this->get('/privacy-policy')
            ->assertOk()
            ->assertViewIs('public.privacy')
            ->assertSee('Chính sách quyền riêng tư')
            ->assertSee('Privacy Policy')
            ->assertSee('Pinterest')
            ->assertSee('mailto:lienhe@example.com', false)
            ->assertDontSee('/admin');

        $this->get('/chinh-sach-quyen-rieng-tu')->assertStatus(301)->assertRedirect('/privacy-policy');
        $this->get('/')->assertSee(route('public.privacy'), false);
    }

    /** CHỨC NĂNG: Chưa đọc được cài đặt thì trang chính sách vẫn hiển thị, chỉ ẩn phần liên hệ. */
    public function test_privacy_policy_survives_unavailable_settings(): void
    {
        $this->app->bind(GeneralSettings::class, static fn () => throw new RuntimeException('chưa migrate'));

        $this->get('/privacy-policy')->assertOk()->assertSee('Hãy nhắn cho Malibu Print')->assertDontSee('mailto:', false);
    }
}
