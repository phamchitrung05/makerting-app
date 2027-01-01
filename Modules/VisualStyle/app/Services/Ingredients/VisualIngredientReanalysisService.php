<?php

namespace Modules\VisualStyle\Services\Ingredients;

use DomainException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thống kê và xếp hàng giải mã lại DNA riêng của chất liệu dùng chung.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận danh mục DNA và dịch vụ theo dõi tiến trình.
 * - preview(): Xem thống kê từng ngăn và danh sách ảnh theo ID.
 * - dispatch(): Khóa toàn kho, tính lại danh sách và gửi tối đa số ảnh cho phép.
 * - scan(): Phân loại ảnh theo lô và giữ revision cần gửi.
 * - categories(): Kiểm tra ngăn và lấy phiên bản DNA cần có.
 * - taskStates(): Phân biệt ảnh chưa có tác vụ với ảnh có tác vụ hết hạn hoặc đã kết thúc.
 * - isCurrent(): Kiểm tra hiệu lực DNA riêng.
 * - enqueue(): Tạo tiến trình và gửi một job chỉ thử một lần.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ngăn tùy chọn, giới hạn số ảnh và người khởi tạo.
 * - OUTPUT: Thống kê chỉ đọc hoặc mã ảnh và tiến trình đã xếp hàng.
 * =====================================================================
 */
class VisualIngredientReanalysisService
{
    public const LOCK_KEY = 'visual-style:reanalyze-ingredients';

    private const TASK_TYPE = 'visual_style.analyze_v2';

    /** CHỨC NĂNG: Nhận phụ thuộc. INPUT: Danh mục và bộ theo dõi. OUTPUT: Dịch vụ sẵn sàng. */
    public function __construct(
        private readonly VisualIngredientDnaSchemaService $schema,
        private readonly TaskTrackerContract $tracker,
    ) {}

    /**
     * CHỨC NĂNG: Xem số lượng theo ngăn mà không tạo tiến trình.
     * INPUT: Mã ngăn hoặc null cho toàn kho. OUTPUT: Thống kê và ID cần giải mã tăng dần.
     */
    public function preview(?string $category = null): array
    {
        [$categories, $needs] = $this->scan($category);

        return ['categories' => $categories, 'ids' => array_keys($needs)];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính lại danh sách trong khóa chung cho cả lệnh toàn kho và từng ngăn.
     * INPUT : Ngăn, số ảnh tối đa và mã người tạo.
     * OUTPUT: ID đã gửi, mã tiến trình theo ID ảnh và số ảnh còn lại trong lần quét.
     * SIDE EFFECT: Giữ khóa, tạo tiến trình và gửi job.
     * EXCEPTION/TRANSACTION: Từ chối giới hạn sai hoặc khóa bận, luôn nhả khóa khi kết thúc.
     * =====================================================================
     */
    public function dispatch(?string $category, int $limit, ?int $userId = null): array
    {
        $max = (int) config('visualstyle.analysis.reanalyze_max_batch', 100);
        if ($limit < 1 || $limit > $max) {
            throw new DomainException("--limit phải là số nguyên từ 1 đến {$max}.");
        }

        $lock = Cache::lock(self::LOCK_KEY, 600);
        if (! $lock->get()) {
            throw new DomainException('Không lấy được khóa giải mã lại chất liệu. Một lệnh khác đang chạy.');
        }

        try {
            [, $needs] = $this->scan($category);
            $tasks = [];
            foreach (array_slice($needs, 0, $limit, true) as $id => $revision) {
                if (! $lock->isOwnedByCurrentProcess()) {
                    throw new DomainException('Đã mất khóa giải mã lại chất liệu. Dừng xếp hàng để tránh trùng ảnh.');
                }
                $tasks[$id] = $this->enqueue($id, $revision, $userId);
            }

            return [
                'ids' => array_keys($tasks),
                'task_run_ids' => $tasks,
                'remaining' => count($needs) - count($tasks),
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * CHỨC NĂNG: Quét theo ID, mỗi ảnh chỉ thuộc một nhóm thống kê.
     * INPUT: Mã ngăn tùy chọn. OUTPUT: Thống kê và ánh xạ ID sang revision cần giải mã.
     * EXCEPTION/TRANSACTION: Báo thiếu bảng hoặc cột trước khi truy vấn dữ liệu.
     */
    private function scan(?string $category): array
    {
        $versions = $this->categories($category);
        if (! Schema::hasColumns('visual_references', [
            'id', 'usage_scope', 'status', 'ingredient_category', 'media_asset_id', 'revision', 'updated_at',
        ]) || ! Schema::hasColumns('visual_reference_analyses', [
            'id', 'visual_reference_id', 'reference_revision', 'ingredient_category', 'ingredient_dna_json', 'is_stale',
        ]) || ! Schema::hasColumns('system_task_runs', [
            'id', 'dedupe_key', 'module', 'task_type', 'taskable_type', 'taskable_id', 'status', 'updated_at',
            'title', 'progress', 'channel_group_id', 'initiated_by', 'meta_json', 'created_at',
            'error_code', 'error_message', 'started_at', 'completed_at',
        ])) {
            throw new DomainException('Thiếu bảng hoặc cột chất liệu, DNA hoặc tiến trình. Hãy chạy php artisan migrate trước.');
        }

        $stats = array_fill_keys(array_keys($versions), [
            'total' => 0, 'up_to_date' => 0, 'in_progress' => 0, 'missing_media' => 0, 'needs' => 0,
        ]);
        $needs = [];
        $recent = now()->subHour()->startOfSecond();

        VisualReference::query()
            ->select(['id', 'revision', 'ingredient_category', 'media_asset_id', 'status', 'updated_at'])
            ->where('usage_scope', VisualReferenceUsageScope::LibraryShared->value)
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->whereIn('ingredient_category', array_keys($versions))
            ->chunkById(250, function ($refs) use (&$stats, &$needs, $versions, $recent): void {
                $ids = $refs->modelKeys();
                $tasks = $this->taskStates($ids);

                // Lọc bản stale trước khi chọn ID lớn nhất để không che mất bản còn hiệu lực.
                $latestIds = VisualReferenceAnalysis::query()
                    ->selectRaw('MAX(id)')->whereIn('visual_reference_id', $ids)
                    ->where('is_stale', false)->groupBy('visual_reference_id');
                $analyses = VisualReferenceAnalysis::query()->whereIn('id', $latestIds)
                    ->get(['visual_reference_id', 'reference_revision', 'ingredient_category', 'ingredient_dna_json'])
                    ->keyBy('visual_reference_id');

                foreach ($refs as $ref) {
                    $key = $ref->ingredient_category;
                    $active = $tasks[$ref->id] ?? null;
                    $group = match (true) {
                        $ref->media_asset_id === null => 'missing_media',
                        $active === true => 'in_progress',
                        $active === null && $ref->status === VisualReference::STATUS_ANALYZING
                            && $ref->updated_at?->gte($recent) => 'in_progress',
                        $this->isCurrent($ref, $analyses->get($ref->id), $versions[$key]) => 'up_to_date',
                        default => 'needs',
                    };
                    $stats[$key]['total']++;
                    $stats[$key][$group]++;
                    if ($group === 'needs') {
                        $needs[$ref->id] = $ref->revision;
                    }
                }
            });

        return [$stats, $needs];
    }

    /**
     * CHỨC NĂNG: Chỉ nhận ngăn dùng AI và có danh mục riêng.
     * INPUT: Ngăn cần lọc. OUTPUT: Phiên bản theo ngăn hoặc lỗi kèm danh sách hợp lệ.
     */
    private function categories(?string $category): array
    {
        $versions = [];
        foreach (VisualIngredientCategory::cases() as $case) {
            if ($case === VisualIngredientCategory::FullDesign || $case === VisualIngredientCategory::ColorPalette) {
                continue;
            }
            $key = $case->value;
            if ($this->schema->supports($key) && ! $this->schema->isMeasured($key)) {
                $versions[$key] = $this->schema->catalog($key)['schema_version'] ?? '1.0';
            }
        }
        if ($category === null) {
            return $versions;
        }
        if (! isset($versions[$category])) {
            $reason = match ($category) {
                VisualIngredientCategory::ColorPalette->value => 'Bảng màu được đo trực tiếp, không cần AI. Hãy dùng “Đo lại màu”.',
                VisualIngredientCategory::FullDesign->value => 'Ngăn full_design dùng 8 DNA chung.',
                default => "Ngăn chất liệu “{$category}” không hợp lệ.",
            };
            throw new DomainException($reason . ' Các ngăn dùng được: ' . implode(', ', array_keys($versions)) . '.');
        }

        return [$category => $versions[$category]];
    }

    /**
     * CHỨC NĂNG: Tổng hợp tiến trình giải mã theo lô, so sánh taskable_id dạng chuỗi.
     * INPUT: ID ảnh. OUTPUT: True nếu có tiến trình còn chạy, false nếu chỉ có lịch sử, thiếu khóa nếu chưa có.
     */
    private function taskStates(array $ids): array
    {
        return DB::table('system_task_runs')
            ->where('task_type', self::TASK_TYPE)
            ->where('taskable_type', VisualReference::class)
            ->whereIn('taskable_id', array_map('strval', $ids))
            ->groupBy('taskable_id')
            ->selectRaw(
                'taskable_id, MAX(CASE WHEN status IN (?, ?) AND updated_at >= ? THEN 1 ELSE 0 END) AS active',
                ['queued', 'running', now()->subHours(24)],
            )
            ->pluck('active', 'taskable_id')
            ->map(static fn ($active): bool => (bool) $active)->all();
    }

    /** CHỨC NĂNG: Đối chiếu DNA. INPUT: Ảnh, bản gần nhất và phiên bản danh mục. OUTPUT: Còn hiệu lực hay không. */
    private function isCurrent(VisualReference $ref, ?VisualReferenceAnalysis $analysis, string $version): bool
    {
        $dna = $analysis?->ingredient_dna_json;

        return $analysis !== null
            && $analysis->reference_revision === $ref->revision
            && $analysis->ingredient_category === $ref->ingredient_category
            && is_array($dna['fields'] ?? null) && $dna['fields'] !== []
            && ($dna['schema_version'] ?? null) === $version;
    }

    /**
     * CHỨC NĂNG: Tạo tiến trình và gửi job không tự thử lại.
     * INPUT: ID ảnh, revision và người tạo. OUTPUT: Mã tiến trình.
     * SIDE EFFECT: Ghi TaskCenter và gửi vào hàng đợi.
     * EXCEPTION/TRANSACTION: Đánh dấu thất bại khi gửi lỗi rồi ném lại ngoại lệ.
     */
    private function enqueue(int $id, int $revision, ?int $userId): string
    {
        $task = $this->tracker->create(new CreateTaskRunDto(
            dedupeKey: "visual_reference:analyze_v2:{$id}:r{$revision}:" . uniqid('', true),
            module: 'visualstyle',
            taskType: self::TASK_TYPE,
            title: "Giải mã lại DNA chất liệu #{$id} (r{$revision})",
            taskableType: VisualReference::class,
            taskableId: (string) $id,
            initiatedBy: $userId,
            meta: [
                'visual_reference_id' => $id,
                'reference_revision' => $revision,
                'design_type' => null,
                'source' => 'reanalyze_command',
            ],
        ));

        try {
            Bus::dispatch(new AnalyzeVisualReferenceJob($id, null, $task->id, $userId, maxAttempts: 1));
        } catch (Throwable $e) {
            try {
                $this->tracker->fail($task->id, 'dispatch_failed', $e->getMessage());
            } catch (Throwable $trackingError) {
                report($trackingError);
            }

            throw $e;
        }

        return $task->id;
    }
}
