<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\CoreAi\DTOs\AiSpeechRequest;
use Modules\CoreAi\DTOs\AiSpeechResponse;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\DTOs\AiTranscribeRequest;
use Modules\CoreAi\DTOs\AiTranscribeResponse;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\AiUsageLog;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Jobs\GenerateVisualExplorationVariantJob;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Exploration\VisualExplorationGenerationService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test luồng tạo ảnh chạy nền theo cơ chế "làn"
 * cho bộ nhiều phương án (`VisualExplorationGenerationService` &
 * `GenerateVisualExplorationVariantJob`).
 * =====================================================================
 */
class VisualExplorationGenerationServiceTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedMediaDisks();
        config([
            'visualstyle.exploration.queue'                => 'ai-media',
            'visualstyle.exploration.max_concurrency'      => 2,
            'visualstyle.exploration.job_timeout'          => 180,
            'visualstyle.exploration.max_reference_images' => 3,
            'visualstyle.exploration.folder'               => 'visual-explorations',
            'visualstyle.analysis.max_reference_bytes'     => 8 * 1024 * 1024,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    /**
     * Case 1: Queue::fake(), 4 variant, concurrency 2 -> đúng 2 job trên đúng queue,
     * 2 generating, 2 queued; gọi requestGeneration lần nữa -> ném lỗi, không thêm job.
     */
    public function test_request_generation_dispatches_bounded_lanes_and_blocks_duplicate_request(): void
    {
        Queue::fake();

        [$pack] = $this->createPackWithVariants(4);
        $service = app(VisualExplorationGenerationService::class);

        $task = $service->requestGeneration($pack);

        Queue::assertPushedOn('ai-media', GenerateVisualExplorationVariantJob::class);
        Queue::assertPushed(GenerateVisualExplorationVariantJob::class, 2);
        Queue::assertPushed(GenerateVisualExplorationVariantJob::class, function (GenerateVisualExplorationVariantJob $job): bool {
            return $job->tries === 1 && $job->timeout === 180;
        });

        $pack->refresh();
        $this->assertSame(VisualExplorationPackStatus::Generating, $pack->status);
        $this->assertSame($task->id, $pack->task_run_id);

        $statuses = $pack->variants()->pluck('status')->map(fn ($s) => $s->value)->countBy()->all();
        $this->assertSame(2, $statuses[VisualExplorationVariantStatus::Generating->value] ?? 0);
        $this->assertSame(2, $statuses[VisualExplorationVariantStatus::Queued->value] ?? 0);

        try {
            $service->requestGeneration($pack);
            $this->fail('Kỳ vọng ném InvalidArgumentException khi bộ phương án đang tạo ảnh.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Bộ phương án này đang tạo ảnh.', $e->getMessage());
        }

        Queue::assertPushed(GenerateVisualExplorationVariantJob::class, 2);
    }

    /**
     * Case 2: Chạy hết với queue.default=sync -> 4 ảnh, gateway gọi đúng 4 lần,
     * pack Ready, task completed, prompt/negative/tỷ lệ gửi đúng.
     */
    public function test_full_sync_generation_creates_all_images_and_completes_task(): void
    {
        config(['queue.default' => 'sync']);

        /** @var list<AiImageRequest> $captured */
        $captured = [];
        $this->bindFakeImageGateway(function (AiImageRequest $req, int $call) use (&$captured): AiImageResponse {
            $captured[] = $req;

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary(16, 12, 40 * $call, 80, 160)]],
                remoteModelId: 'imagen-test',
                providerKey: 'gemini-test',
            );
        });

        [$pack, $variants] = $this->createPackWithVariants(4, ['aspect_ratio' => '4:3']);
        $service = app(VisualExplorationGenerationService::class);

        $task = $service->requestGeneration($pack);

        $this->assertCount(4, $captured);
        foreach ($captured as $idx => $req) {
            $this->assertSame($variants[$idx]->compiled_prompt_text, $req->prompt);
            $this->assertSame($variants[$idx]->negative_prompt_text, $req->negativePrompt);
            $this->assertSame('4:3', $req->aspectRatio);
            $this->assertSame('visual_style', $req->module);
            $this->assertSame('visual_exploration_variant', $req->operation);
        }

        $pack->refresh();
        $task->refresh();

        $this->assertSame(VisualExplorationPackStatus::Ready, $pack->status);
        $this->assertSame(4, $pack->generation_attempts);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $task->status);
        $this->assertSame(100, $task->progress);
        $this->assertSame('Đã xử lý 4/4 ảnh', $task->meta_json['last_message'] ?? null);

        $mediaIds = [];
        foreach ($pack->variants()->get() as $variant) {
            $this->assertSame(VisualExplorationVariantStatus::Ready, $variant->status);
            $this->assertNotNull($variant->media_asset_id);
            $this->assertNotNull($variant->ai_run_id);
            $this->assertNull($variant->error_message);
            $mediaIds[] = $variant->media_asset_id;
        }
        $this->assertCount(4, array_unique($mediaIds));
    }

    /**
     * Case 3: 1 variant lỗi -> pack Partial, 3 cái Ready, có error_message;
     * tạo lại riêng variant đó -> chỉ gọi AI thêm 1 lần, pack Ready.
     */
    public function test_partial_failure_and_single_variant_regeneration(): void
    {
        config(['queue.default' => 'sync']);

        $calls = 0;
        $this->bindFakeImageGateway(function (AiImageRequest $req, int $call) use (&$calls): AiImageResponse {
            $calls++;
            if ($calls === 2) {
                throw new RuntimeException('Provider quá tải tạm thời cho phương án B');
            }

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary(16, 12, 20 * $call, 120, 90)]],
                remoteModelId: 'imagen-test',
                providerKey: 'gemini-test',
            );
        });

        [$pack, $variants] = $this->createPackWithVariants(4);
        $service = app(VisualExplorationGenerationService::class);

        $firstTask = $service->requestGeneration($pack);
        $pack->refresh();
        $firstTask->refresh();

        $this->assertSame(4, $calls);
        $this->assertSame(VisualExplorationPackStatus::Partial, $pack->status);
        $this->assertSame(SystemTaskRun::STATUS_PARTIAL, $firstTask->status);

        $failedVariant = $variants[1]->fresh();
        $this->assertSame(VisualExplorationVariantStatus::Failed, $failedVariant->status);
        $this->assertStringContainsString('Provider quá tải tạm thời', (string) $failedVariant->error_message);
        $this->assertSame(3, $pack->variants()->where('status', VisualExplorationVariantStatus::Ready->value)->count());

        // Tạo lại riêng biến thể lỗi -> chỉ gọi AI thêm đúng 1 lần.
        $retryTask = $service->requestGeneration($pack, [$failedVariant->id]);
        $pack->refresh();
        $retryTask->refresh();
        $failedVariant->refresh();

        $this->assertSame(5, $calls);
        $this->assertSame(VisualExplorationPackStatus::Ready, $pack->status);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $retryTask->status);
        $this->assertSame(VisualExplorationVariantStatus::Ready, $failedVariant->status);
        $this->assertNull($failedVariant->error_message);
        $this->assertNotNull($failedVariant->media_asset_id);
    }

    /**
     * Case 4: Tất cả variant lỗi -> pack Failed, task failed.
     */
    public function test_all_variants_fail_marks_pack_and_task_failed(): void
    {
        config(['queue.default' => 'sync']);

        $this->bindFakeImageGateway(function (): AiImageResponse {
            return new AiImageResponse(images: []);
        });

        [$pack] = $this->createPackWithVariants(3);
        $service = app(VisualExplorationGenerationService::class);

        $task = $service->requestGeneration($pack);
        $pack->refresh();
        $task->refresh();

        $this->assertSame(VisualExplorationPackStatus::Failed, $pack->status);
        $this->assertSame(SystemTaskRun::STATUS_FAILED, $task->status);
        $this->assertSame('visual_exploration_failed', $task->error_code);
        $this->assertSame(3, $pack->variants()->where('status', VisualExplorationVariantStatus::Failed->value)->count());
    }

    /**
     * Case 5: Chạy lại job cũ của variant đã Ready -> không gọi AI.
     * handleJobFailure -> variant Failed và làn đi tiếp sang variant queued kế tiếp.
     */
    public function test_stale_job_is_ignored_and_handle_job_failure_advances_lane(): void
    {
        Queue::fake();

        $calls = 0;
        $this->bindFakeImageGateway(function () use (&$calls): AiImageResponse {
            $calls++;

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
            );
        });

        [$pack, $variants] = $this->createPackWithVariants(3);
        $service = app(VisualExplorationGenerationService::class);

        config(['visualstyle.exploration.max_concurrency' => 1]);
        $task = $service->requestGeneration($pack);

        // Biến thể A đang generating, B và C đang queued.
        $variantA = $variants[0]->fresh();
        $variantB = $variants[1]->fresh();
        $this->assertSame(VisualExplorationVariantStatus::Generating, $variantA->status);
        $this->assertSame(VisualExplorationVariantStatus::Queued, $variantB->status);

        // Giả lập job cũ cho variant đã Ready -> không gọi AI.
        $variants[2]->update(['status' => VisualExplorationVariantStatus::Ready]);
        $service->generateVariant($variants[2]->id, $task->id);
        $this->assertSame(0, $calls);

        // Giả lập job cũ với task_run_id khác -> không gọi AI.
        $service->generateVariant($variantA->id, 'stale-task-run-id');
        $this->assertSame(0, $calls);

        // Giả lập timeout/chết worker cho biến thể A -> A thành Failed, làn đi tiếp giành B.
        $service->handleJobFailure($variantA->id, $task->id, new RuntimeException('Job timed out'));

        $variantA->refresh();
        $variantB->refresh();

        $this->assertSame(VisualExplorationVariantStatus::Failed, $variantA->status);
        $this->assertSame('Job timed out', $variantA->error_message);
        $this->assertSame(VisualExplorationVariantStatus::Generating, $variantB->status);
        Queue::assertPushed(GenerateVisualExplorationVariantJob::class, 2);
    }

    /**
     * Case 6: Hủy task giữa chừng -> không gọi AI thêm, pack không kẹt ở Generating,
     * task giữ nguyên trạng thái cancelled.
     */
    public function test_cancelling_task_midway_stops_ai_calls_and_unblocks_pack(): void
    {
        config(['queue.default' => 'sync']);

        $calls = 0;
        $tracker = app(TaskTrackerContract::class);
        [$pack, $variants] = $this->createPackWithVariants(4);

        $this->bindFakeImageGateway(function () use (&$calls, $pack, $tracker): AiImageResponse {
            $calls++;
            if ($calls === 1) {
                $pack->refresh();
                $tracker->cancel((string) $pack->task_run_id);
            }

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
            );
        });

        $service = app(VisualExplorationGenerationService::class);
        $task = $service->requestGeneration($pack);

        $pack->refresh();
        $task->refresh();

        $this->assertSame(1, $calls);
        $this->assertSame(SystemTaskRun::STATUS_CANCELLED, $task->status);
        $this->assertNotSame(VisualExplorationPackStatus::Generating, $pack->status);
        $this->assertSame(VisualExplorationPackStatus::Ready, $pack->status);
        $this->assertSame(VisualExplorationVariantStatus::Ready, $variants[0]->fresh()->status);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variants[1]->fresh()->status);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variants[2]->fresh()->status);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variants[3]->fresh()->status);
    }

    /**
     * Case 7: Ảnh tham chiếu — allow_image_gen_ref=false, đã thu hồi, có crop -> không gửi;
     * ảnh được phép -> gửi base64 và không trùng lặp.
     */
    public function test_reference_image_filtering_and_base64_attachment(): void
    {
        config(['queue.default' => 'sync']);

        $allowedBinary = $this->pngBinary(20, 14, 15, 180, 90);
        $disallowedRef = $this->createVisualReference($this->pngBinary(12, 12, 10, 10, 10), [
            'allow_image_gen_ref' => false,
            'status'              => VisualReference::STATUS_READY,
        ]);
        $revokedRef = $this->createVisualReference($this->pngBinary(12, 12, 50, 50, 50), [
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_REVOKED,
        ]);
        $croppedRef = $this->createVisualReference($this->pngBinary(12, 12, 90, 90, 90), [
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
            'crop_rect_json'      => ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5],
        ]);
        $allowedRef = $this->createVisualReference($allowedBinary, [
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
            'crop_rect_json'      => null,
        ]);

        /** @var AiImageRequest|null $capturedReq */
        $capturedReq = null;
        $this->bindFakeImageGateway(function (AiImageRequest $req) use (&$capturedReq): AiImageResponse {
            $capturedReq = $req;

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
            );
        });

        [$pack, $variants] = $this->createPackWithVariants(1);
        $variants[0]->update([
            'dna_sources_json' => [
                'typography'   => "ref:{$disallowedRef->id}",
                'color_mood'   => "ref:{$revokedRef->id}",
                'decoration'   => "ref:{$croppedRef->id}",
                'illustration' => "ref:{$allowedRef->id}",
                'composition'  => "ref:{$allowedRef->id}", // trùng -> phải bỏ trùng
            ],
        ]);

        $service = app(VisualExplorationGenerationService::class);
        $service->requestGeneration($pack);

        $this->assertNotNull($capturedReq);
        $this->assertCount(1, $capturedReq->referenceImages);
        $this->assertSame('image/png', $capturedReq->referenceImages[0]['mime']);
        $this->assertSame(base64_encode($allowedBinary), $capturedReq->referenceImages[0]['data']);
        $this->assertStringContainsString('style references only', $capturedReq->prompt);
    }

    /**
     * Case 8: ID variant của pack khác và pack đã Selected -> ném lỗi, không đổi dữ liệu.
     */
    public function test_invalid_variant_owner_and_selected_pack_throw_without_mutation(): void
    {
        Queue::fake();

        [$packA, $variantsA] = $this->createPackWithVariants(2, ['case_id' => 'case-a']);
        [$packB, $variantsB] = $this->createPackWithVariants(1, ['case_id' => 'case-b']);
        $service = app(VisualExplorationGenerationService::class);

        try {
            $service->requestGeneration($packA, [$variantsA[0]->id, $variantsB[0]->id]);
            $this->fail('Kỳ vọng ném lỗi khi truyền variant ID thuộc pack khác.');
        } catch (InvalidArgumentException) {
            // Đạt yêu cầu.
        }

        $this->assertSame(VisualExplorationPackStatus::Planned, $packA->fresh()->status);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variantsA[0]->fresh()->status);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variantsB[0]->fresh()->status);

        $packB->update(['status' => VisualExplorationPackStatus::Selected]);

        try {
            $service->requestGeneration($packB);
            $this->fail('Kỳ vọng ném lỗi khi pack đã Selected.');
        } catch (InvalidArgumentException) {
            // Đạt yêu cầu.
        }

        $this->assertSame(VisualExplorationPackStatus::Selected, $packB->fresh()->status);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variantsB[0]->fresh()->status);

        // Thiếu compiled_prompt_text -> ném lỗi, không bỏ qua im lặng.
        $variantsA[0]->update(['compiled_prompt_text' => '   ']);
        try {
            $service->requestGeneration($packA, [$variantsA[0]->id]);
            $this->fail('Kỳ vọng ném lỗi khi biến thể thiếu compiled_prompt_text.');
        } catch (InvalidArgumentException) {
            // Đạt yêu cầu.
        }

        $this->assertSame(VisualExplorationPackStatus::Planned, $packA->fresh()->status);
        $this->assertSame(VisualExplorationVariantStatus::Planned, $variantsA[0]->fresh()->status);
        Queue::assertNothingPushed();
    }

    /**
     * Case 9: Chi phí cộng dồn nguyên tử từ AiUsageLog theo ai_run_id của từng biến thể.
     */
    public function test_cost_is_accumulated_from_ai_usage_logs_by_ai_run_id(): void
    {
        config(['queue.default' => 'sync']);

        $this->bindFakeImageGateway(function (AiImageRequest $req, int $call): AiImageResponse {
            $runId = 'run-test-' . $call;
            AiUsageLog::create([
                'ai_run_id'          => $runId,
                'provider'           => 'gemini',
                'model'              => 'imagen-3',
                'capability'         => AiUsageLog::CAP_IMAGE,
                'input_units'        => 0,
                'output_units'       => 1,
                'estimated_cost_usd' => 0.045,
            ]);
            // Cộng nhiều dòng cho cùng 1 ai_run_id để xác nhận phép SUM.
            AiUsageLog::create([
                'ai_run_id'          => $runId,
                'provider'           => 'gemini',
                'model'              => 'imagen-3',
                'capability'         => AiUsageLog::CAP_IMAGE,
                'input_units'        => 0,
                'output_units'       => 1,
                'estimated_cost_usd' => 0.005,
            ]);

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary(16, 12, 30 * $call, 60, 120)]],
                remoteModelId: 'imagen-3',
                providerKey: 'gemini',
            );
        });

        [$pack] = $this->createPackWithVariants(2);
        $service = app(VisualExplorationGenerationService::class);

        $service->requestGeneration($pack);
        $pack->refresh();

        $this->assertEqualsWithDelta(0.10, (float) $pack->estimated_cost_usd, 0.00001);
    }

    /**
     * Case A1: Lỗi khi tính chi phí (ví dụ bảng ai_usage_logs lỗi/bị xóa) chỉ ghi warning,
     * biến thể đã có ảnh vẫn giữ trạng thái Ready và không bị lật sang Failed.
     */
    public function test_cost_calculation_failure_keeps_variant_ready_with_image(): void
    {
        config(['queue.default' => 'sync']);

        $this->bindFakeImageGateway(function (): AiImageResponse {
            Schema::dropIfExists('ai_usage_logs');

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
                remoteModelId: 'imagen-test',
                providerKey: 'gemini-test',
            );
        });

        [$pack, $variants] = $this->createPackWithVariants(1);
        $service = app(VisualExplorationGenerationService::class);

        $task = $service->requestGeneration($pack);

        $variant = $variants[0]->fresh();
        $pack->refresh();
        $task->refresh();

        $this->assertSame(VisualExplorationVariantStatus::Ready, $variant->status);
        $this->assertNotNull($variant->media_asset_id);
        $this->assertNull($variant->error_message);
        $this->assertSame(VisualExplorationPackStatus::Ready, $pack->status);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $task->status);
    }

    /**
     * Case A2: Khi pack.task_run_id đổi sang lượt mới trong lúc gateway đang chạy,
     * kết quả của job cũ không được ghi đè vào variant và không dispatch thêm job mới.
     */
    public function test_stale_task_run_result_does_not_overwrite_variant_or_advance_lane(): void
    {
        Queue::fake();
        config(['visualstyle.exploration.max_concurrency' => 1]);

        [$pack, $variants] = $this->createPackWithVariants(2);
        $service = app(VisualExplorationGenerationService::class);

        $oldTask = $service->requestGeneration($pack);
        Queue::assertPushed(GenerateVisualExplorationVariantJob::class, 1);

        $this->bindFakeImageGateway(function () use ($pack): AiImageResponse {
            VisualExplorationPack::query()
                ->whereKey($pack->id)
                ->update(['task_run_id' => 'newer-task-run-id']);

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
            );
        });

        $service = app(VisualExplorationGenerationService::class);
        $service->generateVariant($variants[0]->id, $oldTask->id);

        $variantA = $variants[0]->fresh();
        $variantB = $variants[1]->fresh();

        $this->assertSame(VisualExplorationVariantStatus::Generating, $variantA->status);
        $this->assertNull($variantA->media_asset_id);
        $this->assertNull($variantA->ai_run_id);
        $this->assertSame(VisualExplorationVariantStatus::Queued, $variantB->status);
        Queue::assertPushed(GenerateVisualExplorationVariantJob::class, 1);
    }

    /**
     * Case A3: Hàng đợi ném lỗi khi dispatch -> tất cả variant thành Failed (không kẹt generating),
     * pack thành Failed và task thành failed.
     */
    public function test_queue_dispatch_failure_marks_pack_and_task_failed_without_stuck_variants(): void
    {
        config([
            'queue.default' => 'broken_exploration_queue',
            'queue.connections.broken_exploration_queue' => ['driver' => 'broken_driver'],
        ]);

        [$pack] = $this->createPackWithVariants(3);
        $service = app(VisualExplorationGenerationService::class);

        $task = $service->requestGeneration($pack);

        $pack->refresh();
        $task->refresh();

        $this->assertSame(VisualExplorationPackStatus::Failed, $pack->status);
        $this->assertSame(SystemTaskRun::STATUS_FAILED, $task->status);
        $this->assertSame('visual_exploration_failed', $task->error_code);
        $this->assertSame(0, $pack->variants()->where('status', VisualExplorationVariantStatus::Generating->value)->count());
        $this->assertSame(0, $pack->variants()->where('status', VisualExplorationVariantStatus::Queued->value)->count());
        $this->assertSame(3, $pack->variants()->where('status', VisualExplorationVariantStatus::Failed->value)->count());

        foreach ($pack->variants()->get() as $variant) {
            $this->assertSame('Không đưa được vào hàng đợi tạo ảnh.', $variant->error_message);
        }
    }

    /**
     * Case A4: Pack Generating có task đã cancelled và 1 variant kẹt generating -> requestGeneration chạy được;
     * pack Generating có task vẫn đang active (running) -> vẫn bị từ chối.
     */
    public function test_stuck_generating_pack_recovers_when_task_inactive_but_blocks_when_active(): void
    {
        config(['queue.default' => 'sync']);

        $this->bindFakeImageGateway(fn (): AiImageResponse => new AiImageResponse(
            images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
        ));

        $tracker = app(TaskTrackerContract::class);
        $service = app(VisualExplorationGenerationService::class);

        // 1. Pack Generating với task đã cancelled + 1 variant kẹt generating -> phục hồi và chạy được.
        [$stuckPack, $stuckVariants] = $this->createPackWithVariants(2, ['case_id' => 'case-stuck']);
        $cancelledTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'visual_exploration:stuck:' . uniqid(),
            module: 'visualstyle',
            taskType: 'visual_style.exploration',
            title: 'Task cũ đã hủy',
        ));
        $tracker->cancel($cancelledTask->id);

        $stuckPack->update([
            'status'      => VisualExplorationPackStatus::Generating,
            'task_run_id' => $cancelledTask->id,
        ]);
        $stuckVariants[0]->update(['status' => VisualExplorationVariantStatus::Generating]);

        $newTask = $service->requestGeneration($stuckPack);
        $stuckPack->refresh();
        $newTask->refresh();

        $this->assertNotSame($cancelledTask->id, $newTask->id);
        $this->assertSame(VisualExplorationPackStatus::Ready, $stuckPack->status);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $newTask->status);
        $this->assertSame(2, $stuckPack->variants()->where('status', VisualExplorationVariantStatus::Ready->value)->count());

        // 2. Pack Generating với task vẫn đang chạy (isActive = true) -> từ chối.
        [$activePack] = $this->createPackWithVariants(2, ['case_id' => 'case-active']);
        $runningTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'visual_exploration:active:' . uniqid(),
            module: 'visualstyle',
            taskType: 'visual_style.exploration',
            title: 'Task đang chạy',
        ));
        $tracker->start($runningTask->id);

        $activePack->update([
            'status'      => VisualExplorationPackStatus::Generating,
            'task_run_id' => $runningTask->id,
        ]);

        try {
            $service->requestGeneration($activePack);
            $this->fail('Kỳ vọng ném lỗi khi task của pack vẫn đang active.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Bộ phương án này đang tạo ảnh.', $e->getMessage());
        }
    }

    /**
     * Case 12: Ảnh tham chiếu có `crop_rect_json` hợp lệ được cắt sang JPEG đúng kích thước,
     * không lộ vùng ngoài crop, và hai chất liệu cùng `media_asset_id` nhưng khác vùng cắt vẫn gửi cả hai.
     */
    public function test_valid_cropped_reference_image_is_sent_as_cropped_jpeg_with_expected_dimensions(): void
    {
        config(['queue.default' => 'sync']);

        // Tạo ảnh PNG 100x60: nửa trái đỏ (220, 30, 30), nửa phải xanh (20, 80, 220)
        $canvas = imagecreatetruecolor(100, 60);
        try {
            $red = imagecolorallocate($canvas, 220, 30, 30);
            $blue = imagecolorallocate($canvas, 20, 80, 220);
            imagefilledrectangle($canvas, 0, 0, 49, 59, $red);
            imagefilledrectangle($canvas, 50, 0, 99, 59, $blue);

            ob_start();
            imagepng($canvas);
            $splitBinary = (string) ob_get_clean();
        } finally {
            imagedestroy($canvas);
        }

        $rightCropRef = $this->createVisualReference($splitBinary, [
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
            'crop_rect_json'      => ['x' => 0.5, 'y' => 0.0, 'width' => 0.5, 'height' => 1.0],
        ]);

        // Cùng media_asset_id và cùng vùng cắt -> phải chống trùng
        $sameCropSameAssetRef = VisualReference::create([
            'media_asset_id'      => $rightCropRef->media_asset_id,
            'title'               => 'Duplicate Crop Ref',
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
            'crop_rect_json'      => ['x' => 0.5, 'y' => 0.0, 'width' => 0.5, 'height' => 1.0],
        ]);

        // Cùng media_asset_id nhưng vùng cắt khác (góc trên bên trái 50x30 màu đỏ) -> là ảnh khác, vẫn phải gửi
        $topLeftCropSameAssetRef = VisualReference::create([
            'media_asset_id'      => $rightCropRef->media_asset_id,
            'title'               => 'Different Crop Same Asset Ref',
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
            'crop_rect_json'      => ['x' => 0.0, 'y' => 0.0, 'width' => 0.5, 'height' => 0.5],
        ]);

        /** @var AiImageRequest|null $capturedReq */
        $capturedReq = null;
        $this->bindFakeImageGateway(function (AiImageRequest $req) use (&$capturedReq): AiImageResponse {
            $capturedReq = $req;

            return new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $this->pngBinary()]],
            );
        });

        [$pack, $variants] = $this->createPackWithVariants(1);
        $variants[0]->update([
            'dna_sources_json' => [
                'typography'   => "ref:{$rightCropRef->id}",
                'decoration'   => "ref:{$sameCropSameAssetRef->id}",
                'illustration' => "ref:{$topLeftCropSameAssetRef->id}",
            ],
        ]);

        app(VisualExplorationGenerationService::class)->requestGeneration($pack);

        $this->assertNotNull($capturedReq);
        $this->assertCount(2, $capturedReq->referenceImages);

        // Ảnh 1: nửa phải 50x60 màu xanh dạng JPEG
        $this->assertSame('image/jpeg', $capturedReq->referenceImages[0]['mime']);
        $firstDecoded = base64_decode($capturedReq->referenceImages[0]['data'], true);
        $this->assertIsString($firstDecoded);
        $firstImg = imagecreatefromstring($firstDecoded);
        $this->assertNotFalse($firstImg);
        try {
            $this->assertSame(50, imagesx($firstImg));
            $this->assertSame(60, imagesy($firstImg));
            $rgb = imagecolorat($firstImg, 25, 30);
            $this->assertLessThan(60, ($rgb >> 16) & 0xFF);
            $this->assertGreaterThan(180, $rgb & 0xFF);
        } finally {
            imagedestroy($firstImg);
        }

        // Ảnh 2: góc trên trái 50x30 màu đỏ dạng JPEG (cùng media_asset_id nhưng khác vùng cắt)
        $this->assertSame('image/jpeg', $capturedReq->referenceImages[1]['mime']);
        $secondDecoded = base64_decode($capturedReq->referenceImages[1]['data'], true);
        $this->assertIsString($secondDecoded);
        $secondImg = imagecreatefromstring($secondDecoded);
        $this->assertNotFalse($secondImg);
        try {
            $this->assertSame(50, imagesx($secondImg));
            $this->assertSame(30, imagesy($secondImg));
            $rgb2 = imagecolorat($secondImg, 25, 15);
            $this->assertGreaterThan(180, ($rgb2 >> 16) & 0xFF);
            $this->assertLessThan(60, $rgb2 & 0xFF);
        } finally {
            imagedestroy($secondImg);
        }
    }

    /* =====================================================================
     * Helpers tạo dữ liệu test & giả lập Gateway
     * ===================================================================== */

    /**
     * CHỨC NĂNG: Tạo 1 bộ phương án kèm N biến thể đã có `compiled_prompt_text`.
     * INPUT : int $count, array<string, mixed> $packOverrides.
     * OUTPUT: array{0: VisualExplorationPack, 1: list<VisualExplorationVariant>}.
     */
    private function createPackWithVariants(int $count, array $packOverrides = []): array
    {
        $pack = VisualExplorationPack::create(array_merge([
            'case_id'       => 'case-explore-' . uniqid(),
            'design_type'   => 'sticker',
            'brief_text'    => 'Tem nhãn trà sữa phong cách tối giản',
            'strategy'      => 'balanced_4',
            'variant_count' => $count,
            'aspect_ratio'  => '1:1',
            'status'        => VisualExplorationPackStatus::Planned,
        ], $packOverrides));

        $slots = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        $variants = [];

        for ($i = 0; $i < $count; $i++) {
            $slot = $slots[$i] ?? (string) ($i + 1);
            $variants[] = VisualExplorationVariant::create([
                'pack_id'              => $pack->id,
                'slot_code'            => $slot,
                'branch_case_id'       => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, $slot),
                'label'                => "Phương án {$slot}",
                'angle_key'            => VisualExplorationAngle::BestFit,
                'compiled_prompt_text' => "Prompt biên dịch chi tiết cho phương án {$slot}",
                'negative_prompt_text' => 'watermark, blurry, lowres',
                'status'               => VisualExplorationVariantStatus::Planned,
                'sort_order'           => $i,
            ]);
        }

        return [$pack, $variants];
    }

    /**
     * CHỨC NĂNG: Lưu 1 ảnh PNG thật vào MediaAsset và gắn vào bản ghi VisualReference.
     * INPUT : string $pngBinary, array<string, mixed> $overrides.
     * OUTPUT: VisualReference.
     */
    private function createVisualReference(string $pngBinary, array $overrides = []): VisualReference
    {
        $asset = app(StoreGeneratedMediaAction::class)->executeContent(
            $pngBinary,
            new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: 'Ref test ' . uniqid(),
                folder: 'visual-refs',
                visibility: MediaAsset::VISIBILITY_PUBLIC,
                mime: 'image/png',
                dedupe: false,
            ),
        );

        return VisualReference::create(array_merge([
            'media_asset_id'      => $asset->id,
            'title'               => 'Reference ' . uniqid(),
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
        ], $overrides));
    }

    /**
     * CHỨC NĂNG: Tạo ảnh PNG nhị phân thật bằng GD.
     * INPUT : int $width, int $height, int $red, int $green, int $blue.
     * OUTPUT: string binary PNG.
     */
    private function pngBinary(int $width = 16, int $height = 12, int $red = 120, int $green = 40, int $blue = 200): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, $red, $green, $blue);
        imagefill($image, 0, 0, $color);

        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();
        imagedestroy($image);

        return $binary;
    }

    /**
     * CHỨC NĂNG: Bind fake CoreAiGatewayContract vào container cho test case.
     * INPUT : callable(AiImageRequest, int): AiImageResponse $handler.
     * OUTPUT: void.
     */
    private function bindFakeImageGateway(callable $handler): void
    {
        $fake = new class($handler) implements CoreAiGatewayContract
        {
            private int $calls = 0;

            public function __construct(private readonly mixed $handler) {}

            public function executeStructured(AiStructuredRequest $req): AiStructuredResponse
            {
                throw new RuntimeException('Not implemented in exploration test');
            }

            public function generateImage(AiImageRequest $req): AiImageResponse
            {
                $this->calls++;

                return ($this->handler)($req, $this->calls);
            }

            public function synthesizeSpeech(AiSpeechRequest $req): AiSpeechResponse
            {
                throw new RuntimeException('Not implemented in exploration test');
            }

            public function transcribeAudio(AiTranscribeRequest $req): AiTranscribeResponse
            {
                throw new RuntimeException('Not implemented in exploration test');
            }

            public function lastRun(): object
            {
                return (object) ['id' => 'run-test-' . $this->calls];
            }
        };

        $this->app->instance(CoreAiGatewayContract::class, $fake);
    }
}
