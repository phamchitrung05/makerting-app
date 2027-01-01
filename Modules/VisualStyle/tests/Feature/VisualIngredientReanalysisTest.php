<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientReanalysisService;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra chi phí, hiệu lực DNA và chống gửi trùng khi giải mã lại.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), reference(), analysis(), task(): Chuẩn bị dữ liệu và hàng đợi giả.
 * - test_preview_is_read_only(): Xem trước mặc định và ưu tiên cờ xem trước.
 * - test_invalid_options(): Chặn giới hạn và ngăn không hợp lệ.
 * - test_missing_schema(): Báo thiếu cấu trúc cơ sở dữ liệu.
 * - test_dna_and_scope(): Kiểm tra từng lý do cần giải mã và phạm vi kho.
 * - test_catalog_changes(): Theo dõi phiên bản và chế độ phân tích của từng ngăn.
 * - test_task_freshness(): Kiểm tra hạn tiến trình và trạng thái ảnh.
 * - test_batch_queries(): Kiểm tra số truy vấn qua nhiều lô.
 * - test_order_limit_and_repeat(): Kiểm tra thứ tự, số lần thử và lần chạy kế tiếp.
 * - test_concurrent_run(): Kiểm tra khóa chung giữa các ngăn.
 * - test_dispatch_failure(): Kiểm tra lỗi gửi job.
 * - test_analysis_failure(): Bảo toàn bản DNA cũ khi phân tích lỗi.
 * - test_stale_run_does_not_hide_valid_dna(): Bản stale mới hơn không che bản còn hiệu lực.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh, phân tích và tiến trình giả lập trên SQLite.
 * - OUTPUT: Khẳng định báo cáo, dữ liệu và job mà không gọi AI.
 * =====================================================================
 */
class VisualIngredientReanalysisTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'visual-style:reanalyze-ingredients';

    private int $assetId;

    private VisualIngredientReanalysisService $service;

    /** CHỨC NĂNG: Cô lập kiểm thử. INPUT: Không có. OUTPUT: Ảnh mẫu, đồng hồ cố định và hàng đợi giả. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Queue::fake();
        Http::preventStrayRequests();
        $this->assetId = DB::table('media_assets')->insertGetId([
            'kind' => 'image', 'title' => 'Ảnh mẫu', 'checksum_sha256' => hash('sha256', 'test'),
        ]);
        $this->service = app(VisualIngredientReanalysisService::class);
    }

    /** CHỨC NĂNG: Kiểm tra chỉ đọc. INPUT: Các cờ xem trước. OUTPUT: Đúng dự kiến và không ghi dữ liệu. */
    public function test_preview_is_read_only(): void
    {
        $this->reference();
        $this->reference();
        $this->reference(['ingredient_category' => 'layout_frame']);
        DB::enableQueryLog();

        $this->artisan(self::COMMAND)
            ->expectsTable(
                ['Ngăn', 'Tổng', 'Còn hiệu lực', 'Đang chạy', 'Thiếu ảnh', 'Cần giải mã lại'],
                [
                    ['Kiểu chữ (Typography)', 2, 0, 0, 0, 2],
                    ['Bố cục & Khung', 1, 0, 0, 0, 1],
                    ['Chất liệu nền', 0, 0, 0, 0, 0],
                    ['Họa tiết trang trí', 0, 0, 0, 0, 0],
                ],
            )
            ->expectsOutputToContain('Tổng cộng 3 ảnh cần giải mã lại')
            ->expectsOutputToContain('chưa gọi AI')->assertSuccessful();
        $this->artisan(self::COMMAND, ['--run' => true, '--dry-run' => true])
            ->expectsOutputToContain('chưa gọi AI')->assertSuccessful();
        $this->artisan(self::COMMAND, [
            '--run' => true, '--dry-run' => true, '--category' => 'typography', '--limit' => '1',
        ])->expectsOutputToContain('Tổng cộng 2 ảnh')->expectsOutputToContain('Số ảnh sẽ chạy: 1')
            ->expectsOutputToContain('chưa gọi AI')->assertSuccessful();

        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
        }
        $this->assertDatabaseCount('system_task_runs', 0);
        Queue::assertNothingPushed();
    }

    /** CHỨC NĂNG: Chặn tham số sai. INPUT: Cờ chạy, giới hạn và ngăn. OUTPUT: Mã lỗi và hàng đợi rỗng. */
    public function test_invalid_options(): void
    {
        $this->reference();
        config(['visualstyle.analysis.reanalyze_max_batch' => 2]);
        $this->artisan(self::COMMAND, ['--run' => true])->expectsOutputToContain('--limit')->assertFailed();
        $this->artisan(self::COMMAND, ['--run' => true, '--limit' => '3'])->expectsOutputToContain('1 đến 2')->assertFailed();
        foreach (['abc', '0', '-1', '1.5', '', '1e1'] as $limit) {
            foreach ([false, true] as $run) {
                $this->artisan(self::COMMAND, ['--run' => $run, '--limit' => $limit])
                    ->expectsOutputToContain('--limit')->assertFailed();
            }
        }
        foreach (['unknown' => 'không hợp lệ', 'color_palette' => 'Đo lại màu', 'full_design' => '8 DNA chung'] as $key => $message) {
            $this->artisan(self::COMMAND, ['--category' => $key, '--run' => true, '--limit' => 1])
                ->expectsOutputToContain($message)->assertFailed();
        }
        $this->artisan(self::COMMAND, ['--category' => 'unknown'])->expectsOutputToContain('typography')->assertFailed();
        $this->assertDatabaseCount('system_task_runs', 0);
        Queue::assertNothingPushed();
    }

    /** CHỨC NĂNG: Kiểm tra điều kiện bảng. INPUT: Giả lập thiếu cột. OUTPUT: Hướng dẫn migrate và không gửi job. */
    public function test_missing_schema(): void
    {
        Schema::shouldReceive('hasColumns')->once()->andReturnFalse();
        $this->artisan(self::COMMAND, ['--run' => true, '--limit' => 1])
            ->expectsOutputToContain('php artisan migrate')->assertFailed();
        Queue::assertNothingPushed();
    }

    /** CHỨC NĂNG: Kiểm tra bộ lọc. INPUT: DNA mới, cũ và các ảnh ngoài phạm vi. OUTPUT: Đúng từng nhóm và ID. */
    public function test_dna_and_scope(): void
    {
        $current = $this->reference();
        $this->analysis($current);
        $this->analysis($current, ['is_stale' => true, 'ingredient_dna_json' => null]);
        $this->reference(['media_asset_id' => null]);
        $this->reference(['status' => 'revoked']);
        $this->reference(['usage_scope' => 'case_only']);
        $this->reference(['usage_scope' => 'reference_only']);
        $this->reference(['ingredient_category' => 'full_design']);
        $this->reference(['ingredient_category' => 'color_palette']);

        $ids = [$this->reference()->id];
        foreach ([
            ['reference_revision' => 1],
            ['ingredient_category' => 'layout_frame'],
            ['ingredient_dna_json' => null, 'raw_dna_json' => ['typography' => ['weight' => 'bold']]],
            ['ingredient_dna_json' => ['schema_version' => '1.0', 'fields' => []]],
            ['ingredient_dna_json' => ['schema_version' => '0.9', 'fields' => ['weight' => 'bold']]],
            ['is_stale' => true],
        ] as $changes) {
            $ref = $this->reference();
            $this->analysis($ref, $changes);
            $ids[] = $ref->id;
        }
        $latest = $this->reference();
        $this->analysis($latest);
        $this->analysis($latest, ['ingredient_dna_json' => null]);
        $ids[] = $latest->id;

        $preview = $this->service->preview();
        $this->assertSame($ids, $preview['ids']);
        $this->assertSame([
            'total' => 10, 'up_to_date' => 1, 'in_progress' => 0, 'missing_media' => 1, 'needs' => 8,
        ], $preview['categories']['typography']);
        $this->assertArrayNotHasKey('full_design', $preview['categories']);
        $this->assertArrayNotHasKey('color_palette', $preview['categories']);
        $this->assertSame($ids, $this->service->dispatch(null, 20)['ids']);
        $this->assertSame($ids, Queue::pushed(AnalyzeVisualReferenceJob::class)->pluck('visualReferenceId')->all());
    }

    /** CHỨC NĂNG: Thay đổi danh mục. INPUT: Phiên bản mới, ngăn đo và ngăn trống. OUTPUT: Chỉ chọn DNA đã cũ. */
    public function test_catalog_changes(): void
    {
        config([
            'visualstyle.ingredient_dna.typography.schema_version' => '1.1',
            'visualstyle.ingredient_dna.layout_frame.fields' => [],
            'visualstyle.ingredient_dna.background_texture.analysis_mode' => 'measured',
        ]);
        $old = $this->reference();
        $this->analysis($old);
        $this->analysis($this->reference(), [
            'ingredient_dna_json' => ['schema_version' => '1.1', 'fields' => ['weight' => 'bold']],
        ]);
        $this->reference(['ingredient_category' => 'layout_frame']);
        $this->reference(['ingredient_category' => 'background_texture']);
        $preview = $this->service->preview();
        $this->assertSame([$old->id], $preview['ids']);
        $this->assertSame(1, $preview['categories']['typography']['up_to_date']);
        $this->assertSame(['typography', 'decoration_motif'], array_keys($preview['categories']));
    }

    /** CHỨC NĂNG: Kiểm tra hai mốc thời gian. INPUT: Tác vụ và ảnh đang phân tích. OUTPUT: Chỉ bỏ qua lượt còn chạy. */
    public function test_task_freshness(): void
    {
        $queued = $this->reference();
        $this->task($queued, 'queued', 24);
        $this->task($queued, 'failed');
        $this->task($this->reference(), 'running', 2);
        $recent = $this->reference(['status' => 'analyzing']);
        $recent->forceFill(['updated_at' => now()->subHour()])->save();
        $old = $this->reference(['status' => 'analyzing']);
        $old->forceFill(['updated_at' => now()->subMinutes(61)])->save();
        $stuck = $this->reference(['status' => 'analyzing']);
        $this->task($stuck, 'running', 25);
        $failed = $this->reference(['status' => 'analyzing']);
        $this->task($failed, 'failed');
        $other = $this->reference();
        $this->task($other, 'running', 0, ['task_type' => 'visual_style.other']);
        $this->task($other, 'queued', 0, ['taskable_type' => 'other']);

        $preview = $this->service->preview();
        $this->assertSame(3, $preview['categories']['typography']['in_progress']);
        $this->assertSame([$old->id, $stuck->id, $failed->id, $other->id], $preview['ids']);
    }

    /** CHỨC NĂNG: Phát hiện N+1. INPUT: Hơn một lô ảnh. OUTPUT: Số truy vấn tăng theo lô. */
    public function test_batch_queries(): void
    {
        $row = ['ingredient_category' => 'typography', 'media_asset_id' => $this->assetId];
        DB::table('visual_references')->insert(array_fill(0, 251, $row));
        $last = $this->reference();
        $this->task($last, 'queued');
        DB::enableQueryLog();
        $preview = $this->service->preview();
        $this->assertCount(251, $preview['ids']);
        $this->assertNotContains($last->id, $preview['ids']);
        $this->assertLessThan(15, count(DB::getQueryLog()));
    }

    /** CHỨC NĂNG: Kiểm tra chi phí. INPUT: Hai lượt chạy. OUTPUT: Job đúng thứ tự, đúng metadata và không lặp. */
    public function test_order_limit_and_repeat(): void
    {
        config(['visualstyle.analysis.reanalyze_max_batch' => 2]);
        $first = $this->reference(['ingredient_category' => 'layout_frame']);
        $second = $this->reference();
        $third = $this->reference(['ingredient_category' => 'decoration_motif']);
        $options = ['--run' => true, '--limit' => 2];

        $this->artisan(self::COMMAND, $options)
            ->expectsOutputToContain('Đã xếp hàng 2 ảnh')
            ->expectsOutputToContain("ID ảnh: {$first->id}, {$second->id}")
            ->expectsOutputToContain('Còn lại 1 ảnh')
            ->expectsOutputToContain('Trung tâm tác vụ')->assertSuccessful();
        $this->artisan(self::COMMAND, $options)->expectsOutputToContain("ID ảnh: {$third->id}")
            ->expectsOutputToContain('Còn lại 0 ảnh')->assertSuccessful();

        $jobs = Queue::pushed(AnalyzeVisualReferenceJob::class);
        $this->assertSame([$first->id, $second->id, $third->id], $jobs->pluck('visualReferenceId')->all());
        foreach ($jobs as $job) {
            $this->assertSame(1, unserialize(serialize($job))->tries);
            $this->assertNull($job->designType);
            $task = app(TaskTrackerContract::class)->get($job->taskRunId);
            $this->assertSame("Giải mã lại DNA chất liệu #{$job->visualReferenceId} (r2)", $task->title);
            $this->assertSame((string) $job->visualReferenceId, $task->taskable_id);
            $this->assertSame('queued', $task->status);
            $this->assertSame('reanalyze_command', $task->meta_json['source']);
            $this->assertSame($job->visualReferenceId, $task->meta_json['visual_reference_id']);
            $this->assertSame(2, $task->meta_json['reference_revision']);
            $this->assertArrayHasKey('design_type', $task->meta_json);
            $this->assertNull($task->meta_json['design_type']);
        }
        $normal = new AnalyzeVisualReferenceJob($first->id);
        $this->assertSame(2, unserialize(serialize($normal))->tries);
        $this->assertFalse(property_exists($normal, 'maxAttempts'));
    }

    /** CHỨC NĂNG: Kiểm tra tranh khóa. INPUT: Khóa đang bị giữ. OUTPUT: Lệnh báo lỗi và không xếp hàng. */
    public function test_concurrent_run(): void
    {
        $this->reference();
        $lock = Cache::lock(VisualIngredientReanalysisService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $this->artisan(self::COMMAND, ['--category' => 'typography', '--run' => true, '--limit' => 1])
                ->expectsOutputToContain('Không lấy được khóa')->assertFailed();
            $this->assertTrue($lock->isOwnedByCurrentProcess());
            $this->assertDatabaseCount('system_task_runs', 0);
            Queue::assertNothingPushed();
        } finally {
            $lock->release();
        }
    }

    /** CHỨC NĂNG: Giả lập lỗi gửi. INPUT: Hàng đợi từ chối job. OUTPUT: Ném lại lỗi, ảnh có thể chạy lại. */
    public function test_dispatch_failure(): void
    {
        $ref = $this->reference();
        $error = new RuntimeException('Lỗi hàng đợi');
        Bus::shouldReceive('dispatch')->once()->andThrow($error);
        try {
            $this->service->dispatch(null, 1);
            $this->fail('Phải ném lỗi gửi job.');
        } catch (RuntimeException $e) {
            $this->assertSame($error, $e);
        }
        $this->assertDatabaseHas('system_task_runs', [
            'taskable_id' => (string) $ref->id, 'status' => 'failed', 'error_code' => 'dispatch_failed',
        ]);
        $this->assertSame([$ref->id], $this->service->preview()['ids']);
        $this->assertTrue(Cache::lock(VisualIngredientReanalysisService::LOCK_KEY, 10)->get(fn () => true));
    }

    /** CHỨC NĂNG: Giả lập lỗi phân tích. INPUT: Ảnh có DNA chung cũ. OUTPUT: Bản cũ vẫn mới nhất và chưa stale. */
    public function test_analysis_failure(): void
    {
        $this->reference(['ingredient_category' => 'background_texture']);
        $ref = $this->reference();
        $old = $this->analysis($ref, ['ingredient_dna_json' => null, 'raw_dna_json' => ['style_summary' => 'Cũ']]);
        $result = $this->service->dispatch('typography', 1);
        $job = Queue::pushed(AnalyzeVisualReferenceJob::class)->sole();
        $this->assertSame($ref->id, $job->visualReferenceId);
        $this->assertSame($result['task_run_ids'][$ref->id], $job->taskRunId);
        $this->mock(VisualStyleAnalyzerService::class)->shouldReceive('analyzeReferenceV2')
            ->once()->andThrow(new RuntimeException('Lỗi phân tích'));
        try {
            $this->app->call([$job, 'handle']);
            $this->fail('Job phải báo lỗi phân tích.');
        } catch (RuntimeException $e) {
            $this->assertSame('Lỗi phân tích', $e->getMessage());
        }
        $this->assertDatabaseHas('system_task_runs', ['id' => $job->taskRunId, 'status' => 'failed']);
        $this->assertSame('failed', $ref->fresh()->status);
        $this->assertFalse($old->fresh()->is_stale);
        $this->assertSame($old->id, $ref->fresh()->latestAnalysis->id);
        $this->assertSame($old->raw_dna_json, $old->fresh()->raw_dna_json);
    }

    /** CHỨC NĂNG: Giữ DNA khi lần giải mã mới hỏng do đổi vùng cắt. INPUT: Bản cũ và bản stale mới hơn. OUTPUT: Vẫn lấy bản cũ. */
    public function test_stale_run_does_not_hide_valid_dna(): void
    {
        $ref = $this->reference();
        $this->analysis($ref);
        $valid = $this->analysis($ref);
        $this->analysis($ref, ['is_stale' => true]);

        $this->assertSame($valid->id, $ref->fresh()->latestAnalysis?->id);
        $this->assertSame($valid->id, VisualReference::query()->with('latestAnalysis')->find($ref->id)->latestAnalysis?->id);

        $ref->analyses()->update(['is_stale' => true]);
        $this->assertNull($ref->fresh()->latestAnalysis);
    }

    /** CHỨC NĂNG: Tạo chất liệu. INPUT: Thuộc tính thay thế. OUTPUT: Ảnh dùng chung có revision 2. */
    private function reference(array $changes = []): VisualReference
    {
        return VisualReference::query()->create($changes + [
            'media_asset_id' => $this->assetId, 'ingredient_category' => 'typography', 'revision' => 2,
        ]);
    }

    /** CHỨC NĂNG: Tạo DNA. INPUT: Ảnh và dữ liệu thay thế. OUTPUT: Bản phân tích trong kho thử nghiệm. */
    private function analysis(VisualReference $ref, array $changes = []): VisualReferenceAnalysis
    {
        return $ref->analyses()->create($changes + [
            'reference_revision' => $ref->revision,
            'ingredient_category' => $ref->ingredient_category,
            'ingredient_dna_json' => ['schema_version' => '1.0', 'fields' => ['weight' => 'bold']],
        ]);
    }

    /** CHỨC NĂNG: Tạo lịch sử. INPUT: Ảnh, trạng thái, tuổi và tùy chỉnh. OUTPUT: Một dòng tiến trình. */
    private function task(VisualReference $ref, string $status, int $hours = 0, array $changes = []): void
    {
        DB::table('system_task_runs')->insert($changes + [
            'id' => (string) str()->uuid(), 'dedupe_key' => uniqid('test', true), 'module' => 'visualstyle',
            'task_type' => 'visual_style.analyze_v2', 'title' => 'Giải mã thử', 'status' => $status,
            'taskable_type' => VisualReference::class, 'taskable_id' => (string) $ref->id,
            'updated_at' => now()->subHours($hours),
        ]);
    }
}
