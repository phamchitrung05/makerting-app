<?php

namespace Tests\Feature;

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
 * 3. `GET /login` và đường dẫn lạ ngoài `/admin` trả `404` (không lộ đường dẫn quản trị).
 * =====================================================================
 */
class PublicAndAdminRoutingTest extends TestCase
{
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
}
