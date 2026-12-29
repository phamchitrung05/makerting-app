<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Modules\Identity\Models\User;
use Modules\Settings\Registries\SettingsRegistry;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử nhóm cài đặt `pinterest` (`PinterestSettings`)
 * đồng bộ chuẩn với `MediaStorageSettings` của Google Drive:
 * - Đăng ký vào `SettingsRegistry`, phân quyền `settings.pinterest.{view,manage}`,
 *   mã hóa DB `pinterest_app_secret` & `pinterest_access_token`, che `*_configured`.
 * - `PinterestV5OAuthClient` ưu tiên đọc App ID / App Secret từ bảng `settings`
 *   ngay cả khi `.env` để trống.
 * - `POST /api/v1/admin/visual-style/pinterest/test` kiểm tra kết nối ở cả
 *   2 chế độ `oauth2` và `access_token` (kèm liên kết trực tiếp & tải Board).
 * =====================================================================
 */
class PinterestSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->artisan('migrate', ['--path' => 'Modules/VisualStyle/database/settings', '--realpath' => true]);

        foreach ([
            'settings.pinterest.view',
            'settings.pinterest.manage',
            'visual.style.view',
            'visual.style.manage',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    /**
     * @param  list<string>  $perms
     * @return array<string, string>
     */
    private function authHeaders(array $perms): array
    {
        $user = User::query()->create([
            'name'     => 'Pinterest Settings Tester',
            'email'    => 'pin-settings-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);
        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    public function test_pinterest_settings_registered_masks_secrets_encrypts_db_and_feeds_oauth_client_without_env(): void
    {
        // Xóa sạch biến .env để chứng minh OAuthClient đọc trực tiếp từ UI Settings DB
        config([
            'visualstyle.pinterest.app_id'     => '',
            'visualstyle.pinterest.app_secret' => '',
        ]);

        /** @var SettingsRegistry $registry */
        $registry = app(SettingsRegistry::class);
        $this->assertTrue($registry->has('pinterest'));

        // User không có quyền -> 403
        $noPermHeaders = $this->authHeaders([]);
        $this->getJson('/api/v1/admin/settings/pinterest', $noPermHeaders)->assertStatus(403);

        auth()->forgetGuards();
        $headers = $this->authHeaders(['settings.pinterest.view', 'settings.pinterest.manage']);

        // 1. GET mặc định
        $getRes = $this->getJson('/api/v1/admin/settings/pinterest', $headers)
            ->assertOk()
            ->assertJsonPath('data.group', 'pinterest')
            ->assertJsonPath('data.values.pinterest_auth_mode', 'oauth2')
            ->assertJsonPath('data.values.pinterest_app_secret_configured', false);

        $version = (int) $getRes->json('data.version');

        // 2. PUT lưu App ID & App Secret từ giao diện Cài đặt
        $putRes = $this->putJson('/api/v1/admin/settings/pinterest', [
            'expected_version' => $version,
            'values'           => [
                'pinterest_enabled'               => true,
                'pinterest_auth_mode'             => 'oauth2',
                'pinterest_app_id'                => 'ui_app_id_778899',
                'pinterest_app_secret'            => 'ui_super_secret_key_xyz',
                'pinterest_sync_max_pins'         => 150,
                'pinterest_include_secret_boards' => false,
            ],
        ], $headers);

        $putRes->assertOk()
            ->assertJsonPath('data.version', $version + 1)
            ->assertJsonPath('data.values.pinterest_app_id', 'ui_app_id_778899')
            ->assertJsonPath('data.values.pinterest_app_secret_configured', true);

        $this->assertArrayNotHasKey('pinterest_app_secret', $putRes->json('data.values'));

        // Kiểm tra payload trong DB đã được mã hóa (KHÔNG lưu plaintext)
        $dbCipher = (string) DB::table('settings')
            ->where('group', 'pinterest')
            ->where('name', 'pinterest_app_secret')
            ->value('payload');
        $this->assertNotEmpty($dbCipher);
        $this->assertStringNotContainsString('ui_super_secret_key_xyz', $dbCipher);

        // 3. Gửi PUT tiếp theo để trống secret -> giữ nguyên secret cũ
        $this->putJson('/api/v1/admin/settings/pinterest', [
            'expected_version' => $version + 1,
            'values'           => [
                'pinterest_sync_max_pins' => 180,
                'pinterest_app_secret'    => '',
            ],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.values.pinterest_app_secret_configured', true)
            ->assertJsonPath('data.values.pinterest_sync_max_pins', 180);

        // 4. Lấy URL OAuth2: phải dùng đúng `ui_app_id_778899` từ Settings & tự bỏ `:read_secret` khi tắt include_secret_boards
        $authUrlRes = $this->getJson('/api/v1/admin/visual-style/pinterest/authorize-url', $headers)
            ->assertOk();

        $authorizeUrl = (string) $authUrlRes->json('data.authorize_url');
        $this->assertStringContainsString('client_id=ui_app_id_778899', $authorizeUrl);
        $this->assertStringNotContainsString('read_secret', $authorizeUrl);
    }

    public function test_pinterest_test_endpoint_supports_access_token_mode_and_direct_board_link(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.pinterest.com/v5/user_account' => Http::response([
                'id'            => 'pin_direct_55',
                'username'      => 'malibu_owner',
                'business_name' => 'Malibu Print Personal',
            ], 200),
            'api.pinterest.com/v5/boards*' => Http::response([
                'items' => [
                    [
                        'id'        => 'b_bg_01',
                        'name'      => 'Chất liệu nền giấy Kraft & Palette',
                        'privacy'   => 'SECRET',
                        'pin_count' => 35,
                    ],
                ],
                'bookmark' => null,
            ], 200),
        ]);

        $headers = $this->authHeaders(['settings.pinterest.view', 'settings.pinterest.manage']);

        $this->postJson('/api/v1/admin/visual-style/pinterest/test', [
            'pinterest_auth_mode'             => 'access_token',
            'pinterest_access_token'          => 'pina_direct_personal_token_999',
            'pinterest_include_secret_boards' => true,
            'connect_token'                   => true,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.mode', 'access_token')
            ->assertJsonPath('data.account.username', 'malibu_owner')
            ->assertJsonPath('data.boards_count', 1);

        $this->getJson('/api/v1/admin/visual-style/pinterest/status', $headers)
            ->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.boards_count', 1);

        $boardsRes = $this->getJson('/api/v1/admin/visual-style/pinterest/boards', $headers)
            ->assertOk();
        $this->assertSame('background_texture', $boardsRes->json('data.items.0.mapped_category'));
    }
}
