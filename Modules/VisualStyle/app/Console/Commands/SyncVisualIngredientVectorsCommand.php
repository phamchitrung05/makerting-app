<?php

namespace Modules\VisualStyle\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Services\Embedding\VisualIngredientVectorSyncService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan `visual-style:sync-ingredient-vectors`
 * đồng bộ hàng loạt mô tả tự sinh và chỉ mục vector 8 DNA cho kho chất
 * liệu thiết kế (`VisualReference`).
 * =====================================================================
 *
 * Cách dùng:
 * - `php artisan visual-style:sync-ingredient-vectors`
 * - `php artisan visual-style:sync-ingredient-vectors --category=typography`
 * - `php artisan visual-style:sync-ingredient-vectors --force`
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): kiểm tra điều kiện tiên quyết (bảng/cột, ngăn hợp lệ, embedding bật),
 *   chạy `VisualIngredientVectorSyncService::syncAll()` và in tóm tắt tiếng Việt.
 * =====================================================================
 */
class SyncVisualIngredientVectorsCommand extends Command
{
    protected $signature = 'visual-style:sync-ingredient-vectors
        {--category= : Chỉ đồng bộ một ngăn chất liệu cụ thể (full_design, typography, layout_frame, background_texture, color_palette, decoration_motif)}
        {--force : Xử lý lại toàn bộ kể cả các mẫu đã có indexed_at}';

    protected $description = 'Đồng bộ hàng loạt mô tả tự sinh và chỉ mục vector 8 DNA cho kho chất liệu thiết kế.';

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi lệnh đồng bộ vector chất liệu với kiểm tra an toàn đầu vào.
     * =====================================================================
     * INPUT : VisualIngredientVectorSyncService $syncService, VisualStyleEmbeddingService $embeddingService.
     * OUTPUT: int (`Command::SUCCESS` hoặc `Command::FAILURE`).
     * SIDE EFFECT: gọi tự sinh mô tả, gọi API embedding, ghi DB và in báo cáo ra console.
     * =====================================================================
     */
    public function handle(
        VisualIngredientVectorSyncService $syncService,
        VisualStyleEmbeddingService $embeddingService,
    ): int {
        if (
            ! Schema::hasTable('visual_references')
            || ! Schema::hasTable('visual_reference_analyses')
            || ! Schema::hasTable('visual_style_embeddings')
            || ! Schema::hasColumn('visual_references', 'ingredient_category')
            || ! Schema::hasColumn('visual_references', 'search_description')
            || ! Schema::hasColumn('visual_references', 'indexed_at')
        ) {
            $this->error('Các bảng hoặc cột chỉ mục chất liệu (visual_references.ingredient_category, search_description, indexed_at, visual_style_embeddings) chưa được migrate. Hãy chạy php artisan migrate trước.');

            return self::FAILURE;
        }

        $rawCategory = $this->option('category');
        $category = is_string($rawCategory) ? trim($rawCategory) : '';
        if ($category !== '' && ! in_array($category, VisualIngredientCategory::values(), true)) {
            $this->error(sprintf(
                'Ngăn chất liệu "%s" không hợp lệ. Các giá trị hợp lệ: %s.',
                $category,
                implode(', ', VisualIngredientCategory::values()),
            ));

            return self::FAILURE;
        }

        if (! $embeddingService->isEnabled()) {
            $this->error('Tính năng lập chỉ mục vector Visual Style đang tắt hoặc chưa cấu hình CoreAiEmbeddingContract. Hãy kiểm tra lại cấu hình trước khi đồng bộ.');

            return self::FAILURE;
        }

        $result = $syncService->syncAll(
            category: $category !== '' ? $category : null,
            force: (bool) $this->option('force'),
        );

        $summary = sprintf(
            'Đồng bộ vector chất liệu: tổng %d | đã đồng bộ %d | bỏ qua %d | lỗi %d.',
            $result['total'],
            $result['synced'],
            $result['skipped'],
            $result['failed'],
        );

        if ($result['aborted']) {
            $this->warn($summary);
            $this->error(sprintf('Đã dừng sớm do gặp %d lỗi liên tiếp.', VisualIngredientVectorSyncService::MAX_CONSECUTIVE_FAILURES));

            return self::FAILURE;
        }

        $this->info($summary);

        return self::SUCCESS;
    }
}
