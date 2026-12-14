<?php

namespace Modules\VisualStyle\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleSnapshotService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `visual_style` cho Universal
 * Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Gom cả tra cứu danh sách phong cách hình ảnh (`visual_style.list_active`)
 * lẫn đọc sâu snapshot DNA 5 phân vùng + shots (`visual_style.get_dna`)
 * về 1 chuẩn duy nhất, vẫn bảo toàn lọc `is_enabled = true` & `isUsable()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(?VisualStyleSnapshotService): inject service biên dịch snapshot DNA ảnh.
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `visual.style.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): khai báo schema đọc.
 * - executeQuery(QueryEntityRequestDto): lọc VisualStyle đang bật/khả dụng và nạp snapshot DNA + `shots` khi cần.
 * - applySort(Builder, ?string): sắp xếp danh sách Visual Style (mặc định `updated_at DESC, id DESC`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách Visual Style & DNA ảnh sạch `list<array<string, mixed>>`.
 * =====================================================================
 */
class VisualStyleQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'visual_style';

    /**
     * CHỨC NĂNG: Khởi tạo entity với `VisualStyleSnapshotService` tùy chọn.
     * INPUT: ?VisualStyleSnapshotService $snapshots. OUTPUT: void.
     */
    public function __construct(
        protected ?VisualStyleSnapshotService $snapshots = null,
    ) {}

    /** CHỨC NĂNG: Trả khóa entity 'visual_style'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'visualstyle'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Visual Style (DNA Hình ảnh)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi tra cứu Visual Style. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu danh sách hoặc đọc chi tiết DNA 5 phân vùng (bố cục, camera, ánh sáng, màu sắc, negative_prompt) và góc chụp shots của Visual Style đang bật.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`visual.style.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'visual.style.view';
    }

    /**
     * CHỨC NĂNG: Khai báo các trường Visual Style & DNA ảnh được phép đọc.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                 => 'ID Visual Style',
            'name'               => 'Tên phong cách hình ảnh',
            'description'        => 'Mô tả tổng quan phong cách',
            'status'             => 'Trạng thái (active, analyzed...)',
            'schema_version'     => 'Phiên bản schema DNA',
            'reference_media_id' => 'ID ảnh tham chiếu gốc',
            'negative_prompt'    => 'Từ khóa loại trừ (negative_prompt)',
            'summary'            => 'Tóm tắt nhanh góc chụp, ánh sáng, bảng màu',
            'dna'                => 'Cấu trúc DNA đầy đủ 5 phân vùng đã hợp nhất override',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ trường mặc định khi AI không truyền `fields`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return ['id', 'name', 'description', 'status', 'summary'];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa bộ lọc hợp lệ (`include_analyzed`, `status`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'include_analyzed' => 'Đặt true để bao gồm cả trạng thái analyzed ngoài active',
            'status'           => 'Lọc theo trạng thái cụ thể (active hoặc analyzed)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo quan hệ `includes` hỗ trợ (`shots`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'shots' => 'Danh sách các góc chụp (shots) đang kích hoạt kèm suggested_aspect_ratio',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột được phép sắp xếp.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'name', 'updated_at'];
    }

    /**
     * CHỨC NĂNG: Truy vấn Visual Style đang kích hoạt và khả dụng, nạp `VisualStyleSnapshotService` khi yêu cầu DNA chi tiết.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = VisualStyle::query()
            ->where('is_enabled', true);

        if ($request->hasInclude('shots')) {
            $query->with(['shots' => static fn ($q) => $q->active()]);
        }

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id)->whereIn('status', ['active', 'analyzed']);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('name', trim($request->code))->whereIn('status', ['active', 'analyzed']);
        } else {
            $includeAnalyzed = filter_var($request->filter('include_analyzed'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
            $status = trim((string) $request->filter('status', ''));

            if ($status !== '' && in_array($status, ['active', 'analyzed'], true)) {
                $query->where('status', $status);
            } elseif ($includeAnalyzed) {
                $query->whereIn('status', ['active', 'analyzed']);
            } else {
                $query->where('status', 'active');
            }

            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->keyword));
                $like = "%{$escaped}%";
                $query->where(static function (Builder $sub) use ($like): void {
                    $sub->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("description LIKE ? ESCAPE '!'", [$like]);
                });
            }
        }

        $this->applySort($query, $request->sort);

        $needsSnapshot = in_array('dna', $request->fields, true)
            || in_array('negative_prompt', $request->fields, true)
            || in_array('schema_version', $request->fields, true);

        $snapshotService = $needsSnapshot ? ($this->snapshots ?? app(VisualStyleSnapshotService::class)) : null;

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->filter(static fn (VisualStyle $style): bool => $style->isUsable())
            ->map(function (VisualStyle $style) use ($request, $snapshotService): array {
                $fields = array_flip($request->fields);
                $dna = is_array($style->dna_json) ? $style->dna_json : [];
                $snapshot = $snapshotService?->snapshot($style);

                $all = [
                    'id'                 => (int) $style->id,
                    'name'               => $style->name,
                    'description'        => $style->description,
                    'status'             => $style->status,
                    'schema_version'     => $snapshot?->schemaVersion,
                    'reference_media_id' => $snapshot?->referenceMediaId ?? $style->reference_media_id,
                    'negative_prompt'    => $snapshot?->negativePrompt,
                    'summary'            => [
                        'shot_medium'       => $dna['camera']['shot_medium'] ?? null,
                        'photography_style' => $dna['camera']['photography_style'] ?? null,
                        'lighting_tone'     => $dna['lighting']['tone'] ?? null,
                        'color_grade'       => $dna['color_mood']['grade'] ?? null,
                        'color_aesthetic'   => $dna['color_mood']['color_aesthetic'] ?? null,
                        'color_temperature' => $dna['color_mood']['temperature'] ?? null,
                        'palette_hex'       => $dna['color_mood']['palette_hex'] ?? [],
                    ],
                    'dna'                => $snapshot?->dnaJson ?? $dna,
                ];

                $row = [];
                foreach ($all as $key => $val) {
                    if (isset($fields[$key])) {
                        $row[$key] = $val;
                    }
                }

                if ($request->hasInclude('shots')) {
                    $row['shots'] = $snapshot
                        ? $snapshot->shots
                        : $style->shots->map(static fn ($shot): array => [
                            'id'                     => $shot->id,
                            'code'                   => $shot->code,
                            'name'                   => $shot->name,
                            'suggested_aspect_ratio' => $shot->suggested_aspect_ratio,
                        ])->values()->all();
                }

                return $row;
            })
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ lên query builder Visual Style (mặc định `updated_at DESC, id DESC`).
     * INPUT: Builder $query, ?string $sort. OUTPUT: void.
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->orderByDesc('updated_at')->orderByDesc('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }
}
