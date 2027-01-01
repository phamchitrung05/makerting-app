<?php

namespace Modules\VisualStyle\Console\Commands;

use DomainException;
use Illuminate\Console\Command;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientReanalysisService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xem trước hoặc xếp hàng giải mã lại chất liệu bằng Artisan.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): Đọc tùy chọn, gọi dịch vụ và in kết quả.
 * - printPreview(): In số liệu từng ngăn và số ảnh dự kiến chạy.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ngăn, giới hạn, cờ xem trước và cờ xác nhận chạy.
 * - OUTPUT: Báo cáo tiếng Việt và mã thoát của lệnh.
 * =====================================================================
 */
class ReanalyzeVisualIngredientsCommand extends Command
{
    protected $signature = 'visual-style:reanalyze-ingredients
        {--category= : Chỉ xử lý một ngăn chất liệu}
        {--limit= : Số ảnh tối đa được phép giải mã lại}
        {--dry-run : Chỉ xem trước, kể cả khi có --run}
        {--run : Xếp hàng có phí, bắt buộc kèm --limit}';

    protected $description = 'Xem trước hoặc xếp hàng giải mã lại DNA riêng của chất liệu dùng chung.';

    /**
     * CHỨC NĂNG: Chỉ cho phép gửi job khi người chạy xác nhận và chỉ định giới hạn.
     * INPUT: Dịch vụ giải mã lại và tùy chọn Artisan. OUTPUT: Mã thoát thành công hoặc lỗi.
     * SIDE EFFECT: In báo cáo, gọi dịch vụ xếp hàng khi được phép.
     */
    public function handle(VisualIngredientReanalysisService $service): int
    {
        $run = $this->option('run') && ! $this->option('dry-run');
        $category = $this->input->hasParameterOption('--category') ? trim((string) $this->option('category')) : null;
        $limit = null;
        if ($this->input->hasParameterOption('--limit')) {
            $raw = (string) $this->option('limit');
            $limit = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! ctype_digit($raw) || $limit === false) {
                $this->error('--limit phải là số nguyên dương.');

                return self::FAILURE;
            }
        } elseif ($run) {
            $this->error('Phải chỉ định --limit khi dùng --run.');

            return self::FAILURE;
        }

        try {
            if (! $run) {
                $this->printPreview($service->preview($category), $limit);

                return self::SUCCESS;
            }

            $result = $service->dispatch($category, $limit);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Đã xếp hàng ' . count($result['ids']) . ' ảnh.');
        $this->line('ID ảnh: ' . (implode(', ', $result['ids']) ?: 'Không có'));
        $this->line("Còn lại {$result['remaining']} ảnh cần giải mã lại.");
        $this->info('Xem tiến trình ở Trung tâm tác vụ.');

        return self::SUCCESS;
    }

    /**
     * CHỨC NĂNG: Trình bày thống kê theo tên ngăn tiếng Việt.
     * INPUT: Kết quả xem trước và giới hạn tùy chọn. OUTPUT: Bảng và tổng số ảnh trên console.
     */
    private function printPreview(array $preview, ?int $limit): void
    {
        $rows = [];
        foreach ($preview['categories'] as $key => $stats) {
            $rows[] = [
                VisualIngredientCategory::from($key)->label(),
                $stats['total'], $stats['up_to_date'], $stats['in_progress'], $stats['missing_media'], $stats['needs'],
            ];
        }
        $this->table(['Ngăn', 'Tổng', 'Còn hiệu lực', 'Đang chạy', 'Thiếu ảnh', 'Cần giải mã lại'], $rows);

        $total = count($preview['ids']);
        $this->info("Tổng cộng {$total} ảnh cần giải mã lại.");
        if ($limit !== null) {
            $this->line('Số ảnh sẽ chạy: ' . min($total, $limit) . '.');
        }
        $this->info('Chỉ xem trước, chưa gọi AI.');
    }
}
