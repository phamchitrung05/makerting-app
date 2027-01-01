<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Modules\Identity\Models\User;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\VisualStyle\Adapters\VisualStylePinterestSyncTaskCenterAdapter;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Jobs\SyncPinterestBoardPinsJob;
use Modules\VisualStyle\Models\VisualPinterestBoard;
use Modules\VisualStyle\Models\VisualPinterestConnection;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Ingredients\PinterestBoardSyncService;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Modules\Settings\Settings\GeneralSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử Giai đoạn 3 (PLAN-VISUAL-STYLE-INGREDIENTS):
 * - Task 3.1: Pinterest API v5 OAuth2 (`authorize-url`, `callback`, CSRF/replay
 *   protection, mã hóa token DB, tự động refresh token, đọc Secret Board).
 * - Task 3.2: Ánh xạ Board → Ngăn Chất liệu, đồng bộ Pin qua `SyncPinterestBoardPinsJob`
 *   + `VisualStylePinterestSyncTaskCenterAdapter` ở chế độ **0đ LLM** (chống kéo trùng).
 * - Task 3.3: Toàn bộ REST API `VisualIngredientController` & `VisualPinterestController`
 *   kèm phân quyền, lọc 5 ngăn, dán lô ảnh `Ctrl+V` và tìm ảnh tương tự Lens trên Pin.
 * =====================================================================
 */
class VisualStyleIngredientsPhase3ApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $permissions
     * @return array<string, string>
     */
    private function authHeaders(array $permissions = ['visual.style.view', 'visual.style.create', 'visual.style.manage']): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => 'Visual Phase 3 Admin',
            'email'    => 'visual-p3-' . uniqid('', true) . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach (['visual.style.view', 'visual.style.create', 'visual.style.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
        foreach ($permissions as $granted) {
            $user->givePermissionTo($granted);
        }

        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    private function createPngBytes(int $r = 240, int $g = 230, int $b = 210): string
    {
        $im = imagecreatetruecolor(20, 20);
        $bg = imagecolorallocate($im, $r, $g, $b);
        imagefilledrectangle($im, 0, 0, 19, 19, $bg);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public function test_pinterest_oauth_v5_flow_encrypts_tokens_discovers_secret_boards_and_blocks_replay(): void
    {
        config([
            'visualstyle.pinterest.app_id'     => 'pin-app-123',
            'visualstyle.pinterest.app_secret' => 'pin-secret-xyz',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.pinterest.com/v5/oauth/token' => Http::response([
                'access_token'             => 'pina_live_secret_access_token_111',
                'refresh_token'            => 'pinr_live_secret_refresh_token_222',
                'token_type'               => 'bearer',
                'expires_in'               => 2592000,
                'refresh_token_expires_in' => 31536000,
                'scope'                    => 'user_accounts:read boards:read boards:read_secret pins:read pins:read_secret',
            ], 200),
            'api.pinterest.com/v5/user_account' => Http::response([
                'id'            => 'pin_user_8899',
                'username'      => 'malibuprint_design',
                'business_name' => 'Malibu Print Studio',
                'profile_image' => 'https://i.pinimg.com/avatars/malibu.jpg',
            ], 200),
            'api.pinterest.com/v5/boards*' => Http::response([
                'items' => [
                    [
                        'id'          => 'board_typo_01',
                        'name'        => 'Mẫu Typo & Font chữ đẹp',
                        'description' => 'Sưu tầm kiểu chữ cho tem nhãn',
                        'privacy'     => 'PUBLIC',
                        'pin_count'   => 48,
                        'media'       => ['image_cover_url' => 'https://i.pinimg.com/covers/typo.jpg'],
                    ],
                    [
                        'id'          => 'board_secret_02',
                        'name'        => 'Hoa lá dễ thương nội bộ',
                        'description' => 'Board bí mật của xưởng',
                        'privacy'     => 'SECRET',
                        'pin_count'   => 92,
                        'media'       => ['pin_thumbnail_urls' => ['https://i.pinimg.com/covers/floral.jpg']],
                    ],
                ],
                'bookmark' => null,
            ], 200),
        ]);

        $headers = $this->authHeaders();

        // 1. Lấy URL ủy quyền OAuth2
        $authRes = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/pinterest/authorize-url')
            ->assertOk();

        $authorizeUrl = (string) $authRes->json('data.authorize_url');
        $state = (string) $authRes->json('data.state');
        $this->assertStringContainsString('client_id=pin-app-123', $authorizeUrl);
        $this->assertStringContainsString('boards%3Aread_secret', $authorizeUrl);
        $this->assertNotEmpty($state);

        // 2. Callback giả mạo state -> bị chặn 422 CSRF
        $this->getJson('/api/v1/admin/visual-style/pinterest/callback?code=valid_code&state=forged.badhmac&format=json')
            ->assertStatus(422);

        // 3. Callback hợp lệ -> kết nối thành công + đồng bộ cả PUBLIC & SECRET Board
        $cbRes = $this->get('/api/v1/admin/visual-style/pinterest/callback?code=valid_oauth_code&state=' . urlencode($state));
        $cbRes->assertRedirect();
        $this->assertStringContainsString('pinterest_connected=1', (string) $cbRes->headers->get('Location'));

        // 4. Replay lại chính state vừa dùng -> bị chặn 422 (one-time state)
        $this->getJson('/api/v1/admin/visual-style/pinterest/callback?code=valid_oauth_code&state=' . urlencode($state) . '&format=json')
            ->assertStatus(422);

        // 5. Kiểm tra token trong DB đã được mã hóa (KHÔNG lưu plaintext) và không lộ trên API status
        $rawRow = DB::table('visual_pinterest_connections')->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame('pina_live_secret_access_token_111', $rawRow->access_token_encrypted);
        $this->assertNotSame('pinr_live_secret_refresh_token_222', $rawRow->refresh_token_encrypted);

        $statusRes = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/pinterest/status')
            ->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.connection.username', 'malibuprint_design')
            ->assertJsonPath('data.boards_count', 2);

        $this->assertArrayNotHasKey('access_token_encrypted', $statusRes->json('data.connection'));

        // 6. Kiểm tra tự đoán ngăn chất liệu theo tên Board
        $boardsRes = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/pinterest/boards')
            ->assertOk();
        $boardsByExt = collect($boardsRes->json('data.items'))->keyBy('external_board_id');

        $this->assertSame(VisualIngredientCategory::Typography->value, $boardsByExt['board_typo_01']['mapped_category']);
        $this->assertSame(VisualReferenceRole::TypographyOnly->value, $boardsByExt['board_typo_01']['default_role']);
        $this->assertSame('SECRET', $boardsByExt['board_secret_02']['privacy']);
        $this->assertSame(VisualIngredientCategory::DecorationMotif->value, $boardsByExt['board_secret_02']['mapped_category']);
    }

    public function test_pinterest_token_auto_refresh_live_pin_browse_lens_search_and_zero_llm_board_sync_job(): void
    {
        Storage::fake('public');
        config([
            'visualstyle.pinterest.app_id'     => 'pin-app-123',
            'visualstyle.pinterest.app_secret' => 'pin-secret-xyz',
            'coreai.web_search.serper.api_key' => 'serper-test-key',
        ]);

        // TaskCenter adapter phải được đăng ký sẵn
        /** @var TaskRunAdapterRegistry $adapterRegistry */
        $adapterRegistry = app(TaskRunAdapterRegistry::class);
        $this->assertTrue($adapterRegistry->has(
            VisualStylePinterestSyncTaskCenterAdapter::MODULE,
            VisualStylePinterestSyncTaskCenterAdapter::TASK_TYPE,
        ));

        // Tạo kết nối có access_token ĐÃ SẮP HẾT HẠN để kiểm chứng tự động refresh_token
        $conn = VisualPinterestConnection::query()->create([
            'pinterest_user_id'       => 'pin_user_8899',
            'username'                => 'malibuprint_design',
            'account_name'            => 'Malibu Print',
            'access_token_encrypted'  => 'expired_token_old',
            'refresh_token_encrypted' => 'valid_refresh_token_999',
            'token_expires_at'        => now()->subMinutes(10),
            'status'                  => VisualPinterestConnection::STATUS_ACTIVE,
        ]);

        $board = VisualPinterestBoard::query()->create([
            'connection_id'     => $conn->id,
            'external_board_id' => 'board_typo_01',
            'name'              => 'Typo Vintage',
            'privacy'           => 'SECRET',
            'pin_count'         => 2,
            'mapped_category'   => VisualIngredientCategory::DecorationMotif->value,
            'default_role'      => VisualReferenceRole::DecorationOnly->value,
        ]);

        $pinPng1 = $this->createPngBytes(250, 240, 220);
        $pinPng2 = $this->createPngBytes(30, 60, 45);

        Http::preventStrayRequests();
        Http::fake([
            'api.pinterest.com/v5/oauth/token' => Http::response([
                'access_token' => 'refreshed_access_token_fresh',
                'expires_in'   => 3600,
            ], 200),
            'api.pinterest.com/v5/boards/board_typo_01/pins*' => Http::response([
                'items' => [
                    [
                        'id'    => '555000111',
                        'title' => 'Retro Serif Label Typography',
                        'media' => [
                            'images' => [
                                'originals' => ['url' => 'https://i.pinimg.com/originals/11/pin1.png', 'width' => 1200, 'height' => 1600],
                                '400x300'   => ['url' => 'https://i.pinimg.com/400x300/11/pin1.jpg'],
                            ],
                        ],
                    ],
                    [
                        'id'          => '555000222',
                        'description' => 'Handwritten Script Vietnamese Packaging',
                        'media'       => [
                            'images' => [
                                '1200x' => ['url' => 'https://i.pinimg.com/1200x/22/pin2.png', 'width' => 1200, 'height' => 1200],
                            ],
                        ],
                    ],
                ],
                'bookmark' => null,
            ], 200),
            'google.serper.dev/lens' => Http::response([
                'credits'        => 1,
                'visual_matches' => [
                    [
                        'title'  => 'Similar Vintage Serif Packaging Type',
                        'image'  => 'https://i.pinimg.com/originals/99/similar.png',
                        'link'   => 'https://www.pinterest.com/pin/777888999/',
                        'source' => 'Pinterest',
                    ],
                ],
            ], 200),
            'i.pinimg.com/originals/11/pin1.png' => Http::response($pinPng1, 200, ['Content-Type' => 'image/png']),
            'i.pinimg.com/1200x/22/pin2.png'     => Http::response($pinPng2, 200, ['Content-Type' => 'image/png']),
        ]);

        $pythonMock = Mockery::mock(VisualStylePythonClient::class);
        $pythonMock->shouldReceive('analyzeImageBase64')
            ->twice()
            ->andReturn(
                ['sha256' => hash('sha256', $pinPng1), 'phash' => '1111aaaa2222bbbb', 'dhash' => '3333cccc4444dddd', 'palette' => []],
                ['sha256' => hash('sha256', $pinPng2), 'phash' => '5555eeee6666ffff', 'dhash' => '7777000088889999', 'palette' => []],
            );
        $this->app->instance(VisualStylePythonClient::class, $pythonMock);

        // Chốt chặn: Tuyệt đối KHÔNG gọi LLM khi đồng bộ Pin từ Pinterest!
        $analyzerSpy = Mockery::mock(VisualStyleAnalyzerService::class);
        $analyzerSpy->shouldNotReceive('analyzeReferenceV2');
        $analyzerSpy->shouldNotReceive('analyzeMediaV2');
        $this->app->instance(VisualStyleAnalyzerService::class, $analyzerSpy);

        $headers = $this->authHeaders();

        // 1. Đổi ánh xạ Board sang ngăn `typography`
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admin/visual-style/pinterest/boards/{$board->id}", [
                'mapped_category' => VisualIngredientCategory::Typography->value,
                'auto_sync'       => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.board.mapped_category', 'typography')
            ->assertJsonPath('data.board.default_role', 'typography_only')
            ->assertJsonPath('data.board.auto_sync', true);

        // 2. Duyệt trực tiếp Pin trong Board (tự refresh token ngầm + trả link Mở Pin gốc)
        $pinsRes = $this->withHeaders($headers)
            ->getJson("/api/v1/admin/visual-style/pinterest/boards/{$board->id}/pins")
            ->assertOk();

        $this->assertSame('refreshed_access_token_fresh', $conn->fresh()->access_token_encrypted);
        $pins = $pinsRes->json('data.items');
        $this->assertCount(2, $pins);
        $this->assertSame('https://www.pinterest.com/pin/555000111/', $pins[0]['pin_url']);
        $this->assertFalse($pins[0]['already_saved']);

        // 3. Bấm "✨ Tìm ảnh tương tự" trực tiếp trên URL ảnh của tấm Pin chưa lưu
        $this->withHeaders($headers)
            ->postJson('/api/v1/admin/visual-style/ingredients/discover/similar', [
                'image_url'           => $pins[0]['image_url'],
                'query_hint'          => 'retro serif typography',
                'ingredient_category' => 'typography',
            ])
            ->assertOk()
            ->assertJsonPath('data.mode', 'visual_lens')
            ->assertJsonPath('data.items.0.external_source_id', 'pinterest:777888999');

        // 4. Kích hoạt đồng bộ Board qua Queue + chạy thực thi Job để kiểm chứng TaskCenter & 0đ LLM
        Queue::fake();
        $syncApiRes = $this->withHeaders($headers)
            ->postJson("/api/v1/admin/visual-style/pinterest/boards/{$board->id}/sync", ['max_pins' => 50])
            ->assertStatus(202);

        $taskRunId = (string) $syncApiRes->json('data.task_run_id');
        $this->assertNotEmpty($taskRunId);
        Queue::assertPushed(SyncPinterestBoardPinsJob::class);

        $job = new SyncPinterestBoardPinsJob($board->id, $taskRunId, 50, null);
        $job->handle(app(PinterestBoardSyncService::class), app(TaskTrackerContract::class));

        $taskRun = SystemTaskRun::query()->findOrFail($taskRunId);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $taskRun->status);
        $this->assertSame(100, $taskRun->progress);
        $this->assertSame(2, $taskRun->meta_json['imported_count']);

        $adapterSteps = (new VisualStylePinterestSyncTaskCenterAdapter())->steps($taskRun);
        $this->assertStringContainsString('Đã lưu mới 2 Pin', $adapterSteps[3]['subtitle']);

        // 5. Đồng bộ lại lần 2 -> bỏ qua 100% 2 Pin đã có `external_source_id`, không tải lại!
        $secondSummary = app(PinterestBoardSyncService::class)->syncBoardPins($board->fresh(), null, 50, null);
        $this->assertSame(0, $secondSummary['imported_count']);
        $this->assertSame(2, $secondSummary['skipped_duplicate_count']);

        // 6. Kiểm tra API danh sách 5 ngăn Kho Chất liệu
        $hubRes = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/visual-style/ingredients?ingredient_category=typography')
            ->assertOk()
            ->assertJsonPath('data.category_counts.typography', 2)
            ->assertJsonPath('data.category_counts.all', 2);

        $this->assertCount(2, $hubRes->json('data.items'));
        $this->assertFalse($hubRes->json('data.items.0.allow_image_gen_ref'));
    }

    public function test_ingredient_batch_paste_update_batch_analyze_and_permission_guards(): void
    {
        Storage::fake('public');
        Queue::fake();

        /** @var StoreGeneratedMediaAction $storeMedia */
        $storeMedia = app(StoreGeneratedMediaAction::class);
        $asset = $storeMedia->executeContent(
            $this->createPngBytes(200, 220, 240),
            new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: 'Clipboard Paste Layout',
                folder: 'clipboard-tests',
                dedupe: false,
            ),
        );

        $pythonMock = Mockery::mock(VisualStylePythonClient::class);
        $pythonMock->shouldReceive('analyzeImageBase64')->once()->andReturn([
            'sha256' => hash('sha256', 'clipboard-1'),
            'phash'  => 'aaaa1111bbbb2222',
            'dhash'  => 'cccc3333dddd4444',
        ]);
        $this->app->instance(VisualStylePythonClient::class, $pythonMock);

        // User chỉ có quyền view -> không được nạp lô chất liệu hay lấy URL kết nối OAuth (403)
        $viewOnlyHeaders = $this->authHeaders(['visual.style.view']);
        $this->withHeaders($viewOnlyHeaders)
            ->postJson('/api/v1/admin/visual-style/ingredients/batch', [
                'media_asset_ids'     => [$asset->id],
                'ingredient_category' => 'layout_frame',
            ])
            ->assertStatus(403);
        $this->withHeaders($viewOnlyHeaders)
            ->getJson('/api/v1/admin/visual-style/pinterest/authorize-url')
            ->assertStatus(403);

        // Admin đầy đủ quyền -> dán lô Ctrl+V 0đ LLM, đổi ngăn/tiêu đề và xếp hàng giải mã DNA theo yêu cầu
        auth()->forgetGuards();
        $adminHeaders = $this->authHeaders();
        $batchRes = $this->withHeaders($adminHeaders)
            ->postJson('/api/v1/admin/visual-style/ingredients/batch', [
                'media_asset_ids'     => [$asset->id],
                'ingredient_category' => 'layout_frame',
                'title_prefix'        => 'Khung viền huy hiệu tròn',
                'tags'                => ['badge', 'tròn'],
            ])
            ->assertStatus(201);

        $refId = (int) $batchRes->json('data.items.0.id');
        $this->assertSame('layout_frame', $batchRes->json('data.items.0.ingredient_category'));
        $this->assertSame('layout_only', $batchRes->json('data.items.0.default_role'));

        $this->withHeaders($adminHeaders)
            ->patchJson("/api/v1/admin/visual-style/ingredients/{$refId}", [
                'title' => 'Khung huy hiệu viền đôi vintage',
                'tags'  => ['badge', 'vintage'],
            ])
            ->assertOk()
            ->assertJsonPath('data.reference.title', 'Khung huy hiệu viền đôi vintage');

        $this->withHeaders($adminHeaders)
            ->postJson('/api/v1/admin/visual-style/ingredients/batch-analyze', [
                'reference_ids' => [$refId],
                'design_type'   => 'print_label',
            ])
            ->assertStatus(202)
            ->assertJsonCount(1, 'data.tasks');

        Queue::assertPushed(
            AnalyzeVisualReferenceJob::class,
            static fn (AnalyzeVisualReferenceJob $job): bool => $job->visualReferenceId === $refId,
        );
    }

    /** CHỨC NĂNG: Pinterest trả về đúng địa chỉ quản trị đã đổi tên. */
    public function test_pinterest_callback_returns_to_renamed_admin_path(): void
    {
        $settings = app(GeneralSettings::class);
        $settings->admin_path = 'quan-ly';
        $settings->save();

        $location = (string) $this->get('/api/v1/admin/visual-style/pinterest/callback?error=denied')->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/quan-ly/visual-style/ingredients?tab=pinterest&pinterest_error=denied', $location);
        $this->assertStringNotContainsString('/admin/', $location);
    }
}
