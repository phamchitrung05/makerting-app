<?php

namespace Modules\Imposition\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Contracts\SheetPricingDirectoryContract;
use Modules\Core\DTOs\SheetPriceQuoteDto;
use Modules\Identity\Models\User;
use Modules\Imposition\Adapters\ImpositionExportTaskCenterAdapter;
use Modules\Imposition\Database\Seeders\ImpositionSheetPresetSeeder;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Jobs\GenerateImpositionExportJob;
use Modules\Imposition\Models\ImpositionProject;
use Modules\Imposition\Models\ImpositionSheetPreset;
use Modules\Imposition\Services\ImpositionExportService;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature Test cho toàn bộ luồng Task I7 của module
 * Imposition: CRUD dự án, phân tích & tách nền mẫu tem, preview bố cục,
 * liên kết đơn hàng, xuất PDF/PLT/SVG qua Queue TaskCenter, RBAC tải
 * xuống và lệnh dọn file tạm `imposition:cleanup-temp`.
 * =====================================================================
 */
class ImpositionProjectAndExportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempStorageRoot = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempStorageRoot = storage_path('framework/testing/imposition_i7_' . uniqid('', true));
        File::ensureDirectoryExists($this->tempStorageRoot);
        config()->set('imposition.storage.root', $this->tempStorageRoot);
        config()->set('core.python_engine.url', 'http://127.0.0.1:8001');
        config()->set('core.python_engine.token', 'secret-imposition-token');

        (new ImpositionSheetPresetSeeder())->run();
    }

    protected function tearDown(): void
    {
        if ($this->tempStorageRoot !== '' && File::isDirectory($this->tempStorageRoot)) {
            File::deleteDirectory($this->tempStorageRoot);
        }

        parent::tearDown();
    }

    /** @param list<string> $perms */
    private function makeUser(array $perms): User
    {
        static $seq = 0;
        $seq++;

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::query()->create([
            'name'     => "Imposition I7 User {$seq}",
            'email'    => "imposition-i7-{$seq}@example.test",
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

    private function writeTinyPng(string $relativePath): void
    {
        $abs = $this->tempStorageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        File::ensureDirectoryExists(dirname($abs));
        // PNG 1x1 pixel hợp lệ (68 bytes)
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        File::put($abs, $png);
    }

    public function test_task_center_adapter_is_registered(): void
    {
        /** @var TaskRunAdapterRegistry $registry */
        $registry = app(TaskRunAdapterRegistry::class);

        $this->assertTrue($registry->has(
            ImpositionExportTaskCenterAdapter::MODULE,
            ImpositionExportTaskCenterAdapter::TASK_TYPE,
        ));

        $adapter = $registry->resolve(
            ImpositionExportTaskCenterAdapter::MODULE,
            ImpositionExportTaskCenterAdapter::TASK_TYPE,
        );
        $this->assertNotNull($adapter);
        $this->assertStringContainsString('IMP-010126-001', $adapter->formatTitle([
            'project_code'  => 'IMP-010126-001',
            'project_title' => 'Tem Trà Sữa',
        ]));
    }

    public function test_project_crud_item_analyze_reanalyze_preview_and_link_order(): void
    {
        $user = $this->makeUser(['imposition.view', 'imposition.create', 'imposition.export']);
        $headers = $this->authHeaders($user);

        // Giả lập bảng giá DC-A3 qua Contract 1 chiều
        $this->app->instance(SheetPricingDirectoryContract::class, new class implements SheetPricingDirectoryContract
        {
            public function resolveSheetPrice(string $material, int $totalSheets, ?string $sheetCode = null): SheetPriceQuoteDto
            {
                return new SheetPriceQuoteDto(
                    found: true,
                    productId: 10,
                    productVariantId: 101,
                    productName: 'In Decal A3 (Bế Demi)',
                    variantName: 'Decal Nhựa sữa',
                    sku: 'DC-A3-NHUA',
                    materialKey: 'NHUA',
                    unit: 'tờ',
                    totalSheets: $totalSheets,
                    unitPrice: 12000.0,
                    subtotal: $totalSheets * 12000.0,
                    matchedTier: ['min_qty' => 6, 'max_qty' => 10, 'price' => 12000.0, 'is_overflow_fallback' => false],
                );
            }

            public function listAvailableMaterials(): array
            {
                return [[
                    'product_id'         => 10,
                    'product_variant_id' => 101,
                    'sku'                => 'DC-A3-NHUA',
                    'name'               => 'Decal Nhựa sữa',
                    'base_price'         => 15000.0,
                    'unit'               => 'tờ',
                ]];
            }
        });

        // 1. Tạo dự án mới
        $createRes = $this->withHeaders($headers)->postJson('/api/v1/admin/imposition/projects', [
            'title'    => 'Tem Bánh Bò 2 Mẫu',
            'shape'    => 'circle',
            'width_mm' => 42.0,
            'bleed_mm' => 1.5,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.title', 'Tem Bánh Bò 2 Mẫu')
            ->assertJsonPath('data.shape', 'circle')
            ->assertJsonPath('data.width_mm', 42)
            ->assertJsonPath('data.height_mm', 42)
            ->assertJsonPath('data.status', 'draft');

        $projectId = (int) $createRes->json('data.id');
        $projectCode = (string) $createRes->json('data.code');
        $this->assertMatchesRegularExpression('/^IMP-\d{6}-\d{3}$/', $projectCode);

        // 2. Fake Python Engine `/items/analyze` và `/layout/calculate`
        Http::fake([
            'http://127.0.0.1:8001/api/imposition/items/analyze' => function (HttpClientRequest $request) {
                $body = $request->data();
                $procRel = (string) $body['output_processed_path'];
                $bleedRel = $body['output_bleed_path'] ?? null;
                $this->writeTinyPng($procRel);
                if (is_string($bleedRel) && $bleedRel !== '') {
                    $this->writeTinyPng($bleedRel);
                }

                return Http::response([
                    'trim_width_px'      => 1200,
                    'trim_height_px'     => 1200,
                    'artwork_width_mm'   => 42.0,
                    'artwork_height_mm'  => 42.0,
                    'cut_width_mm'       => 42.0,
                    'cut_height_mm'      => 42.0,
                    'effective_dpi'      => 725.7,
                    'dpi_status'         => 'good',
                    'dpi_warning'        => null,
                    'detected_shape'     => 'circle',
                    'processed_path'     => $procRel,
                    'print_bleed_path'   => $bleedRel,
                    'bleed_pad_mm'       => 1.5,
                    'contour_svg_path'   => 'M 21 0 C 32.6 0 42 9.4 42 21 Z',
                    'contour_viewbox_mm' => ['width' => 42.0, 'height' => 42.0],
                    'bezier_paths'       => [[
                        'closed'   => true,
                        'start'    => [21.0, 0.0],
                        'segments' => [[[32.6, 0.0], [42.0, 9.4], [42.0, 21.0]]],
                    ]],
                    'anchor_count'       => 4,
                ], 200);
            },
            'http://127.0.0.1:8001/api/imposition/layout/calculate' => Http::response([
                'items_per_sheet'   => 72,
                'strategy'          => 'honeycomb_h',
                'efficiency_pct'    => 68.4,
                'effective_item_mm' => ['width' => 42.0, 'height' => 42.0],
                'placements'        => [
                    ['index' => 0, 'x' => 18.0, 'y' => 14.0, 'rotation' => 0, 'width_mm' => 42.0, 'height_mm' => 42.0],
                    ['index' => 1, 'x' => 62.0, 'y' => 14.0, 'rotation' => 0, 'width_mm' => 42.0, 'height_mm' => 42.0],
                ],
                'plan'              => [
                    'policy'       => 'separate_sheets',
                    'total_sheets' => 8,
                    'total_copies' => 576,
                    'surplus'      => 76,
                    'breakdown'    => [
                        ['label' => 'Mẫu A', 'requested' => 200, 'sheets' => 3, 'produced' => 216, 'surplus' => 16],
                        ['label' => 'Mẫu B', 'requested' => 300, 'sheets' => 5, 'produced' => 360, 'surplus' => 60],
                    ],
                ],
            ], 200),
        ]);

        // 3. Upload & phân tích Mẫu A và Mẫu B
        $uploadA = UploadedFile::fake()->image('mau-a.png', 200, 200);
        $analyzeA = $this->withHeaders($headers)->post("/api/v1/admin/imposition/projects/{$projectId}/items/analyze", [
            'image'           => $uploadA,
            'label'           => 'Mẫu A',
            'quantity'        => 200,
            'bg_removal_mode' => 'flood_fill',
            'bg_tolerance'    => 15,
        ]);
        $analyzeA->assertStatus(200)
            ->assertJsonPath('data.item.label', 'Mẫu A')
            ->assertJsonPath('data.item.quantity', 200)
            ->assertJsonPath('data.item.dpi_status', 'good')
            ->assertJsonPath('data.item.has_bleed_image', true)
            ->assertJsonPath('data.project.status', 'analyzed');

        $itemAId = (int) $analyzeA->json('data.item.id');

        // Re-analyze Mẫu A với tolerance mới không cần upload lại ảnh
        $reanalyzeA = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$projectId}/items/analyze", [
            'item_id'            => $itemAId,
            'bg_tolerance'       => 28,
            'remove_inner_holes' => true,
        ]);
        $reanalyzeA->assertStatus(200)
            ->assertJsonPath('data.item.id', $itemAId)
            ->assertJsonPath('data.item.bg_tolerance', 28)
            ->assertJsonPath('data.item.remove_inner_holes', true);

        $uploadB = UploadedFile::fake()->image('mau-b.png', 200, 200);
        $analyzeB = $this->withHeaders($headers)->post("/api/v1/admin/imposition/projects/{$projectId}/items/analyze", [
            'image'    => $uploadB,
            'label'    => 'Mẫu B',
            'quantity' => 250,
        ]);
        $analyzeB->assertStatus(200);
        $itemBId = (int) $analyzeB->json('data.item.id');

        // Cập nhật nhanh số lượng Mẫu B -> 300
        $this->withHeaders($headers)->patchJson("/api/v1/admin/imposition/projects/{$projectId}/items/{$itemBId}", [
            'quantity' => 300,
        ])->assertStatus(200)->assertJsonPath('data.quantity', 300);

        // Stream ảnh preview đã xử lý và ảnh bleed
        $this->withHeaders($headers)
            ->get("/api/v1/admin/imposition/projects/{$projectId}/items/{$itemAId}/preview")
            ->assertStatus(200);
        $this->withHeaders($headers)
            ->get("/api/v1/admin/imposition/projects/{$projectId}/items/{$itemAId}/preview?variant=bleed")
            ->assertStatus(200);

        // 4. Preview layout + tạm tính giá DC-A3
        $previewRes = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$projectId}/preview-layout", [
            'material' => 'NHUA',
        ]);
        $previewRes->assertStatus(200)
            ->assertJsonPath('data.layout.items_per_sheet', 72)
            ->assertJsonPath('data.layout.plan.total_sheets', 8)
            ->assertJsonPath('data.pricing.found', true)
            ->assertJsonPath('data.pricing.subtotal', 96000)
            ->assertJsonPath('data.project.status', 'layout_ready');

        Http::assertSent(static function (HttpClientRequest $req): bool {
            if (! str_ends_with($req->url(), '/api/imposition/layout/calculate')) {
                return false;
            }
            $data = $req->data();

            return ($data['include_placements'] ?? false) === true
                && count($data['items'] ?? []) === 2;
        });

        // 5. Liên kết đơn hàng & lọc danh sách
        $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$projectId}/link-order", [
            'order_id' => 99,
        ])->assertStatus(200)->assertJsonPath('data.order_id', 99);

        $this->withHeaders($headers)->getJson('/api/v1/admin/imposition/projects?order_id=99&search=IMP-')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.items_count', 2);
    }

    public function test_export_dispatches_job_tracks_task_center_and_downloads_with_rbac(): void
    {
        $exporter = $this->makeUser(['imposition.view', 'imposition.create', 'imposition.export']);
        $viewer = $this->makeUser(['imposition.view']);

        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();
        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-251226-009',
            'title'           => 'Tem Xuất Xưởng',
            'sheet_preset_id' => $preset->id,
            'shape'           => 'circle',
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'status'          => ImpositionProjectStatus::LayoutReady->value,
        ]);

        // 1. Viewer không có quyền `imposition.export` -> 403
        $this->withHeaders($this->authHeaders($viewer))
            ->postJson("/api/v1/admin/imposition/projects/{$project->id}/export")
            ->assertStatus(403);

        // 2. User có quyền `imposition.export` -> 202 + đẩy Job + tạo TaskCenter run
        $this->app['auth']->forgetGuards();
        Queue::fake();

        $exportRes = $this->withHeaders($this->authHeaders($exporter))
            ->postJson("/api/v1/admin/imposition/projects/{$project->id}/export");

        $exportRes->assertStatus(202)
            ->assertJsonPath('data.project.status', 'exporting');

        $taskRunId = (string) $exportRes->json('data.task_run_id');
        $this->assertNotSame('', $taskRunId);

        Queue::assertPushed(GenerateImpositionExportJob::class, static function (GenerateImpositionExportJob $job) use ($project, $taskRunId): bool {
            return $job->projectId === (int) $project->id && $job->taskRunId === $taskRunId;
        });

        $taskRun = SystemTaskRun::query()->findOrFail($taskRunId);
        $this->assertSame('imposition', $taskRun->module);
        $this->assertSame('imposition.export', $taskRun->task_type);

        // 3. Chạy thực tế Job `handle()` với Http::fake sinh 3 file thật
        Http::fake([
            'http://127.0.0.1:8001/api/imposition/layout/calculate' => Http::response([
                'items_per_sheet' => 72,
                'strategy'        => 'honeycomb_h',
                'placements'      => [
                    ['index' => 0, 'x' => 18.0, 'y' => 14.0, 'rotation' => 0, 'width_mm' => 42.0, 'height_mm' => 42.0],
                ],
                'plan'            => ['policy' => 'separate_sheets', 'total_sheets' => 1],
            ], 200),
            'http://127.0.0.1:8001/api/imposition/exports/generate' => function (HttpClientRequest $req) {
                $d = $req->data();
                foreach (['output_pdf_path' => '%PDF-1.7 fake', 'output_plt_path' => 'IN;PA;SP1;PU;!PG;', 'output_svg_path' => '<svg></svg>'] as $k => $content) {
                    $abs = $this->tempStorageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $d[$k]);
                    File::ensureDirectoryExists(dirname($abs));
                    File::put($abs, $content);
                }

                return Http::response([
                    'pdf_path'        => $d['output_pdf_path'],
                    'plt_path'        => $d['output_plt_path'],
                    'svg_path'        => $d['output_svg_path'],
                    'page_count'      => 1,
                    'total_cut_paths' => 72,
                    'pdf_size_bytes'  => 13,
                ], 200);
            },
        ]);

        $job = new GenerateImpositionExportJob((int) $project->id, $taskRunId);
        $job->handle(app(ImpositionExportService::class));

        $project->refresh();
        $this->assertSame(ImpositionProjectStatus::Exported, $project->status);
        $this->assertSame('exports/IMP-251226-009/IMP-251226-009.pdf', $project->export_pdf_path);

        $taskRun->refresh();
        $this->assertSame('completed', $taskRun->status);
        $this->assertSame(100, (int) $taskRun->progress);

        // 4. Tải PDF / PLT / SVG với đúng quyền + kiểm thử Signed Download URL cho trình duyệt native
        $this->withHeaders($this->authHeaders($exporter))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/pdf")
            ->assertStatus(200)
            ->assertHeader('content-type', 'application/pdf');

        $ticketRes = $this->withHeaders($this->authHeaders($exporter))
            ->postJson("/api/v1/admin/imposition/projects/{$project->id}/download-link/pdf");
        $ticketRes->assertStatus(200)
            ->assertJsonPath('data.filename', 'IMP-251226-009.pdf');
        $signedUrl = (string) $ticketRes->json('data.url');
        $this->assertStringStartsWith('/api/v1/admin/imposition/signed-download/', $signedUrl);

        // Không cần Bearer token vẫn tải được bằng chữ ký HMAC hợp lệ, nhưng sửa chữ ký là 403 ngay
        $this->app['auth']->forgetGuards();
        $this->get($signedUrl)
            ->assertStatus(200)
            ->assertHeader('content-type', 'application/pdf');
        $this->get($signedUrl . 'tampered')
            ->assertStatus(403);

        $this->withHeaders($this->authHeaders($exporter))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/plt")
            ->assertStatus(200);

        $this->withHeaders($this->authHeaders($exporter))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/svg")
            ->assertStatus(200);

        // Viewer không có `imposition.export` -> 403 cả tải trực tiếp lẫn xin signed link
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->authHeaders($viewer))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/pdf")
            ->assertStatus(403);
        $this->withHeaders($this->authHeaders($viewer))
            ->postJson("/api/v1/admin/imposition/projects/{$project->id}/download-link/pdf")
            ->assertStatus(403);
    }

    public function test_export_failure_marks_project_and_task_center_failed(): void
    {
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();
        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-251226-010',
            'title'           => 'Tem Lỗi Engine',
            'sheet_preset_id' => $preset->id,
            'shape'           => 'circle',
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'status'          => ImpositionProjectStatus::LayoutReady->value,
        ]);

        Queue::fake();
        $dispatched = app(ImpositionExportService::class)->dispatchExport($project, null);
        $taskRunId = (string) $dispatched['task_run_id'];

        Http::fake([
            'http://127.0.0.1:8001/api/imposition/layout/calculate' => Http::response([
                'items_per_sheet' => 0,
                'placements'      => [],
                'plan'            => ['total_sheets' => 0],
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);

        try {
            app(ImpositionExportService::class)->executeExport((int) $project->id, $taskRunId);
        } finally {
            $project->refresh();
            $this->assertSame(ImpositionProjectStatus::Failed, $project->status);
            $this->assertNotNull($project->last_error);

            $taskRun = SystemTaskRun::query()->findOrFail($taskRunId);
            $this->assertSame('failed', $taskRun->status);
        }
    }

    public function test_cleanup_temp_command_deletes_only_stale_unlinked_projects_and_orphans(): void
    {
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $staleDraft = ImpositionProject::query()->create([
            'code'            => 'IMP-010126-001',
            'title'           => 'Nháp quá hạn',
            'sheet_preset_id' => $preset->id,
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'status'          => ImpositionProjectStatus::Draft->value,
        ]);
        ImpositionProject::query()->whereKey($staleDraft->id)->update(['updated_at' => now()->subDays(10)]);
        $this->writeTinyPng("uploads/project_{$staleDraft->id}/old.png");

        $staleFailed = ImpositionProject::query()->create([
            'code'            => 'IMP-010126-002',
            'title'           => 'Lỗi quá hạn',
            'sheet_preset_id' => $preset->id,
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'status'          => ImpositionProjectStatus::Failed->value,
        ]);
        ImpositionProject::query()->whereKey($staleFailed->id)->update(['updated_at' => now()->subDays(12)]);

        $staleLinked = ImpositionProject::query()->create([
            'code'            => 'IMP-010126-003',
            'title'           => 'Đã gắn đơn hàng',
            'order_id'        => 77,
            'sheet_preset_id' => $preset->id,
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'status'          => ImpositionProjectStatus::Draft->value,
        ]);
        ImpositionProject::query()->whereKey($staleLinked->id)->update(['updated_at' => now()->subDays(15)]);

        $recentDraft = ImpositionProject::query()->create([
            'code'            => 'IMP-241226-004',
            'title'           => 'Nháp mới tạo',
            'sheet_preset_id' => $preset->id,
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'status'          => ImpositionProjectStatus::Draft->value,
            'is_saved'        => true,
        ]);
        ImpositionProject::query()->whereKey($recentDraft->id)->update(['updated_at' => now()->subDays(2)]);

        // Thư mục mồ côi trên đĩa
        $this->writeTinyPng('uploads/project_999999/orphan.png');
        $orphanExport = $this->tempStorageRoot . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'IMP-999999-999';
        File::ensureDirectoryExists($orphanExport);
        File::put($orphanExport . DIRECTORY_SEPARATOR . 'orphan.pdf', '%PDF-1.7');

        // 1. Chạy dry-run không xóa gì
        Artisan::call('imposition:cleanup-temp', ['--days' => 7, '--dry-run' => true]);
        $this->assertSame(4, ImpositionProject::query()->count());
        $this->assertDirectoryExists($orphanExport);

        // 2. Chạy thật
        Artisan::call('imposition:cleanup-temp', ['--days' => 7]);

        $this->assertDatabaseMissing('imposition_projects', ['id' => $staleDraft->id]);
        $this->assertDatabaseMissing('imposition_projects', ['id' => $staleFailed->id]);
        $this->assertDatabaseHas('imposition_projects', ['id' => $staleLinked->id]);
        $this->assertDatabaseHas('imposition_projects', ['id' => $recentDraft->id]);

        $this->assertDirectoryDoesNotExist($this->tempStorageRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'project_' . $staleDraft->id);
        $this->assertDirectoryDoesNotExist($this->tempStorageRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'project_999999');
        $this->assertDirectoryDoesNotExist($orphanExport);
    }

    public function test_analyze_reuses_cached_mask_when_only_cutline_params_change(): void
    {
        $user = $this->makeUser(['imposition.view', 'imposition.create']);
        $headers = $this->authHeaders($user);
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-261226-088',
            'title'           => 'Tem Cache Mask',
            'sheet_preset_id' => $preset->id,
            'shape'           => 'freeform',
            'width_mm'        => 50.0,
            'height_mm'       => 50.0,
            'offset_mm'       => 1.0,
            'bleed_mm'        => 0.0,
            'status'          => ImpositionProjectStatus::Draft->value,
        ]);

        $recordedPayloads = [];
        Http::fake([
            'http://127.0.0.1:8001/api/imposition/items/analyze' => function (HttpClientRequest $req) use (&$recordedPayloads) {
                $body = $req->data();
                $recordedPayloads[] = $body;

                $usedCache = ! empty($body['cached_mask_path']) && ! empty($body['cached_processed_path']);
                $procRel = $usedCache ? (string) $body['cached_processed_path'] : (string) $body['output_processed_path'];
                $maskRel = $usedCache ? (string) $body['cached_mask_path'] : (string) $body['output_mask_path'];
                if (! $usedCache) {
                    $this->writeTinyPng($procRel);
                    $this->writeTinyPng($maskRel);
                }

                return Http::response([
                    'trim_width_px'      => 1000,
                    'trim_height_px'     => 1000,
                    'dimension_mode'     => (string) ($body['dimension_mode'] ?? 'artwork_size'),
                    'cut_mode'           => (string) ($body['cut_mode'] ?? 'single_outer'),
                    'mm_per_px'          => 0.05,
                    'artwork_width_mm'   => 50.0,
                    'artwork_height_mm'  => 50.0,
                    'cut_width_mm'       => 50.0 + 2.0 * (float) ($body['offset_mm'] ?? 0.0),
                    'cut_height_mm'      => 50.0 + 2.0 * (float) ($body['offset_mm'] ?? 0.0),
                    'effective_dpi'      => 508.0,
                    'dpi_status'         => 'good',
                    'dpi_warning'        => null,
                    'detected_shape'     => 'freeform',
                    'processed_path'     => $procRel,
                    'mask_path'          => $maskRel,
                    'used_cached_mask'   => $usedCache,
                    'print_bleed_path'   => null,
                    'bleed_pad_mm'       => 0.0,
                    'contour_svg_path'   => 'M 0 0 C 16 0 34 0 50 0 Z',
                    'contour_viewbox_mm' => ['width' => 52.0, 'height' => 52.0],
                    'bezier_paths'       => [],
                    'path_count'         => 1,
                    'outer_path_count'   => 1,
                    'hole_path_count'    => 0,
                    'anchor_count'       => 4,
                    'validation'         => [
                        'valid'                   => true,
                        'path_count'              => 1,
                        'outer_path_count'        => 1,
                        'hole_path_count'         => 0,
                        'max_hausdorff_mm'        => 0.04,
                        'bezier_fallback_applied' => false,
                        'touches_image_edge'      => false,
                        'warnings'                => [],
                        'blocking_errors'         => [],
                    ],
                ], 200);
            },
        ]);

        // 1. Lần đầu upload ảnh -> chạy tách nền thật, lưu mask_path + validation
        $first = $this->withHeaders($headers)->post("/api/v1/admin/imposition/projects/{$project->id}/items/analyze", [
            'image'           => UploadedFile::fake()->image('logo.png', 200, 200),
            'label'           => 'Logo Chính',
            'bg_removal_mode' => 'flood_fill',
            'bg_tolerance'    => 15,
            'offset_mm'       => 1.0,
        ]);

        $first->assertStatus(200)
            ->assertJsonPath('data.item.has_mask_image', true)
            ->assertJsonPath('data.item.used_cached_mask', false)
            ->assertJsonPath('data.item.validation.valid', true);

        $itemId = (int) $first->json('data.item.id');
        $this->assertArrayNotHasKey('cached_mask_path', $recordedPayloads[0]);

        // Stream ảnh mask qua preview?variant=mask
        $this->withHeaders($headers)
            ->get("/api/v1/admin/imposition/projects/{$project->id}/items/{$itemId}/preview?variant=mask")
            ->assertStatus(200);

        // 2. Chỉ đổi offset_mm / cut_mode / close_gap_mm / bezier_error_mm -> PHẢI tái dùng cached_mask_path
        $second = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$project->id}/items/analyze", [
            'item_id'         => $itemId,
            'offset_mm'       => 2.5,
            'cut_mode'        => 'split_objects',
            'close_gap_mm'    => 1.2,
            'bezier_error_mm' => 0.12,
            'dimension_mode'  => 'fit_box',
        ]);

        $second->assertStatus(200)
            ->assertJsonPath('data.item.used_cached_mask', true)
            ->assertJsonPath('data.item.cut_mode', 'split_objects')
            ->assertJsonPath('data.item.close_gap_mm', 1.2);

        $this->assertNotEmpty($recordedPayloads[1]['cached_mask_path'] ?? null);
        $this->assertNotEmpty($recordedPayloads[1]['cached_processed_path'] ?? null);

        // 3. Đổi bg_tolerance -> PHẢI chạy lại tách nền (KHÔNG gửi cached_mask_path)
        $third = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$project->id}/items/analyze", [
            'item_id'      => $itemId,
            'bg_tolerance' => 30,
        ]);

        $third->assertStatus(200)
            ->assertJsonPath('data.item.used_cached_mask', false)
            ->assertJsonPath('data.item.bg_tolerance', 30);

        $this->assertArrayNotHasKey('cached_mask_path', $recordedPayloads[2]);

        // 4. Chọn Color Picker (`bg_seed_color` + `bg_seed_point`) hoặc `ai_rembg` -> chuyển thẳng sang Engine & không dùng cache cũ
        $fourth = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$project->id}/items/analyze", [
            'item_id'         => $itemId,
            'bg_removal_mode' => 'ai_rembg',
            'bg_seed_color'   => '#00c850',
            'bg_seed_point'   => [0.1, 0.5],
        ]);

        $fourth->assertStatus(200)
            ->assertJsonPath('data.item.bg_removal_mode', 'ai_rembg')
            ->assertJsonPath('data.item.used_cached_mask', false);

        $this->assertSame('ai_rembg', $recordedPayloads[3]['bg_removal_mode'] ?? null);
        $this->assertSame('#00c850', $recordedPayloads[3]['bg_seed_color'] ?? null);
        $this->assertSame([0.1, 0.5], $recordedPayloads[3]['bg_seed_point'] ?? null);
        $this->assertArrayNotHasKey('cached_mask_path', $recordedPayloads[3]);
    }

    public function test_updating_project_shape_reanalyzes_items_with_cut_shape_using_cached_mask(): void
    {
        $user = $this->makeUser(['imposition.view', 'imposition.create']);
        $headers = $this->authHeaders($user);
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-261226-099',
            'title'           => 'Tem Đổi Hình Dạng',
            'sheet_preset_id' => $preset->id,
            'shape'           => 'freeform',
            'width_mm'        => 50.0,
            'height_mm'       => 50.0,
            'offset_mm'       => 1.0,
            'bleed_mm'        => 0.0,
            'status'          => ImpositionProjectStatus::Draft->value,
        ]);

        $recordedPayloads = [];
        Http::fake([
            'http://127.0.0.1:8001/api/imposition/items/analyze' => function (HttpClientRequest $req) use (&$recordedPayloads) {
                $body = $req->data();
                $recordedPayloads[] = $body;

                $usedCache = ! empty($body['cached_mask_path']) && ! empty($body['cached_processed_path']);
                $procRel = $usedCache ? (string) $body['cached_processed_path'] : (string) $body['output_processed_path'];
                $maskRel = $usedCache ? (string) $body['cached_mask_path'] : (string) $body['output_mask_path'];
                if (! $usedCache) {
                    $this->writeTinyPng($procRel);
                    $this->writeTinyPng($maskRel);
                }

                $cutShape = (string) ($body['cut_shape'] ?? 'freeform');
                $w = (float) ($body['width_mm'] ?? 50.0);
                $h = (float) ($body['height_mm'] ?? $w);

                return Http::response([
                    'trim_width_px'      => 1000,
                    'trim_height_px'     => 1000,
                    'dimension_mode'     => (string) ($body['dimension_mode'] ?? 'artwork_size'),
                    'cut_shape'          => $cutShape,
                    'cut_mode'           => (string) ($body['cut_mode'] ?? 'single_outer'),
                    'mm_per_px'          => 0.05,
                    'artwork_width_mm'   => $w,
                    'artwork_height_mm'  => $h,
                    'cut_width_mm'       => $w,
                    'cut_height_mm'      => $h,
                    'effective_dpi'      => 508.0,
                    'dpi_status'         => 'good',
                    'dpi_warning'        => null,
                    'detected_shape'     => 'freeform',
                    'processed_path'     => $procRel,
                    'mask_path'          => $maskRel,
                    'used_cached_mask'   => $usedCache,
                    'print_bleed_path'   => null,
                    'bleed_pad_mm'       => 0.0,
                    'contour_svg_path'   => 'M 0 0 C 16 0 34 0 50 0 Z',
                    'contour_viewbox_mm' => ['width' => $w, 'height' => $h],
                    'contour_origin_mm'  => ['x' => 0.0, 'y' => 0.0],
                    'bezier_paths'       => [],
                    'path_count'         => 1,
                    'outer_path_count'   => 1,
                    'hole_path_count'    => 0,
                    'anchor_count'       => 4,
                    'validation'         => ['valid' => true, 'warnings' => [], 'blocking_errors' => []],
                ], 200);
            },
        ]);

        // 1. Upload ban đầu khi project đang là `freeform` (Bế theo viền)
        $this->withHeaders($headers)->post("/api/v1/admin/imposition/projects/{$project->id}/items/analyze", [
            'image' => UploadedFile::fake()->image('mascot.png', 200, 200),
            'label' => 'Mascot',
        ])->assertStatus(200)->assertJsonPath('data.item.cut_shape', 'freeform');

        $this->assertSame('freeform', $recordedPayloads[0]['cut_shape'] ?? null);

        // 2. Đổi hình dạng sang `circle` (Tròn) -> tự tính lại đường bế tức thì dùng cached_mask_path
        $resCircle = $this->withHeaders($headers)->patchJson("/api/v1/admin/imposition/projects/{$project->id}", [
            'shape'    => 'circle',
            'width_mm' => 50.0,
        ]);
        $resCircle->assertStatus(200)
            ->assertJsonPath('data.shape', 'circle')
            ->assertJsonPath('data.items.0.cut_shape', 'circle');

        $this->assertSame('circle', $recordedPayloads[1]['cut_shape'] ?? null);
        $this->assertNotEmpty($recordedPayloads[1]['cached_mask_path'] ?? null);

        // 3. Đổi hình dạng sang `rectangle` (Vuông/CN 60×40mm) -> truyền cả `cut_shape=rectangle` & `height_mm=40`
        $resRect = $this->withHeaders($headers)->patchJson("/api/v1/admin/imposition/projects/{$project->id}", [
            'shape'     => 'rectangle',
            'width_mm'  => 60.0,
            'height_mm' => 40.0,
        ]);
        $resRect->assertStatus(200)
            ->assertJsonPath('data.shape', 'rectangle')
            ->assertJsonPath('data.items.0.cut_shape', 'rectangle');

        $this->assertSame('rectangle', $recordedPayloads[2]['cut_shape'] ?? null);
        $this->assertEquals(40.0, (float) ($recordedPayloads[2]['height_mm'] ?? 0));
        $this->assertNotEmpty($recordedPayloads[2]['cached_mask_path'] ?? null);
    }

    public function test_multi_item_export_generates_separate_pdf_per_item_and_signed_downloads(): void
    {
        $exporter = $this->makeUser(['imposition.view', 'imposition.create', 'imposition.export']);
        $headers = $this->authHeaders($exporter);
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-261226-105',
            'title'           => 'Tem Yogurt 2 Vị',
            'sheet_preset_id' => $preset->id,
            'shape'           => 'circle',
            'width_mm'        => 51.0,
            'height_mm'       => 51.0,
            'status'          => ImpositionProjectStatus::LayoutReady->value,
        ]);

        $this->writeTinyPng("uploads/project_{$project->id}/a.png");
        $this->writeTinyPng("uploads/project_{$project->id}/b.png");

        $itemA = $project->items()->create([
            'sort_order'     => 1,
            'label'          => 'Tròn Xanh Dương',
            'quantity'       => 100,
            'original_path'  => "uploads/project_{$project->id}/a.png",
            'processed_path' => "uploads/project_{$project->id}/a.png",
        ]);
        $itemB = $project->items()->create([
            'sort_order'     => 2,
            'label'          => 'Tròn Xanh Lá',
            'quantity'       => 150,
            'original_path'  => "uploads/project_{$project->id}/b.png",
            'processed_path' => "uploads/project_{$project->id}/b.png",
        ]);

        $capturedExportPayload = null;
        Http::fake([
            'http://127.0.0.1:8001/api/imposition/layout/calculate' => Http::response([
                'items_per_sheet' => 53,
                'strategy'        => 'honeycomb_v',
                'placements'      => [
                    ['index' => 0, 'x' => 10.0, 'y' => 10.0, 'rotation' => 0, 'width_mm' => 51.0, 'height_mm' => 51.0],
                ],
                'plan'            => ['policy' => 'separate_sheets', 'total_sheets' => 5],
            ], 200),
            'http://127.0.0.1:8001/api/imposition/exports/generate' => function (HttpClientRequest $req) use (&$capturedExportPayload) {
                $d = $req->data();
                $capturedExportPayload = $d;
                $sheetPdfs = [];
                foreach ($d['sheets'] as $s) {
                    $pdfRel = (string) $s['output_pdf_path'];
                    $abs = $this->tempStorageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pdfRel);
                    File::ensureDirectoryExists(dirname($abs));
                    $content = "%PDF-1.7 item={$s['item_id']}";
                    File::put($abs, $content);
                    $sheetPdfs[] = [
                        'item_id'         => $s['item_id'],
                        'label'           => $s['label'],
                        'copies'          => $s['copies'],
                        'pdf_path'        => $pdfRel,
                        'pdf_size_bytes'  => strlen($content),
                        'total_cut_paths' => 53,
                    ];
                }
                foreach (['output_plt_path' => 'IN;PA;PU;!PG;', 'output_svg_path' => '<svg/>'] as $k => $c) {
                    $abs = $this->tempStorageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $d[$k]);
                    File::ensureDirectoryExists(dirname($abs));
                    File::put($abs, $c);
                }

                return Http::response([
                    'pdf_path'        => $sheetPdfs[0]['pdf_path'],
                    'pdf_size_bytes'  => array_sum(array_column($sheetPdfs, 'pdf_size_bytes')),
                    'sheet_pdfs'      => $sheetPdfs,
                    'plt_path'        => $d['output_plt_path'],
                    'svg_path'        => $d['output_svg_path'],
                    'page_count'      => 2,
                    'total_cut_paths' => 106,
                ], 200);
            },
        ]);

        app(ImpositionExportService::class)->executeExport((int) $project->id, null);

        $this->assertCount(2, $capturedExportPayload['sheets']);
        $this->assertNotSame(
            $capturedExportPayload['sheets'][0]['output_pdf_path'],
            $capturedExportPayload['sheets'][1]['output_pdf_path'],
        );

        // Kiểm tra API trả đủ danh sách 2 file PDF riêng từng mẫu
        $showRes = $this->withHeaders($headers)->getJson("/api/v1/admin/imposition/projects/{$project->id}");
        $showRes->assertStatus(200)
            ->assertJsonCount(2, 'data.exports.item_pdfs')
            ->assertJsonPath('data.exports.item_pdfs.0.item_id', $itemA->id)
            ->assertJsonPath('data.exports.item_pdfs.1.item_id', $itemB->id);

        // Tải riêng PDF mẫu B qua signed download link -> đúng nội dung mẫu B!
        $linkB = $this->withHeaders($headers)
            ->postJson("/api/v1/admin/imposition/projects/{$project->id}/download-link/pdf?item_id={$itemB->id}");
        $linkB->assertStatus(200);
        $this->assertStringContainsString('tron-xanh-la', (string) $linkB->json('data.filename'));

        $this->app['auth']->forgetGuards();
        $dlB = $this->get((string) $linkB->json('data.url'));
        $dlB->assertStatus(200)->assertHeader('content-type', 'application/pdf');
        $this->assertSame("%PDF-1.7 item={$itemB->id}", $dlB->streamedContent() ?: $dlB->getContent());
    }

    public function test_settings_retention_days_controls_export_cleanup_and_defaults_are_zero(): void
    {
        $user = $this->makeUser([
            'imposition.view',
            'imposition.create',
            'settings.imposition.view',
            'settings.imposition.manage',
        ]);
        $headers = $this->authHeaders($user);

        // 1. Tạo project mới không truyền bleed/gap -> mặc định phải là 0
        $createRes = $this->withHeaders($headers)->postJson('/api/v1/admin/imposition/projects', [
            'title'    => 'Kiểm tra mặc định 0',
            'shape'    => 'rectangle',
            'width_mm' => 50,
            'height_mm'=> 30,
        ]);
        $createRes->assertStatus(201);
        $this->assertEquals(0.0, (float) $createRes->json('data.bleed_mm'));
        $this->assertEquals(0.0, (float) $createRes->json('data.gap_x_mm'));
        $this->assertEquals(0.0, (float) $createRes->json('data.gap_y_mm'));

        // 2. Đọc & cập nhật số ngày giữ file N qua API Settings chuẩn (`group = imposition`)
        $getSettings = $this->withHeaders($headers)->getJson('/api/v1/admin/settings/imposition');
        $getSettings->assertStatus(200)
            ->assertJsonPath('data.values.file_retention_days', 7);
        $version = (int) $getSettings->json('data.version');

        $putSettings = $this->withHeaders($headers)->putJson('/api/v1/admin/settings/imposition', [
            'expected_version' => $version,
            'values'           => ['file_retention_days' => 5],
        ]);
        $putSettings->assertStatus(200)
            ->assertJsonPath('data.values.file_retention_days', 5);

        // 3. Tạo 2 phiên đã xuất: 1 phiên quá 6 ngày (gắn đơn #88) và 1 phiên mới 2 ngày
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $oldExported = ImpositionProject::query()->create([
            'code'            => 'IMP-010126-701',
            'title'           => 'Đơn cũ quá hạn file xuất',
            'order_id'        => 88,
            'sheet_preset_id' => $preset->id,
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'export_pdf_path' => 'exports/IMP-010126-701/IMP-010126-701.pdf',
            'export_plt_path' => 'exports/IMP-010126-701/IMP-010126-701.plt',
            'export_svg_path' => 'exports/IMP-010126-701/IMP-010126-701.svg',
            'layout_result_json' => [
                'item_exports' => [['item_id' => 1, 'pdf_path' => 'exports/IMP-010126-701/IMP-010126-701.pdf']],
            ],
            'status'          => ImpositionProjectStatus::Exported->value,
        ]);
        ImpositionProject::query()->whereKey($oldExported->id)->update(['updated_at' => now()->subDays(6)]);

        $oldExportDir = $this->tempStorageRoot . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'IMP-010126-701';
        File::ensureDirectoryExists($oldExportDir);
        File::put($oldExportDir . DIRECTORY_SEPARATOR . 'IMP-010126-701.pdf', '%PDF-1.7 old');

        $freshExported = ImpositionProject::query()->create([
            'code'            => 'IMP-241226-702',
            'title'           => 'Đơn mới 2 ngày',
            'order_id'        => 89,
            'sheet_preset_id' => $preset->id,
            'width_mm'        => 42.0,
            'height_mm'       => 42.0,
            'export_pdf_path' => 'exports/IMP-241226-702/IMP-241226-702.pdf',
            'status'          => ImpositionProjectStatus::Exported->value,
        ]);
        ImpositionProject::query()->whereKey($freshExported->id)->update(['updated_at' => now()->subDays(2)]);

        $freshExportDir = $this->tempStorageRoot . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'IMP-241226-702';
        File::ensureDirectoryExists($freshExportDir);
        File::put($freshExportDir . DIRECTORY_SEPARATOR . 'IMP-241226-702.pdf', '%PDF-1.7 fresh');

        // 4. Chạy command KHÔNG truyền `--days` -> phải đọc N = 5 từ Settings DB!
        Artisan::call('imposition:cleanup-temp');

        // Phiên cũ: xóa sạch file xuất trên đĩa & clear path, nhưng VẪN GIỮ bản ghi DB & order_id #88
        $this->assertDatabaseHas('imposition_projects', ['id' => $oldExported->id, 'order_id' => 88]);
        $oldExported->refresh();
        $this->assertNull($oldExported->export_pdf_path);
        $this->assertNull($oldExported->export_plt_path);
        $this->assertNull($oldExported->export_svg_path);
        $this->assertDirectoryDoesNotExist($oldExportDir);

        // Phiên mới (2 ngày < 5 ngày): còn nguyên vẹn
        $freshExported->refresh();
        $this->assertSame('exports/IMP-241226-702/IMP-241226-702.pdf', $freshExported->export_pdf_path);
        $this->assertDirectoryExists($freshExportDir);

        // 5. Khi chỉnh N = 0 trong Settings -> command tạm tắt, không xóa gì
        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/imposition', [
            'expected_version' => (int) $putSettings->json('data.version'),
            'values'           => ['file_retention_days' => 0],
        ])->assertStatus(200);

        ImpositionProject::query()->whereKey($freshExported->id)->update(['updated_at' => now()->subDays(30)]);
        Artisan::call('imposition:cleanup-temp');
        $this->assertDirectoryExists($freshExportDir);

        // 6. Command xuất hiện trong AutomationCatalogService của tab Tự động hóa
        $catalog = app(\Modules\Settings\Services\AutomationCatalogService::class)->getCatalog();
        $impositionEntry = collect($catalog['modules'] ?? [])->firstWhere('module', 'Imposition');
        $this->assertNotNull($impositionEntry);
        $cmdNames = array_column($impositionEntry['commands'] ?? [], 'name');
        $this->assertContains('imposition:cleanup-temp', $cmdNames);
    }

    public function test_explicit_save_button_flow_hides_unsaved_sessions_until_saved(): void
    {
        $user = $this->makeUser(['imposition.view', 'imposition.create']);
        $headers = $this->authHeaders($user);

        // 1. Tạo phiên làm việc tạm mặc định (`is_saved = false`) -> KHÔNG xuất hiện trong Danh sách
        $createRes = $this->withHeaders($headers)->postJson('/api/v1/admin/imposition/projects', [
            'title'    => 'Bài bình chưa bấm lưu',
            'shape'    => 'circle',
            'width_mm' => 42,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.is_saved', false);
        $projectId = (int) $createRes->json('data.id');

        $this->withHeaders($headers)->getJson('/api/v1/admin/imposition/projects')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 0);

        // 2. Chỉ khi bấm nút Lưu (`POST /projects/{id}/save`) -> mới hiện trong Danh sách
        $saveRes = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$projectId}/save", [
            'title' => 'Tem Trà Sữa Đã Lưu',
        ]);
        $saveRes->assertStatus(200)
            ->assertJsonPath('data.is_saved', true)
            ->assertJsonPath('data.title', 'Tem Trà Sữa Đã Lưu');

        $this->withHeaders($headers)->getJson('/api/v1/admin/imposition/projects')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $projectId)
            ->assertJsonPath('data.items.0.is_saved', true);

        // 3. Phiên tạm chưa lưu bị bỏ quên > 24h sẽ được command cleanup tự dọn dù status là layout_ready
        $abandoned = $this->withHeaders($headers)->postJson('/api/v1/admin/imposition/projects', [
            'title'    => 'Phiên tạm bỏ quên',
            'shape'    => 'circle',
            'width_mm' => 42,
        ])->json('data.id');
        ImpositionProject::query()->whereKey($abandoned)->update([
            'status'     => ImpositionProjectStatus::LayoutReady->value,
            'updated_at' => now()->subHours(30),
        ]);

        Artisan::call('imposition:cleanup-temp', ['--days' => 7]);
        $this->assertDatabaseMissing('imposition_projects', ['id' => $abandoned]);
        $this->assertDatabaseHas('imposition_projects', ['id' => $projectId]);
    }

    public function test_combined_auto_preview_lightweight_status_poll_and_export_layout_reuse(): void
    {
        $user = $this->makeUser(['imposition.view', 'imposition.create', 'imposition.export']);
        $headers = $this->authHeaders($user);
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-261226-301',
            'title'           => 'Tối ưu 1 Request & Reuse Layout',
            'sheet_preset_id' => $preset->id,
            'shape'           => 'circle',
            'width_mm'        => 45.0,
            'height_mm'       => 45.0,
            'bleed_mm'        => 1.5,
            'status'          => ImpositionProjectStatus::Draft->value,
        ]);

        $layoutCalls = 0;
        $capturedExport = null;
        Http::fake([
            'http://127.0.0.1:8001/api/imposition/items/analyze' => function (HttpClientRequest $req) {
                $body = $req->data();
                $procRel = (string) ($body['cached_processed_path'] ?? $body['output_processed_path']);

                return Http::response([
                    'trim_width_px'      => 1000,
                    'trim_height_px'     => 1000,
                    'artwork_width_mm'   => 50.0,
                    'artwork_height_mm'  => 50.0,
                    'cut_width_mm'       => 50.0,
                    'cut_height_mm'      => 50.0,
                    'effective_dpi'      => 508.0,
                    'dpi_status'         => 'good',
                    'detected_shape'     => 'circle',
                    'processed_path'     => $procRel,
                    'used_cached_mask'   => true,
                    'print_bleed_path'   => null,
                    'bleed_pad_mm'       => 0.0,
                    'contour_svg_path'   => 'M 0 0 L 50 0 Z',
                    'contour_viewbox_mm' => ['width' => 50.0, 'height' => 50.0],
                    'bezier_paths'       => [],
                ], 200);
            },
            'http://127.0.0.1:8001/api/imposition/layout/calculate' => function () use (&$layoutCalls) {
                $layoutCalls++;

                return Http::response([
                    'items_per_sheet' => 60,
                    'strategy'        => 'honeycomb_h',
                    'placements'      => [
                        ['index' => 0, 'x' => 12.0, 'y' => 12.0, 'rotation' => 0, 'width_mm' => 50.0, 'height_mm' => 50.0],
                    ],
                    'plan'            => ['policy' => 'separate_sheets', 'total_sheets' => 2],
                ], 200);
            },
            'http://127.0.0.1:8001/api/imposition/exports/generate' => function (HttpClientRequest $req) use (&$capturedExport) {
                $capturedExport = $req->data();
                $pdfRel = (string) $capturedExport['output_pdf_path'];
                $abs = $this->tempStorageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pdfRel);
                File::ensureDirectoryExists(dirname($abs));
                File::put($abs, '%PDF-1.7 fast');

                return Http::response([
                    'pdf_path'        => $pdfRel,
                    'pdf_size_bytes'  => 13,
                    'sheet_pdfs'      => [[
                        'item_id'        => 1,
                        'label'          => 'Mẫu Nhanh',
                        'copies'         => 2,
                        'pdf_path'       => $pdfRel,
                        'pdf_size_bytes' => 13,
                    ]],
                    'page_count'      => 1,
                    'total_cut_paths' => 60,
                ], 200);
            },
        ]);

        $this->writeTinyPng("uploads/project_{$project->id}/fast.png");
        $project->items()->create([
            'sort_order'     => 1,
            'label'          => 'Mẫu Nhanh',
            'quantity'       => 100,
            'original_path'  => "uploads/project_{$project->id}/fast.png",
            'processed_path' => "uploads/project_{$project->id}/fast.png",
        ]);

        // 1. Gộp PATCH + auto_preview=true trả luôn last_layout & last_pricing trong 1 request duy nhất
        $patchRes = $this->withHeaders($headers)->patchJson("/api/v1/admin/imposition/projects/{$project->id}", [
            'width_mm'     => 50.0,
            'auto_preview' => true,
            'material'     => 'NHUA',
        ]);
        $patchRes->assertStatus(200)
            ->assertJsonPath('data.width_mm', 50)
            ->assertJsonPath('data.last_layout.items_per_sheet', 60);
        $this->assertSame(1, $layoutCalls);

        // 2. Poll nhẹ `?view=status` khi đang exporting chỉ trả payload tối giản (~60B, không kèm last_layout)
        $project->update(['status' => ImpositionProjectStatus::Exporting->value]);
        $pollRes = $this->withHeaders($headers)->getJson("/api/v1/admin/imposition/projects/{$project->id}?view=status");
        $pollRes->assertStatus(200)
            ->assertJsonPath('data.status', 'exporting')
            ->assertJsonMissingPath('data.last_layout');

        // 3. executeExport tái sử dụng thẳng last_layout khi layout_signature khớp (layoutCalls vẫn = 1!) và truyền bleed_mm=1.5
        app(ImpositionExportService::class)->executeExport((int) $project->id, null);
        $this->assertSame(1, $layoutCalls);
        $this->assertEquals(1.5, (float) ($capturedExport['sheets'][0]['bleed_mm'] ?? 0));

        // Khi đã exported, `?view=status` tự động trả đầy đủ dữ liệu project & danh sách file xuất
        $donePoll = $this->withHeaders($headers)->getJson("/api/v1/admin/imposition/projects/{$project->id}?view=status");
        $donePoll->assertStatus(200)
            ->assertJsonPath('data.status', 'exported')
            ->assertJsonPath('data.exports.has_pdf', true);
    }

    public function test_item_border_fields_and_project_shared_grid_cutlines_flow_end_to_end(): void
    {
        $user = $this->makeUser(['imposition.view', 'imposition.create', 'imposition.export']);
        $headers = $this->authHeaders($user);
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $createRes = $this->withHeaders($headers)->postJson('/api/v1/admin/imposition/projects', [
            'title'              => 'Test Gia Viền & Đường Bế Liền',
            'sheet_preset_id'    => $preset->id,
            'shape'              => 'rectangle',
            'width_mm'           => 50.0,
            'height_mm'          => 50.0,
            'offset_mm'          => -0.5,
            'gap_x_mm'           => 0.0,
            'gap_y_mm'           => 0.0,
            'cutline_style'      => 'shared_grid',
            'cutline_overcut_mm' => 1.5,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.cutline_style', 'shared_grid')
            ->assertJsonPath('data.cutline_overcut_mm', 1.5);
        $projectId = (int) $createRes->json('data.id');

        $capturedAnalyze = null;
        $capturedLayout = null;
        $capturedExport = null;

        Http::fake([
            'http://127.0.0.1:8001/api/imposition/items/analyze' => function (HttpClientRequest $req) use (&$capturedAnalyze) {
                $capturedAnalyze = $req->data();
                $procRel = (string) ($capturedAnalyze['output_processed_path'] ?? $capturedAnalyze['cached_processed_path']);
                $maskRel = (string) ($capturedAnalyze['output_mask_path'] ?? $capturedAnalyze['cached_mask_path']);
                $this->writeTinyPng($procRel);
                $this->writeTinyPng($maskRel);

                return Http::response([
                    'trim_width_px'      => 800,
                    'trim_height_px'     => 800,
                    'dimension_mode'     => 'artwork_size',
                    'cut_shape'          => 'rectangle',
                    'cut_mode'           => 'single_outer',
                    'mm_per_px'          => 0.0625,
                    'artwork_width_mm'   => 50.0,
                    'artwork_height_mm'  => 50.0,
                    'cut_width_mm'       => 49.0,
                    'cut_height_mm'      => 49.0,
                    'effective_dpi'      => 406.0,
                    'dpi_status'         => 'good',
                    'detected_shape'     => 'rectangle',
                    'processed_path'     => $procRel,
                    'mask_path'          => $maskRel,
                    'used_cached_mask'   => false,
                    'border_mm'          => (float) ($capturedAnalyze['border_mm'] ?? 0.0),
                    'border_color'       => (string) ($capturedAnalyze['border_color'] ?? '#FFFFFF'),
                    'border_size_mode'   => (string) ($capturedAnalyze['border_size_mode'] ?? 'keep_size'),
                    'contour_svg_path'   => 'M 0 0 L 49 0 L 49 49 L 0 49 Z',
                    'contour_viewbox_mm' => ['width' => 49.0, 'height' => 49.0],
                    'bezier_paths'       => [],
                    'anchor_count'       => 4,
                    'validation'         => ['valid' => true, 'warnings' => [], 'blocking_errors' => []],
                ], 200);
            },
            'http://127.0.0.1:8001/api/imposition/layout/calculate' => function (HttpClientRequest $req) use (&$capturedLayout) {
                $capturedLayout = $req->data();

                return Http::response([
                    'items_per_sheet'     => 48,
                    'selected_strategy'   => 'grid_0',
                    'utilization_percent' => 86.5,
                    'effective_item_mm'   => ['shape' => 'rectangle', 'width_mm' => 50.0, 'height_mm' => 50.0],
                    'placements'          => [
                        ['index' => 0, 'cut_order' => 1, 'x_mm' => 15.0, 'y_mm' => 10.0, 'center_x_mm' => 40.0, 'center_y_mm' => 35.0, 'width_mm' => 50.0, 'height_mm' => 50.0, 'rotation_deg' => 0.0, 'row' => 0, 'col' => 0],
                    ],
                    'cutline_style'       => (string) ($capturedLayout['cutline_style'] ?? 'per_item'),
                    'cutline_overcut_mm'  => (float) ($capturedLayout['cutline_overcut_mm'] ?? 0.0),
                    'shared_cut_lines'    => [
                        ['x1_mm' => 13.5, 'y1_mm' => 10.0, 'x2_mm' => 66.5, 'y2_mm' => 10.0, 'orientation' => 'horizontal'],
                    ],
                    'plan'                => ['mode' => 'multi_item', 'multi_item_policy' => 'separate_sheets', 'total_requested_items' => 100, 'total_sheets' => 3, 'total_actual_items' => 144, 'total_surplus_items' => 44, 'waste_percent' => 30.5, 'breakdown' => []],
                ], 200);
            },
            'http://127.0.0.1:8001/api/imposition/exports/generate' => function (HttpClientRequest $req) use (&$capturedExport) {
                $capturedExport = $req->data();
                $pdfRel = (string) $capturedExport['output_pdf_path'];
                $abs = $this->tempStorageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pdfRel);
                File::ensureDirectoryExists(dirname($abs));
                File::put($abs, '%PDF-1.7 shared');

                return Http::response([
                    'pdf_path'        => $pdfRel,
                    'pdf_size_bytes'  => 15,
                    'sheet_pdfs'      => [[
                        'item_id'        => 1,
                        'label'          => 'Tem Chút',
                        'copies'         => 3,
                        'pdf_path'       => $pdfRel,
                        'pdf_size_bytes' => 15,
                    ]],
                    'page_count'      => 1,
                    'total_cut_paths' => 1,
                ], 200);
            },
        ]);

        $project = ImpositionProject::query()->findOrFail($projectId);
        $this->writeTinyPng("uploads/project_{$projectId}/chut.png");
        $item = $project->items()->create([
            'sort_order'    => 1,
            'label'         => 'Tem Chút',
            'quantity'      => 100,
            'original_path' => "uploads/project_{$projectId}/chut.png",
        ]);

        // 1. Gửi phân tích kèm thông số Gia viền nền `#FAF7EB` +1.5mm
        $analyzeRes = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$projectId}/items/analyze", [
            'item_id'          => $item->id,
            'bg_removal_mode'  => 'flood_fill',
            'border_mm'        => 1.5,
            'border_color'     => '#FAF7EB',
            'border_size_mode' => 'keep_size',
            'auto_preview'     => true,
        ]);
        $analyzeRes->assertStatus(200)
            ->assertJsonPath('data.item.border_mm', 1.5)
            ->assertJsonPath('data.item.border_color', '#FAF7EB')
            ->assertJsonPath('data.item.border_size_mode', 'keep_size')
            ->assertJsonPath('data.project.last_layout.cutline_style', 'shared_grid');

        $this->assertEquals(1.5, (float) ($capturedAnalyze['border_mm'] ?? 0));
        $this->assertSame('#FAF7EB', $capturedAnalyze['border_color'] ?? null);
        $this->assertSame('shared_grid', $capturedLayout['cutline_style'] ?? null);
        $this->assertEquals(1.5, (float) ($capturedLayout['cutline_overcut_mm'] ?? 0));

        // 2. Xuất file truyền đúng `cutline_style`, `cutline_overcut_mm` & `shared_cut_lines` sang Python Engine
        app(ImpositionExportService::class)->executeExport($projectId, null);
        $this->assertSame('shared_grid', $capturedExport['sheets'][0]['cutline_style'] ?? null);
        $this->assertEquals(1.5, (float) ($capturedExport['sheets'][0]['cutline_overcut_mm'] ?? 0));
        $this->assertCount(1, $capturedExport['sheets'][0]['shared_cut_lines'] ?? []);
    }

    public function test_freeform_height_change_triggers_reanalyze_and_preserves_explicit_dimensions(): void
    {
        $user = $this->makeUser(['imposition.view', 'imposition.create', 'imposition.export']);
        $headers = $this->authHeaders($user);
        $preset = ImpositionSheetPreset::query()->where('code', 'malibu_330x420')->firstOrFail();

        $project = ImpositionProject::query()->create([
            'code'            => 'IMP-281226-999',
            'title'           => 'Tem Lollipop 35x95',
            'sheet_preset_id' => $preset->id,
            'shape'           => 'freeform',
            'width_mm'        => 35.0,
            'height_mm'       => 101.0,
            'offset_mm'       => -0.5,
            'bleed_mm'        => 0.0,
            'gap_x_mm'        => 0.0,
            'gap_y_mm'        => 0.0,
            'layout_mode'     => 'auto',
            'status'          => 'draft',
        ]);

        $recorded = [];
        Http::fake([
            '*/items/analyze' => function ($request) use (&$recorded, $project) {
                $body = $request->data();
                $recorded[] = $body;
                $w = (float) ($body['width_mm'] ?? 35.0);
                $h = isset($body['height_mm']) && is_numeric($body['height_mm']) ? (float) $body['height_mm'] : round($w * 2.8857, 2);
                $procRel = "uploads/project_{$project->id}/proc_" . count($recorded) . '.png';
                $maskRel = "uploads/project_{$project->id}/mask_" . count($recorded) . '.png';
                $this->writeTinyPng($procRel);
                $this->writeTinyPng($maskRel);

                return Http::response([
                    'trim_width_px'      => 864,
                    'trim_height_px'     => 2424,
                    'artwork_width_mm'   => $w,
                    'artwork_height_mm'  => $h,
                    'cut_width_mm'       => max(1.0, $w - 1.0),
                    'cut_height_mm'      => max(1.0, $h - 1.0),
                    'dimension_mode'     => 'artwork_size',
                    'cut_shape'          => (string) ($body['cut_shape'] ?? 'freeform'),
                    'border_mm'          => (float) ($body['border_mm'] ?? 0.0),
                    'border_color'       => (string) ($body['border_color'] ?? '#FFFFFF'),
                    'border_size_mode'   => (string) ($body['border_size_mode'] ?? 'keep_size'),
                    'mm_per_px'          => 0.04,
                    'effective_dpi'      => 600.0,
                    'dpi_status'         => 'good',
                    'dpi_warning'        => null,
                    'detected_shape'     => 'freeform',
                    'processed_path'     => $procRel,
                    'mask_path'          => $maskRel,
                    'used_cached_mask'   => ! empty($body['cached_mask_path']),
                    'print_bleed_path'   => null,
                    'bleed_pad_mm'       => 0.0,
                    'contour_svg_path'   => 'M 0 0 C 10 0 25 0 35 0 Z',
                    'contour_viewbox_mm' => ['width' => $w, 'height' => $h],
                    'contour_origin_mm'  => ['x' => 0.0, 'y' => 0.0],
                    'bezier_paths'       => [],
                    'path_count'         => 1,
                    'outer_path_count'   => 1,
                    'hole_path_count'    => 0,
                    'anchor_count'       => 9,
                    'validation'         => ['valid' => true, 'warnings' => [], 'blocking_errors' => []],
                ], 200);
            },
        ]);

        // 1. Upload ban đầu (ảnh mới): height_mm = null để tự tính theo tỷ lệ thật (~101 mm)
        $uploadRes = $this->withHeaders($headers)->post("/api/v1/admin/imposition/projects/{$project->id}/items/analyze", [
            'image' => UploadedFile::fake()->image('lollipop.png', 100, 280),
            'label' => 'Lollipop',
        ]);
        $uploadRes->assertStatus(200);
        $itemId = (int) $uploadRes->json('data.item.id');
        $this->assertNull($recorded[0]['height_mm'] ?? null);

        // 2. Người dùng chỉ đổi Cao từ 101 -> 95 (giữ nguyên Rộng 35) trên `freeform` -> PHẢI tự re-analyze với height_mm = 95!
        $patchRes = $this->withHeaders($headers)->patchJson("/api/v1/admin/imposition/projects/{$project->id}", [
            'shape'     => 'freeform',
            'width_mm'  => 35.0,
            'height_mm' => 95.0,
        ]);
        $patchRes->assertStatus(200)
            ->assertJsonPath('data.height_mm', 95)
            ->assertJsonPath('data.items.0.artwork_height_mm', 95);
        $this->assertCount(2, $recorded);
        $this->assertEquals(95.0, (float) ($recorded[1]['height_mm'] ?? 0));

        // 3. Mở dialog chỉnh gia viền (re-analyze item có sẵn không gửi height_mm) -> PHẢI giữ nguyên height_mm = 95!
        $reanalyzeRes = $this->withHeaders($headers)->postJson("/api/v1/admin/imposition/projects/{$project->id}/items/analyze", [
            'item_id'          => $itemId,
            'bg_removal_mode'  => 'flood_fill',
            'border_mm'        => 0.5,
            'border_color'     => '#FAF7EB',
            'border_size_mode' => 'keep_size',
        ]);
        $reanalyzeRes->assertStatus(200)
            ->assertJsonPath('data.item.artwork_height_mm', 95);
        $this->assertCount(3, $recorded);
        $this->assertEquals(95.0, (float) ($recorded[2]['height_mm'] ?? 0));
    }
}
