<?php

namespace Modules\Settings\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra đọc/ghi cấu hình AI, gồm model Fast.
 * CÁC HÀM/METHOD TRONG FILE: setUp(), admin(), test_can_get_and_update_ai_settings().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): DB test và tài khoản giả → assertion GET/PUT settings.
 * =====================================================================
 */
class AiSettingsTest extends TestCase
{
    use RefreshDatabase;

    /** INPUT: Không. OUTPUT: Settings/quyền trong DB test; SIDE EFFECT: khởi tạo fixture. */
    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Run settings migrations
        $this->artisan('migrate', ['--path' => 'Modules/Settings/database/settings', '--realpath' => true]);
        $this->artisan('migrate', ['--path' => 'Modules/CoreAi/database/settings', '--realpath' => true]);

        foreach ([
            'settings.ai.view', 'settings.ai.manage',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    /** INPUT: Không. OUTPUT: Admin giả có quyền đọc/ghi cài đặt AI. */
    private function admin(): User
    {
        $user = User::create([
            'name' => 'Admin',
            'email' => 'admin@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo(['settings.ai.view', 'settings.ai.manage']);

        return $user;
    }

    /** INPUT: GET/PUT có khóa version. OUTPUT: Giá trị cũ và model Fast được lưu/trả đúng. */
    public function test_can_get_and_update_ai_settings(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('admin')->plainTextToken;
        $headers = ['Authorization' => 'Bearer ' . $token];

        // 1. GET
        $res = $this->getJson('/api/v1/admin/settings/ai', $headers);
        $res->assertOk();
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('data.group', 'ai');
        $res->assertJsonStructure(['data' => ['values' => ['default_fast_model_id']]]);
        $res->assertJsonPath('data.values.default_fast_model_id', null);
        $version = $res->json('data.version');

        $provider = AiProvider::create([
            'key' => 'fast-test', 'name' => 'Fast test', 'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => 'fake', 'base_url' => 'https://ai.example.test',
            'api_key_encrypted' => 'fixture-only', 'is_active' => true,
        ]);
        $fastModel = AiModel::create([
            'ai_provider_id' => $provider->id, 'remote_model_id' => 'fast-test', 'label' => 'Fast test',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_STRUCTURED_OUTPUT],
            'is_enabled' => true, 'is_available' => true,
        ]);

        // 2. PUT
        $putData = [
            'expected_version' => $version,
            'values' => [
                'default_text_model_id' => null,
                'default_fast_model_id' => $fastModel->id,
                'default_image_model_id' => null,
                'default_video_model_id' => null,
                'default_language' => 'en',
            ],
        ];

        $putRes = $this->putJson('/api/v1/admin/settings/ai', $putData, $headers);
        $putRes->assertOk();
        $putRes->assertJsonPath('success', true);
        $putRes->assertJsonPath('data.version', $version + 1);
        $putRes->assertJsonPath('data.values.default_language', 'en');
        $putRes->assertJsonPath('data.values.default_fast_model_id', $fastModel->id);
        $this->getJson('/api/v1/admin/settings/ai', $headers)
            ->assertOk()->assertJsonPath('data.values.default_fast_model_id', $fastModel->id);
    }
}
