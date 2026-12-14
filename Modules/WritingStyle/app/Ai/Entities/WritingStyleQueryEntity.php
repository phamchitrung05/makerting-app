<?php

namespace Modules\WritingStyle\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `writing_style` cho Universal
 * Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Gom cả liệt kê hồ sơ văn phong (`writing_style.list_profiles`) lẫn đọc sâu
 * DNA 7 trục + `compiled_system_prompt` (`writing_style.get_dna`) về 1 chuẩn.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(?WritingProfileSnapshotService): inject service biên dịch snapshot DNA văn phong.
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `writing.profile.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): khai báo schema đọc.
 * - executeQuery(QueryEntityRequestDto): lọc hồ sơ đang bật/khả dụng và nạp snapshot DNA + prompt khi cần.
 * - applySort(Builder, ?string): sắp xếp hồ sơ văn phong (mặc định ưu tiên `is_default DESC, updated_at DESC, id DESC`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách hồ sơ văn phong & DNA 7 trục sạch `list<array<string, mixed>>`.
 * =====================================================================
 */
class WritingStyleQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'writing_style';

    /**
     * CHỨC NĂNG: Khởi tạo entity với `WritingProfileSnapshotService` tùy chọn.
     * INPUT: ?WritingProfileSnapshotService $snapshots. OUTPUT: void.
     */
    public function __construct(
        protected ?WritingProfileSnapshotService $snapshots = null,
    ) {}

    /** CHỨC NĂNG: Trả khóa entity 'writing_style'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'writingstyle'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'writingstyle';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Writing Style (DNA Văn phong)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi tra cứu Writing Style. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu danh sách hoặc đọc chi tiết hồ sơ văn phong DNA 7 trục, compiled_system_prompt, xưng hô và đoạn trích neo giọng đang khả dụng.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`writing.profile.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'writing.profile.view';
    }

    /**
     * CHỨC NĂNG: Khai báo các trường hồ sơ văn phong & DNA 7 trục được phép đọc.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                     => 'ID hồ sơ Writing Profile',
            'name'                   => 'Tên hồ sơ văn phong',
            'description'            => 'Mô tả hồ sơ',
            'content_type'           => 'Loại nội dung (article, social_post, video_script, sales_consultation, agent)',
            'language'               => 'Mã ngôn ngữ (vi, en...)',
            'status'                 => 'Trạng thái (active, analyzed)',
            'is_default'             => 'Hồ sơ mặc định hay không',
            'style_summary'          => 'Tóm tắt chất giọng',
            'author_role'            => 'Vai vế tác giả',
            'self_pronouns'          => 'Từ tự xưng',
            'audience_pronouns'      => 'Từ gọi khách hàng / người đọc',
            'compiled_system_prompt' => 'System prompt văn phong đã biên dịch sẵn',
            'style_anchors'          => 'Các đoạn trích mẫu neo giọng chuẩn',
            'source_specific_items'  => 'Dữ kiện riêng của bài mẫu cần cách ly',
            'metrics'                => 'Chỉ số định lượng văn phong',
            'dna'                    => 'Cấu trúc DNA 7 trục đầy đủ đã gộp override',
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
        return [
            'id',
            'name',
            'description',
            'content_type',
            'language',
            'status',
            'is_default',
            'style_summary',
            'author_role',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa bộ lọc hợp lệ (`content_type`, `language`, `include_analyzed`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'content_type'     => 'Lọc theo loại nội dung: article, social_post, video_script, sales_consultation, agent',
            'language'         => 'Lọc theo mã ngôn ngữ (vi, en)',
            'include_analyzed' => 'Đặt true để bao gồm hồ sơ trạng thái analyzed ngoài active',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các quan hệ `includes` hỗ trợ (hiện rỗng).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột được phép sắp xếp.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'name', 'is_default', 'updated_at'];
    }

    /**
     * CHỨC NĂNG: Truy vấn hồ sơ văn phong khả dụng và nạp `WritingProfileSnapshotService` khi yêu cầu DNA/prompt.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = WritingProfile::query()->enabled();

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id)->whereIn('status', [
                WritingProfileStatus::Active->value,
                WritingProfileStatus::Analyzed->value,
            ]);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('name', trim($request->code))->whereIn('status', [
                WritingProfileStatus::Active->value,
                WritingProfileStatus::Analyzed->value,
            ]);
        } else {
            $includeAnalyzed = filter_var($request->filter('include_analyzed'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
            if ($includeAnalyzed) {
                $query->whereIn('status', [
                    WritingProfileStatus::Active->value,
                    WritingProfileStatus::Analyzed->value,
                ]);
            } else {
                $query->where('status', WritingProfileStatus::Active->value);
            }

            $contentType = trim((string) $request->filter('content_type', ''));
            if ($contentType !== '' && in_array($contentType, WritingContentType::values(), true)) {
                $query->where('content_type', $contentType);
            }

            $language = trim((string) $request->filter('language', ''));
            if ($language !== '') {
                $query->where('language', $language);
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

        $snapshotFields = ['compiled_system_prompt', 'style_anchors', 'source_specific_items', 'metrics', 'dna'];
        $needsSnapshot = count(array_intersect($snapshotFields, $request->fields)) > 0;
        $snapshotService = $needsSnapshot ? ($this->snapshots ?? app(WritingProfileSnapshotService::class)) : null;

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->filter(static fn (WritingProfile $profile): bool => $profile->isUsable())
            ->map(function (WritingProfile $profile) use ($request, $snapshotService): array {
                $fields = array_flip($request->fields);
                $dna = is_array($profile->dna_json) ? $profile->dna_json : [];
                $persona = is_array($dna['persona_stance'] ?? null) ? $dna['persona_stance'] : [];
                $snapshot = $snapshotService?->snapshot($profile);

                $all = [
                    'id'                     => (int) $profile->id,
                    'name'                   => $profile->name,
                    'description'            => $profile->description,
                    'content_type'           => $profile->content_type,
                    'language'               => $profile->language,
                    'status'                 => $profile->status,
                    'is_default'             => (bool) $profile->is_default,
                    'style_summary'          => is_string($dna['style_summary'] ?? null) ? $dna['style_summary'] : null,
                    'author_role'            => $persona['author_role']['value'] ?? null,
                    'self_pronouns'          => $persona['self_pronouns']['value'] ?? [],
                    'audience_pronouns'      => $persona['audience_pronouns']['value'] ?? [],
                    'compiled_system_prompt' => $snapshot?->compiledSystemPrompt,
                    'style_anchors'          => $snapshot?->styleAnchors ?? [],
                    'source_specific_items'  => $snapshot?->sourceSpecificItems ?? [],
                    'metrics'                => $snapshot?->metricsJson ?? [],
                    'dna'                    => $snapshot?->dnaJson ?? $dna,
                ];

                $row = [];
                foreach ($all as $key => $val) {
                    if (isset($fields[$key])) {
                        $row[$key] = $val;
                    }
                }

                return $row;
            })
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ lên query builder hồ sơ văn phong (mặc định `is_default DESC, updated_at DESC, id DESC`).
     * INPUT: Builder $query, ?string $sort. OUTPUT: void.
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->orderByDesc('is_default')->orderByDesc('updated_at')->orderByDesc('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }
}
