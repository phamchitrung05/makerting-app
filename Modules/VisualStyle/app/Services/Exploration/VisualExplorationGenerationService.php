<?php

namespace Modules\VisualStyle\Services\Exploration;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\Media\Actions\GenerateAiPreviewImagesAction;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\AiUsageLog;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Adapters\VisualStyleExplorationTaskCenterAdapter;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối tạo ảnh chạy nền cho các biến thể của một
 * `VisualExplorationPack` — tiếp nhận yêu cầu, thực thi tạo từng ảnh qua
 * `CoreAiGatewayContract`, lưu `MediaAsset`, cộng chi phí và ủy quyền
 * điều phối làn cho `VisualExplorationLaneCoordinator`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct()         : nhận gateway, Media, TaskCenter, collector và bộ điều phối làn.
 * - requestGeneration()    : kiểm tra điều kiện, giải phóng lượt kẹt, xếp hàng & mở làn.
 * - generateVariant()      : gọi AI tạo 1 ảnh, lưu Media, chốt kết quả có điều kiện, cộng chi phí.
 * - handleJobFailure()     : xử lý job chết/timeout bằng `settleVariant` và đi tiếp làn.
 * - resolveTargetVariants(): chọn và kiểm tra danh sách biến thể hợp lệ.
 * - recordVariantCost()    : cộng chi phí nguyên tử từ `AiUsageLog` (chỉ ghi log khi lỗi).
 * - truncateErrorMessage() : chuẩn hóa thông báo lỗi tối đa 500 ký tự UTF-8.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: pack/variant và task. OUTPUT: ảnh lưu qua Media, trạng thái và chi phí tạo ảnh.
 * =====================================================================
 */
class VisualExplorationGenerationService
{
    private const MAX_ERROR_LENGTH = 500;

    /** Có nhà cung cấp dùng chế độ sửa ảnh khi có ảnh tham chiếu, nên phải dặn rõ để không chép nguyên ảnh mẫu. */
    private const REFERENCE_NOTICE = 'ATTACHED IMAGES: style references only. Create a new design; do not reproduce their text, logos, people or full layout.';

    /** CHỨC NĂNG: Nhận phụ thuộc DI. INPUT: các dịch vụ tạo ảnh. OUTPUT: service điều phối. */
    public function __construct(
        private readonly CoreAiGatewayContract $gateway,
        private readonly GenerateAiPreviewImagesAction $imageModelResolver,
        private readonly StoreGeneratedMediaAction $mediaStore,
        private readonly TaskTrackerContract $taskTracker,
        private readonly VisualExplorationReferenceImageCollector $referenceCollector,
        private readonly VisualExplorationLaneCoordinator $lanes,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Yêu cầu tạo ảnh nền cho bộ phương án hoặc danh sách biến thể chỉ định.
     * =====================================================================
     * INPUT : VisualExplorationPack $pack, ?array<int, int|string> $variantIds, ?int $userId.
     * OUTPUT: SystemTaskRun.
     * SIDE EFFECT: xếp hàng variant, tạo SystemTaskRun, chuyển pack Generating, mở làn job.
     * EXCEPTION/TRANSACTION: DB::transaction khóa pack; ném InvalidArgumentException khi sai điều kiện.
     * =====================================================================
     */
    public function requestGeneration(
        VisualExplorationPack $pack,
        ?array $variantIds = null,
        ?int $userId = null,
    ): SystemTaskRun {
        $this->imageModelResolver->resolveUsableImageModel($pack->image_model_id);

        [$packId, $taskRun, $targetCount] = DB::transaction(function () use ($pack, $variantIds, $userId): array {
            $lockedPack = VisualExplorationPack::query()->whereKey($pack->id)->lockForUpdate()->first();
            if ($lockedPack === null) {
                throw new InvalidArgumentException('Không tìm thấy bộ phương án.');
            }

            if ($lockedPack->status === VisualExplorationPackStatus::Selected) {
                throw new InvalidArgumentException('Bộ phương án này đã chốt mẫu, không thể tạo ảnh.');
            }

            if ($lockedPack->status === VisualExplorationPackStatus::Generating) {
                $existingTask = $lockedPack->task_run_id !== null
                    ? $this->lanes->findTaskRun((string) $lockedPack->task_run_id)
                    : null;

                if ($existingTask !== null && $existingTask->isActive()) {
                    throw new InvalidArgumentException('Bộ phương án này đang tạo ảnh.');
                }

                // Giải phóng các biến thể kẹt của lượt tạo trước đã chết/hủy trước khi chọn biến thể mới.
                VisualExplorationVariant::query()
                    ->where('pack_id', $lockedPack->id)
                    ->whereIn('status', [
                        VisualExplorationVariantStatus::Queued->value,
                        VisualExplorationVariantStatus::Generating->value,
                    ])
                    ->update([
                        'status'        => VisualExplorationVariantStatus::Failed->value,
                        'error_message' => 'Lượt tạo trước bị gián đoạn.',
                    ]);
            }

            if ($lockedPack->image_model_id !== $pack->image_model_id) {
                $this->imageModelResolver->resolveUsableImageModel($lockedPack->image_model_id);
            }

            $targetIds = $this->resolveTargetVariants($lockedPack, $variantIds)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();

            VisualExplorationVariant::query()->whereIn('id', $targetIds)->update([
                'status'        => VisualExplorationVariantStatus::Queued->value,
                'error_message' => null,
            ]);

            $taskRun = $this->taskTracker->create(new CreateTaskRunDto(
                dedupeKey: sprintf('visual_exploration:%d:%s', $lockedPack->id, (string) Str::uuid()),
                module: VisualStyleExplorationTaskCenterAdapter::MODULE,
                taskType: VisualStyleExplorationTaskCenterAdapter::TASK_TYPE,
                title: Str::limit('Tạo ảnh nhiều phương án — ' . $lockedPack->case_id, 200, ''),
                taskableType: VisualExplorationPack::class,
                taskableId: (string) $lockedPack->id,
                initiatedBy: $userId ?? $lockedPack->created_by,
                meta: [
                    'pack_id'      => $lockedPack->id,
                    'case_id'      => $lockedPack->case_id,
                    'total'        => count($targetIds),
                    'target_ids'   => $targetIds,
                    'completed'    => 0,
                    'succeeded'    => 0,
                    'failed'       => 0,
                    'aspect_ratio' => $lockedPack->aspect_ratio,
                ],
            ));

            $lockedPack->update([
                'task_run_id' => $taskRun->id,
                'status'      => VisualExplorationPackStatus::Generating,
            ]);

            return [$lockedPack->id, $taskRun, count($targetIds)];
        });

        $this->lanes->startLanes($packId, $taskRun->id, $targetCount);

        return $taskRun->refresh();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh 1 ảnh cho biến thể, chỉ dẫn vai trò từng ảnh mẫu (gọi từ Queue Job).
     * =====================================================================
     * INPUT : int $variantId, string $taskRunId. OUTPUT: void.
     * SIDE EFFECT: tăng attempts, gọi AI, lưu MediaAsset, chốt variant có điều kiện,
     *              cộng chi phí an toàn và đi tiếp làn.
     * EXCEPTION/TRANSACTION: tự bắt mọi Throwable, không ném tiếp để tránh retry.
     * =====================================================================
     */
    public function generateVariant(int $variantId, string $taskRunId): void
    {
        $variant = VisualExplorationVariant::query()->with('pack')->find($variantId);
        $pack = $variant?->pack;
        if (
            $variant === null
            || $pack === null
            || $variant->status !== VisualExplorationVariantStatus::Generating
            || $pack->status !== VisualExplorationPackStatus::Generating
            || $pack->task_run_id !== $taskRunId
        ) {
            return;
        }

        $taskRun = $this->lanes->findTaskRun($taskRunId);
        if ($taskRun !== null && $taskRun->status === SystemTaskRun::STATUS_CANCELLED) {
            $this->lanes->releaseCancelled($pack->id, $taskRunId, $variant->id);

            return;
        }
        if ($taskRun !== null && $taskRun->status === SystemTaskRun::STATUS_QUEUED) {
            $this->taskTracker->start($taskRunId);
        }

        VisualExplorationPack::query()->whereKey($pack->id)->increment('generation_attempts');

        $aiRunId = null;
        $succeeded = false;
        $settled = false;

        try {
            $prompt = trim((string) ($variant->compiled_prompt_text ?? ''));
            if ($prompt === '') {
                throw new RuntimeException('Biến thể chưa có prompt biên dịch để tạo ảnh.');
            }

            $aiModel = $this->imageModelResolver->resolveUsableImageModel($pack->image_model_id);
            $providerKey = $aiModel?->provider?->key;
            $remoteModelId = $aiModel?->remote_model_id;
            $negativePrompt = trim((string) ($variant->negative_prompt_text ?? ''));

            $collectedRefs = $this->referenceCollector->collectWithRoles($variant);
            $referenceImages = array_map(static fn (array $ref): array => [
                'mime' => $ref['mime'], 'data' => $ref['data'],
            ], $collectedRefs);
            if ($collectedRefs !== []) {
                $prompt .= "\n\n" . self::REFERENCE_NOTICE;
                foreach ($collectedRefs as $index => $ref) {
                    $prompt .= sprintf("\n- Image %d [%s]: %s", $index + 1, $ref['role'], $ref['instruction']);
                }
            }

            $response = $this->gateway->generateImage(new AiImageRequest(
                prompt: $prompt,
                negativePrompt: $negativePrompt !== '' ? $negativePrompt : null,
                aspectRatio: (string) ($pack->aspect_ratio ?: '1:1'),
                referenceImages: $referenceImages,
                options: [],
                providerKey: $providerKey,
                modelId: $remoteModelId,
                module: 'visual_style',
                operation: 'visual_exploration_variant',
            ));

            $lastRun = method_exists($this->gateway, 'lastRun') ? $this->gateway->lastRun() : null;
            $aiRunId = ($lastRun !== null && isset($lastRun->id) && (string) $lastRun->id !== '')
                ? (string) $lastRun->id
                : null;

            $firstImage = $response->images[0] ?? null;
            $binary = is_array($firstImage) ? (string) ($firstImage['data'] ?? '') : '';
            if ($binary === '') {
                throw new RuntimeException('Model AI không trả về dữ liệu ảnh hợp lệ.');
            }

            $mime = is_array($firstImage) && ! empty($firstImage['mime']) ? (string) $firstImage['mime'] : 'image/png';
            $title = trim((string) ($variant->label ?? '')) ?: "Phương án {$variant->slot_code}";

            $asset = $this->mediaStore->executeContent($binary, new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: $title,
                folder: (string) config('visualstyle.exploration.folder', 'visual-explorations'),
                visibility: MediaAsset::VISIBILITY_PUBLIC,
                createdBy: $pack->created_by,
                source: 'visual_exploration',
                meta: [
                    'pack_id'    => $pack->id,
                    'variant_id' => $variant->id,
                    'slot_code'  => $variant->slot_code,
                    'ai_run_id'  => $aiRunId,
                    'provider'   => $response->providerKey ?? $providerKey,
                    'model'      => $response->remoteModelId ?? $remoteModelId,
                ],
                // Phải đặt tên rõ: file tạm trên Windows có đuôi .tmp, để tự đoán thì ảnh gốc không mở xem được.
                fileName: sprintf('phuong-an-%d-%s.%s', $pack->id, strtolower($variant->slot_code), match ($mime) {
                    'image/jpeg' => 'jpg',
                    'image/webp' => 'webp',
                    default      => 'png',
                }),
                mime: $mime,
                dedupe: false,
            ));

            $settled = $this->lanes->settleVariant($variant->id, $taskRunId, [
                'status'         => VisualExplorationVariantStatus::Ready->value,
                'media_asset_id' => $asset->id,
                'ai_run_id'      => $aiRunId,
                'error_message'  => null,
            ]);
            $succeeded = $settled;
        } catch (Throwable $e) {
            $message = $this->truncateErrorMessage($e->getMessage());
            $settled = $this->lanes->settleVariant($variant->id, $taskRunId, [
                'status'        => VisualExplorationVariantStatus::Failed->value,
                'error_message' => $message,
            ]);

            if ($settled) {
                Log::warning('VisualExploration variant image generation failed', [
                    'pack_id'     => $pack->id,
                    'variant_id'  => $variant->id,
                    'slot_code'   => $variant->slot_code,
                    'task_run_id' => $taskRunId,
                    'error'       => $message,
                ]);
            }
        }

        if (! $settled) {
            return;
        }

        if ($succeeded) {
            $this->recordVariantCost($pack->id, $variant->id, $aiRunId);
        }

        $this->lanes->advanceLane($pack->id, $taskRunId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xử lý khi job chết/timeout — chỉ đánh Failed khi đúng lượt
     * chạy hiện tại rồi đi tiếp làn.
     * =====================================================================
     * INPUT : int $variantId, string $taskRunId, ?Throwable $e. OUTPUT: void.
     * SIDE EFFECT: cập nhật variant failed, ghi Log::warning và đi tiếp làn.
     * =====================================================================
     */
    public function handleJobFailure(int $variantId, string $taskRunId, ?Throwable $e): void
    {
        $variant = VisualExplorationVariant::query()->with('pack')->find($variantId);
        if ($variant === null || $variant->pack === null) {
            return;
        }

        $message = $this->truncateErrorMessage(
            $e?->getMessage() ?: 'Tác vụ tạo ảnh bị gián đoạn hoặc quá thời gian xử lý.',
        );

        $settled = $this->lanes->settleVariant($variant->id, $taskRunId, [
            'status'        => VisualExplorationVariantStatus::Failed->value,
            'error_message' => $message,
        ]);

        if (! $settled) {
            return;
        }

        Log::warning('VisualExploration variant job failed externally', [
            'pack_id'     => $variant->pack->id,
            'variant_id'  => $variant->id,
            'slot_code'   => $variant->slot_code,
            'task_run_id' => $taskRunId,
            'error'       => $message,
        ]);

        $this->lanes->advanceLane($variant->pack->id, $taskRunId);
    }

    /** Chọn danh sách biến thể hợp lệ cho lượt tạo và bắt buộc có `compiled_prompt_text`. */
    private function resolveTargetVariants(VisualExplorationPack $pack, ?array $variantIds): Collection
    {
        if ($variantIds === null) {
            $targets = VisualExplorationVariant::query()
                ->where('pack_id', $pack->id)
                ->whereIn('status', [
                    VisualExplorationVariantStatus::Planned->value,
                    VisualExplorationVariantStatus::Failed->value,
                ])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
        } else {
            $normalizedIds = [];
            foreach ($variantIds as $rawId) {
                $id = is_numeric($rawId) ? (int) $rawId : 0;
                if ($id <= 0) {
                    throw new InvalidArgumentException('Danh sách biến thể chứa ID không hợp lệ.');
                }
                $normalizedIds[$id] = $id;
            }
            if ($normalizedIds === []) {
                throw new InvalidArgumentException('Vui lòng chọn ít nhất một phương án để tạo ảnh.');
            }
            $targets = VisualExplorationVariant::query()
                ->where('pack_id', $pack->id)
                ->whereIn('id', array_values($normalizedIds))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
            if ($targets->count() !== count($normalizedIds)) {
                throw new InvalidArgumentException('Danh sách phương án chứa biến thể không thuộc bộ phương án này.');
            }
        }

        if ($targets->isEmpty()) {
            throw new InvalidArgumentException('Không có phương án nào hợp lệ để tạo ảnh.');
        }

        foreach ($targets as $variant) {
            if (trim((string) ($variant->compiled_prompt_text ?? '')) === '') {
                throw new InvalidArgumentException("Phương án {$variant->slot_code} chưa có prompt biên dịch (compiled_prompt_text).");
            }
        }

        return $targets;
    }

    /** Cộng nguyên tử chi phí từ `AiUsageLog` theo `ai_run_id`; lỗi chỉ ghi `Log::warning`. */
    private function recordVariantCost(int $packId, int $variantId, ?string $aiRunId): void
    {
        if ($aiRunId === null || $aiRunId === '') {
            return;
        }

        try {
            $cost = (float) AiUsageLog::query()->where('ai_run_id', $aiRunId)->sum('estimated_cost_usd');
            if ($cost > 0) {
                VisualExplorationPack::query()->whereKey($packId)->increment('estimated_cost_usd', $cost);
            }
        } catch (Throwable $e) {
            Log::warning('VisualExploration failed to accumulate AI usage cost', [
                'pack_id'    => $packId,
                'variant_id' => $variantId,
                'ai_run_id'  => $aiRunId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /** Chuẩn hóa và cắt thông báo lỗi tối đa 500 ký tự UTF-8. */
    private function truncateErrorMessage(?string $message): string
    {
        $cleaned = trim((string) ($message ?? ''));
        if ($cleaned === '') {
            return 'Không thể tạo ảnh cho phương án này.';
        }

        return mb_strlen($cleaned, 'UTF-8') > self::MAX_ERROR_LENGTH
            ? mb_substr($cleaned, 0, self::MAX_ERROR_LENGTH, 'UTF-8')
            : $cleaned;
    }
}
