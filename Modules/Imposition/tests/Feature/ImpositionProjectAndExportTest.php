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

        // 4. Tải PDF / PLT / SVG với đúng quyền
        $this->withHeaders($this->authHeaders($exporter))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/pdf")
            ->assertStatus(200)
            ->assertHeader('content-type', 'application/pdf');

        $this->withHeaders($this->authHeaders($exporter))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/plt")
            ->assertStatus(200);

        $this->withHeaders($this->authHeaders($exporter))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/svg")
            ->assertStatus(200);

        // Viewer không có `imposition.export` -> 403
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->authHeaders($viewer))
            ->get("/api/v1/admin/imposition/projects/{$project->id}/download/pdf")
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
}
