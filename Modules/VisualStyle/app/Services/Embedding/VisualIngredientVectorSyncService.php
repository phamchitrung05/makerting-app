<?php

namespace Modules\VisualStyle\Services\Embedding;

use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ đồng bộ hàng loạt mô tả tìm kiếm tự sinh và
 * chỉ mục vector 8 DNA cho kho chất liệu (`VisualIngredientVectorSyncService`).
 * =====================================================================
 *
 * Bảo đảm an toàn vận hành cho kho chất liệu cũ và mới:
 * - Duyệt theo lô bằng `chunkById` các bản ghi `library_shared`, chưa `revoked`
 *   và đã có `latestAnalysis` hợp lệ (`is_stale = false`).
 * - Tự điền `search_description` / `tags_json` còn thiếu qua
 *   `VisualIngredientAutoDescribeService::fillMissing()` trước khi gọi
 *   `VisualStyleEmbeddingService::syncReference()`.
 * - Chế độ mặc định (`force = false`) bỏ qua mẫu đã có `indexed_at`.
 * - Lỗi từng mẫu không làm dừng cả lô; nhưng nếu gặp 5 mẫu lỗi liên tiếp
 *   thì tự dừng sớm (`aborted = true`) để tránh gọi API lỗi hàng loạt.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nạp dịch vụ embedding và tự sinh mô tả.
 * - syncAll(): chạy đồng bộ hàng loạt theo ngăn tùy chọn và chế độ `--force`.
 * - notifyProgress(): gửi bản ghi tiến độ an toàn sang callback tùy chọn.
 * =====================================================================
 */
class VisualIngredientVectorSyncService
{
    public const MAX_CONSECUTIVE_FAILURES = 5;

    private const CHUNK_SIZE = 50;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo dịch vụ đồng bộ hàng loạt vector chất liệu.
     * =====================================================================
     * INPUT : VisualStyleEmbeddingService $embeddingService, VisualIngredientAutoDescribeService $autoDescribeService.
     * OUTPUT: void.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function __construct(
        private readonly VisualStyleEmbeddingService $embeddingService,
        private readonly VisualIngredientAutoDescribeService $autoDescribeService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ mô tả tự sinh và vector cho toàn bộ chất liệu đủ điều kiện.
     * =====================================================================
     * INPUT : ?string $category (lọc theo ngăn hoặc null = tất cả),
     *         bool $force (false = bỏ qua mẫu đã có indexed_at, true = xử lý lại tất cả),
     *         ?callable $onProgress (callback nhận thông tin tiến độ từng mẫu).
     * OUTPUT: array{total: int, synced: int, skipped: int, failed: int, aborted: bool}.
     * SIDE EFFECT: điền mô tả/thẻ còn trống, gọi API embedding, cập nhật `visual_style_embeddings` & `indexed_at`.
     * =====================================================================
     *
     * @return array{total: int, synced: int, skipped: int, failed: int, aborted: bool}
     */
    public function syncAll(?string $category = null, bool $force = false, ?callable $onProgress = null): array
    {
        if (
            ! Schema::hasTable('visual_references')
            || ! Schema::hasTable('visual_reference_analyses')
            || ! Schema::hasTable('visual_style_embeddings')
        ) {
            return [
                'total'   => 0,
                'synced'  => 0,
                'skipped' => 0,
                'failed'  => 0,
                'aborted' => false,
            ];
        }

        $query = VisualReference::query()
            ->where('usage_scope', VisualReferenceUsageScope::LibraryShared->value)
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->whereHas('analyses', static fn ($q) => $q->where('is_stale', false))
            ->with(['latestAnalysis', 'styleLinks.style']);

        $normalizedCategory = $category !== null ? trim($category) : '';
        if ($normalizedCategory !== '') {
            $query->where('ingredient_category', $normalizedCategory);
        }

        $hasIndexedAtColumn = Schema::hasColumn('visual_references', 'indexed_at');
        $total = (clone $query)->count();
        $synced = 0;
        $skipped = 0;
        $failed = 0;
        $aborted = false;
        $consecutiveFailures = 0;

        $query->chunkById(self::CHUNK_SIZE, function ($references) use (
            $force,
            $hasIndexedAtColumn,
            $onProgress,
            $total,
            &$synced,
            &$skipped,
            &$failed,
            &$aborted,
            &$consecutiveFailures,
        ): bool {
            foreach ($references as $reference) {
                if (! $force && $hasIndexedAtColumn && $reference->indexed_at !== null) {
                    $skipped++;
                    $this->notifyProgress($onProgress, (int) $reference->id, 'skipped', $total, $synced, $skipped, $failed, false, null);
                    continue;
                }

                $analysis = $reference->latestAnalysis;
                if (! $analysis instanceof VisualReferenceAnalysis || $analysis->is_stale) {
                    $skipped++;
                    $this->notifyProgress($onProgress, (int) $reference->id, 'skipped', $total, $synced, $skipped, $failed, false, null);
                    continue;
                }

                $itemStatus = 'failed';
                $itemError = null;

                try {
                    $freshRef = $this->autoDescribeService->fillMissing($reference, $analysis);
                    $saved = $this->embeddingService->syncReference($freshRef);

                    if ($saved !== null) {
                        $synced++;
                        $consecutiveFailures = 0;
                        $itemStatus = 'synced';
                    } else {
                        $failed++;
                        $consecutiveFailures++;
                        $itemError = 'Không thể tạo hoặc lưu vector embedding cho chất liệu.';
                    }
                } catch (Throwable $e) {
                    $failed++;
                    $consecutiveFailures++;
                    $itemError = $e->getMessage();
                }

                if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                    $aborted = true;
                }

                $this->notifyProgress($onProgress, (int) $reference->id, $itemStatus, $total, $synced, $skipped, $failed, $aborted, $itemError);

                if ($aborted) {
                    return false;
                }
            }

            return true;
        });

        return [
            'total'   => $total,
            'synced'  => $synced,
            'skipped' => $skipped,
            'failed'  => $failed,
            'aborted' => $aborted,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gửi thông tin tiến độ từng mẫu tới callback `$onProgress` nếu có.
     * =====================================================================
     * INPUT : ?callable $onProgress và bộ đếm hiện tại của phiên đồng bộ.
     * OUTPUT: void.
     * SIDE EFFECT: gọi callback người dùng truyền vào (không chặn luồng chính).
     * =====================================================================
     */
    private function notifyProgress(
        ?callable $onProgress,
        int $referenceId,
        string $status,
        int $total,
        int $synced,
        int $skipped,
        int $failed,
        bool $aborted,
        ?string $error,
    ): void {
        if ($onProgress === null) {
            return;
        }

        $onProgress([
            'reference_id' => $referenceId,
            'status'       => $status,
            'processed'    => $synced + $skipped + $failed,
            'total'        => $total,
            'synced'       => $synced,
            'skipped'      => $skipped,
            'failed'       => $failed,
            'aborted'      => $aborted,
            'error'        => $error,
        ]);
    }
}
