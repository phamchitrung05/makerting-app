<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Adapters\VisualStylePinterestSyncTaskCenterAdapter;
use Modules\VisualStyle\Drivers\Pinterest\PinterestV5ApiClient;
use Modules\VisualStyle\Drivers\Pinterest\PinterestV5OAuthClient;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Jobs\SyncPinterestBoardPinsJob;
use Modules\VisualStyle\Models\VisualPinterestBoard;
use Modules\VisualStyle\Models\VisualReference;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đồng bộ Pin mới từ 1 Board Pinterest vào kho chất liệu ở
 * chế độ 0đ LLM (`PinterestPinSyncService`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - dispatchBoardSync(): tạo tiến trình TaskCenter và xếp hàng job đồng bộ.
 * - syncBoardPins(): quét Pin, bỏ Pin đã có, tải và lưu Pin mới theo lô.
 * =====================================================================
 */
class PinterestPinSyncService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly PinterestV5OAuthClient $oauthClient,
        private readonly PinterestV5ApiClient $apiClient,
        private readonly VisualIngredientImportService $importer,
        private readonly TaskTrackerContract $taskTracker,
    ) {}

    /**
     * CHỨC NĂNG: Tạo tiến trình `TaskCenter` và xếp hàng `SyncPinterestBoardPinsJob`.
     */
    public function dispatchBoardSync(
        VisualPinterestBoard $board,
        ?int $maxPins = null,
        ?int $userId = null,
    ): SystemTaskRun {
        $taskRun = $this->taskTracker->create(new CreateTaskRunDto(
            dedupeKey: "visual_pinterest:sync_board:{$board->id}:" . uniqid('', true),
            module: VisualStylePinterestSyncTaskCenterAdapter::MODULE,
            taskType: VisualStylePinterestSyncTaskCenterAdapter::TASK_TYPE,
            title: "Đồng bộ Pin Pinterest — {$board->name}",
            taskableType: VisualPinterestBoard::class,
            taskableId: (string) $board->id,
            meta: [
                'pinterest_board_id' => (int) $board->id,
                'external_board_id'  => $board->external_board_id,
                'board_name'         => $board->name,
                'mapped_category'    => $board->mapped_category,
                'max_pins'           => $maxPins,
            ],
            initiatedBy: $userId,
        ));

        SyncPinterestBoardPinsJob::dispatch(
            pinterestBoardId: (int) $board->id,
            taskRunId: $taskRun->id,
            maxPins: $maxPins,
            initiatedBy: $userId,
        );

        return $taskRun;
    }

    /**
     * CHỨC NĂNG: Thực thi đồng bộ Pin mới từ 1 Board Pinterest về ngăn chất liệu đã ánh xạ
     * ở chế độ **0đ LLM** (chỉ tải các Pin chưa có `external_source_id` + đo CIE Lab & `pHash`).
     *
     * @return array<string, mixed>
     */
    public function syncBoardPins(
        VisualPinterestBoard $board,
        ?string $taskRunId = null,
        ?int $maxPins = null,
        ?int $userId = null,
    ): array {
        $connection = $board->connection;
        if ($connection === null) {
            throw new RuntimeException('Board Pinterest không có kết nối OAuth hợp lệ.');
        }

        $cfg = $this->oauthClient->resolveRuntimeConfig();
        $accessToken = $this->oauthClient->ensureValidAccessToken($connection);
        $cap = max(1, min(300, $maxPins ?? $cfg['sync_max_pins']));

        if ($taskRunId !== null) {
            $this->taskTracker->progress(
                $taskRunId,
                new TaskProgressUpdateDto(15, "Đang quét danh sách Pin từ Board \"{$board->name}\"..."),
            );
        }

        $collectedPins = [];
        $bookmark = null;
        while (count($collectedPins) < $cap) {
            $pageSize = min(50, $cap - count($collectedPins));
            $page = $this->apiClient->listBoardPins($accessToken, $board->external_board_id, $bookmark, $pageSize);
            foreach ($page['items'] as $pin) {
                $collectedPins[] = $pin;
                if (count($collectedPins) >= $cap) {
                    break;
                }
            }
            $bookmark = $page['bookmark'];
            if ($bookmark === null || $page['items'] === []) {
                break;
            }
        }

        $extIds = array_values(array_filter(array_column($collectedPins, 'external_source_id')));
        $existingExtIds = $extIds !== []
            ? VisualReference::query()
                ->where('status', '!=', VisualReference::STATUS_REVOKED)
                ->whereIn('external_source_id', $extIds)
                ->pluck('external_source_id')
                ->all()
            : [];
        $existingLookup = array_flip($existingExtIds);

        $newPinsToImport = [];
        $skippedExistingCount = 0;
        foreach ($collectedPins as $pin) {
            if (isset($existingLookup[$pin['external_source_id']])) {
                $skippedExistingCount++;

                continue;
            }

            $newPinsToImport[] = [
                'title'              => $pin['title'],
                'image_url'          => $pin['image_url'],
                'source_link'        => $pin['pin_url'],
                'external_source_id' => $pin['external_source_id'],
                'pinterest_board_id' => (int) $board->id,
                'tags'               => array_values(array_filter([$board->name])),
            ];
        }

        $totalImported = 0;
        $totalFailed = 0;
        $chunks = array_chunk($newPinsToImport, 20);
        $chunkCount = max(1, count($chunks));

        foreach ($chunks as $chunkIdx => $chunk) {
            if ($taskRunId !== null) {
                $pct = min(90, 30 + (int) round((($chunkIdx + 1) / $chunkCount) * 55));
                $this->taskTracker->progress(
                    $taskRunId,
                    new TaskProgressUpdateDto($pct, 'Đang tải & đo màu CIE Lab lô Pin ' . ($chunkIdx + 1) . "/{$chunkCount}..."),
                );
            }

            $batchResult = $this->importer->importSelectedImages(
                selectedItems: $chunk,
                ingredientCategory: $board->mapped_category ?: VisualIngredientCategory::DecorationMotif->value,
                userId: $userId,
            );
            $totalImported += $batchResult['imported_count'];
            $skippedExistingCount += $batchResult['skipped_duplicate_count'];
            $totalFailed += $batchResult['failed_count'];
        }

        $board->update([
            'last_sync_cursor' => $bookmark,
            'last_synced_at'   => now(),
        ]);

        return [
            'pinterest_board_id'      => (int) $board->id,
            'board_name'              => $board->name,
            'mapped_category'         => $board->mapped_category,
            'scanned_count'           => count($collectedPins),
            'imported_count'          => $totalImported,
            'skipped_duplicate_count' => $skippedExistingCount,
            'failed_count'            => $totalFailed,
            'next_cursor'             => $bookmark,
        ];
    }
}
