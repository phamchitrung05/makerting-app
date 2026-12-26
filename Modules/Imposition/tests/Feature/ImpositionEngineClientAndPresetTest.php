<?php

namespace Modules\Imposition\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Models\User;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Imposition\Database\Seeders\ImpositionSheetPresetSeeder;
use Modules\Imposition\Enums\ImpositionBgMode;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Enums\ImpositionShape;
use Modules\Imposition\Exceptions\ImpositionEngineException;
use Modules\Imposition\Models\ImpositionItem;
use Modules\Imposition\Models\ImpositionProject;
use Modules\Imposition\Models\ImpositionSheetPreset;
use Modules\Imposition\Services\ImpositionEngineClient;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ImpositionEngineClientAndPresetTest extends TestCase
{
    use RefreshDatabase;

    private string $tempStorageRoot = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempStorageRoot = storage_path('framework/testing/imposition_' . uniqid('', true));
        File::ensureDirectoryExists($this->tempStorageRoot);
        config()->set('imposition.storage.root', $this->tempStorageRoot);
        config()->set('core.python_engine.url', 'http://127.0.0.1:8001');
        config()->set('core.python_engine.token', 'secret-imposition-token');
    }

    protected function tearDown(): void
    {
        if ($this->tempStorageRoot !== '' && File::isDirectory($this->tempStorageRoot)) {
            File::deleteDirectory($this->tempStorageRoot);
        }

        parent::tearDown();
    }

    private function admin(array $perms = [
        'imposition.view',
        'imposition.create',
        'imposition.export',
        'imposition.manage_presets',
    ]): User
    {
        static $seq = 0;
        $seq++;

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => "Imposition Admin {$seq}",
            'email'    => "imposition-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        foreach ($perms as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    /** @return array<string, string> */
    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    public function test_tables_relations_seeder_and_permissions_are_registered(): void
    {
        $this->assertTrue(Schema::hasTable('imposition_sheet_presets'));
        $this->assertTrue(Schema::hasTable('imposition_projects'));
        $this->assertTrue(Schema::hasTable('imposition_items'));

        $registry = app(PermissionRegistry::class);
        $modules = $registry->all();
        $this->assertArrayHasKey('imposition', $modules);
        $allPermissions = array_keys($modules['imposition']['permissions'] ?? []);
        $this->assertContains('imposition.view', $allPermissions);
        $this->assertContains('imposition.create', $allPermissions);
        $this->assertContains('imposition.export', $allPermissions);
        $this->assertContains('imposition.manage_presets', $allPermissions);

        // Chạy seeder 2 lần để bảo đảm idempotent
        (new ImpositionSheetPresetSeeder())->run();
        (new ImpositionSheetPresetSeeder())->run();

        $this->assertSame(2, ImpositionSheetPreset::query()->count());
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();
        $this->assertTrue($preset->is_default);
        $engineSpec = $preset->toEngineSheetSpec();
        $this->assertSame(325.0, (float) $engineSpec['safe_box_mm']['width']);
        $this->assertCount(4, $engineSpec['keepout_rects_mm'] ?? []);

        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-2026-0001',
            'title'           => 'Tem Bánh Bò Nhị Đỏ',
            'sheet_preset_id' => $preset->id,
            'shape'           => ImpositionShape::Circle->value,
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'status'          => ImpositionProjectStatus::Draft->value,
        ]);

        $item = ImpositionItem::query()->create([
            'project_id'      => $project->id,
            'sort_order'      => 1,
            'label'           => 'Vị Thốt Nốt',
            'quantity'        => 500,
            'bg_removal_mode' => ImpositionBgMode::FloodFill->value,
            'bg_tolerance'    => 15,
        ]);

        $this->assertSame($preset->id, $project->sheetPreset->id);
        $this->assertSame(1, $project->items()->count());
        $this->assertSame($project->id, $item->project->id);
    }

    public function test_engine_client_sends_token_handles_health_and_errors(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/health' => Http::response([
                'status'           => 'ok',
                'service'          => 'malibu-imposition-engine',
                'version'          => '0.1.0',
                'python_version'   => '3.13.15',
                'storage_ready'    => true,
                'token_configured' => true,
            ], 200),
            'http://127.0.0.1:8001/api/imposition/layout/calculate' => Http::response([
                'ok'              => true,
                'items_per_sheet' => 72,
                'elapsed_ms'      => 0.45,
            ], 200),
            'http://127.0.0.1:8001/api/imposition/presets/inspect' => Http::response([
                'ok'    => false,
                'error' => 'X-Internal-Token không hợp lệ hoặc bị thiếu.',
            ], 401),
        ]);

        $client = app(ImpositionEngineClient::class);

        $health = $client->health();
        $this->assertTrue($health['reachable']);
        $this->assertSame('ok', $health['status']);

        $layout = $client->calculateLayout(['item' => ['shape' => 'circle', 'width_mm' => 42]]);
        $this->assertSame(72, $layout['items_per_sheet']);

        Http::assertSent(static function (HttpClientRequest $req): bool {
            return $req->url() === 'http://127.0.0.1:8001/api/imposition/layout/calculate'
                && $req->hasHeader('X-Internal-Token', 'secret-imposition-token');
        });

        $this->expectException(ImpositionEngineException::class);
        $this->expectExceptionMessage('X-Internal-Token không hợp lệ');
        $client->inspectPreset(['template_pdf_path' => 'presets/x/bon.pdf']);
    }

    public function test_preset_crud_uploads_pdf_plt_auto_inspects_and_enforces_rbac(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/health' => Http::response(['status' => 'ok', 'storage_ready' => true, 'token_configured' => true], 200),
            'http://127.0.0.1:8001/api/imposition/presets/inspect' => Http::response([
                'ok'        => true,
                'width_mm'  => 330.0,
                'height_mm' => 420.0,
                'margins_mm' => [
                    'top_mm'    => 2.5,
                    'right_mm'  => 2.5,
                    'bottom_mm' => 2.5,
                    'left_mm'   => 2.5,
                ],
                'safe_box_mm' => ['x' => 2.5, 'y' => 2.5, 'width' => 325.0, 'height' => 415.0],
                'keepout_rects_mm' => [
                    ['x' => 2.5, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 318.0, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 2.5, 'y' => 408.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 318.0, 'y' => 408.0, 'width' => 9.5, 'height' => 6.0],
                ],
                'marks' => [
                    ['corner' => 'top_left', 'x_mm' => 9.0, 'y_mm' => 9.0, 'diameter_mm' => 5.0],
                    ['corner' => 'top_right', 'x_mm' => 321.0, 'y_mm' => 9.0, 'diameter_mm' => 5.0],
                    ['corner' => 'bottom_left', 'x_mm' => 9.0, 'y_mm' => 411.0, 'diameter_mm' => 5.0],
                    ['corner' => 'bottom_right', 'x_mm' => 321.0, 'y_mm' => 411.0, 'diameter_mm' => 5.0],
                ],
                'plt_profile' => [
                    'units_per_mm'    => 40.0,
                    'header_raw'      => 'PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;',
                    'footer_raw'      => 'PU;!PG;',
                    'sheet_width_mm'  => 330.0,
                    'sheet_height_mm' => 420.0,
                ],
                'cut_layer_config' => [
                    'layer_name'          => 'Cut Layer',
                    'stroke_width_pt'     => 0.283,
                    'requires_spot_color' => false,
                ],
                'clean_pdf_path' => 'presets/kh_33x42/bon-clean.pdf',
                'warnings'       => [],
            ], 200),
        ]);

        $viewer = $this->admin(['imposition.view']);
        $manager = $this->admin(['imposition.view', 'imposition.manage_presets']);

        // Viewer không có quyền manage_presets → 403
        $this->withHeaders($this->authHeaders($viewer))
            ->postJson('/api/v1/admin/imposition/presets', ['name' => 'Khổ test', 'width_mm' => 330, 'height_mm' => 420])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        // Manager tải lên cặp file PDF bon + PLT mẫu → tự động đọc thông số từ Engine
        $pdfFile = UploadedFile::fake()->createWithContent('bon-33x42.pdf', "%PDF-1.5\n%%EOF\n");
        $pltFile = UploadedFile::fake()->createWithContent('cut.plt', 'PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;PU;!PG;');

        $createRes = $this->withHeaders($this->authHeaders($manager))
            ->post('/api/v1/admin/imposition/presets', [
                'name'         => 'Khổ 33x42 Xưởng',
                'code'         => 'kh_33x42',
                'template_pdf' => $pdfFile,
                'template_plt' => $pltFile,
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.preset.code', 'kh_33x42')
            ->assertJsonPath('data.preset.width_mm', 330)
            ->assertJsonPath('data.preset.height_mm', 420)
            ->assertJsonPath('data.preset.safe_box_json.width', 325)
            ->assertJsonCount(4, 'data.preset.safe_box_json.keepout_rects')
            ->assertJsonPath('data.preset.template_pdf_path', 'presets/kh_33x42/bon-clean.pdf')
            ->assertJsonPath('data.preset.is_default', true);

        $presetId = (int) $createRes->json('data.preset.id');

        // Tạo thêm khổ 33x48 và đổi mặc định
        $secondRes = $this->withHeaders($this->authHeaders($manager))
            ->postJson('/api/v1/admin/imposition/presets', [
                'name'      => 'Khổ 33x48 A3 Dài',
                'code'      => 'kh_33x48',
                'width_mm'  => 330,
                'height_mm' => 480,
            ])
            ->assertStatus(201);

        $secondId = (int) $secondRes->json('data.preset.id');

        $this->withHeaders($this->authHeaders($manager))
            ->postJson("/api/v1/admin/imposition/presets/{$secondId}/set-default")
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse(ImpositionSheetPreset::query()->findOrFail($presetId)->is_default);

        // Chặn xóa khi đã có phiên bình tham chiếu
        ImpositionProject::query()->create([
            'code'            => 'IMP-LOCK-01',
            'title'           => 'Phiên khóa preset',
            'sheet_preset_id' => $presetId,
            'shape'           => 'circle',
            'width_mm'        => 50,
            'height_mm'       => 50,
        ]);

        $this->withHeaders($this->authHeaders($manager))
            ->deleteJson("/api/v1/admin/imposition/presets/{$presetId}")
            ->assertStatus(422);

        // Xóa preset chưa dùng thành công
        $this->withHeaders($this->authHeaders($manager))
            ->deleteJson("/api/v1/admin/imposition/presets/{$secondId}")
            ->assertOk();

        // Engine health endpoint
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->authHeaders($viewer))
            ->getJson('/api/v1/admin/imposition/engine-health')
            ->assertOk()
            ->assertJsonPath('data.reachable', true);
    }
}
