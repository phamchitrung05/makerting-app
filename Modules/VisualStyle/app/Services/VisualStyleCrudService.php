<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\CoreAi\Models\AiProvenance;
use Modules\CoreAi\Models\AiRun;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ CRUD & đồng bộ quan hệ (slug, taxonomy, media,
 * shots, vector embedding) cho hồ sơ `VisualStyle` (`VisualStyleCrudService`).
 * =====================================================================
 *
 * Tách khỏi `VisualStyleController` để giữ Controller mỏng (`< 350` dòng)
 * theo `BACKEND_FOLDER_NAMING_STANDARD.md` và đảm bảo tự đồng bộ chỉ mục
 * vector (`VisualStyleEmbeddingService`) ngay khi tạo/cập nhật Style Active.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - listPaginated(): lọc, sắp xếp, phân trang và đếm KPI `status_counts`.
 * - create(): tạo mới Visual Style (8 DNA V2 hoặc V1) + đồng bộ quan hệ & vector.
 * - update(): khóa hàng, cập nhật Visual Style + tăng version + đồng bộ quan hệ & vector.
 * - delete(): gỡ media usages và xóa hồ sơ (cascade shots/slug/embeddings).
 * =====================================================================
 */
class VisualStyleCrudService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly ?VisualStyleEmbeddingService $embeddingService = null,
    ) {}

    /**
     * CHỨC NĂNG: Truy vấn danh sách Visual Style có lọc, sắp xếp và đếm KPI theo trạng thái.
     * INPUT : array<string, mixed> $filters.
     * OUTPUT: array{paginator: LengthAwarePaginator, status_counts: array<string, int>}.
     *
     * @param  array<string, mixed>  $filters
     * @return array{paginator: LengthAwarePaginator, status_counts: array<string, int>}
     */
    public function listPaginated(array $filters): array
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 12), 1), 100);
        $search = trim((string) ($filters['search'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $aspectRatio = trim((string) ($filters['aspect_ratio'] ?? ''));
        $lightingTone = trim((string) ($filters['lighting_tone'] ?? ''));
        $sort = trim((string) ($filters['sort'] ?? 'newest'));

        $rawCounts = VisualStyle::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $countOf = static fn (string $key): int => (int) ($rawCounts[$key] ?? 0);
        $draft = $countOf(VisualStyleStatus::Draft->value);
        $analyzing = $countOf(VisualStyleStatus::Analyzing->value);
        $failed = $countOf(VisualStyleStatus::Failed->value);
        $active = $countOf(VisualStyleStatus::Active->value);
        $analyzed = $countOf(VisualStyleStatus::Analyzed->value);
        $archived = $countOf(VisualStyleStatus::Archived->value);

        $statusCounts = [
            'all'       => $active + $analyzed + $draft + $analyzing + $failed + $archived,
            'active'    => $active,
            'analyzed'  => $analyzed,
            'draft'     => $draft,
            'analyzing' => $analyzing,
            'failed'    => $failed,
            'pending'   => $draft + $analyzing + $failed,
            'archived'  => $archived,
        ];

        $query = VisualStyle::query()
            ->with(['referenceMedia', 'categories', 'tags', 'shots'])
            ->withCount('shots')
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhereHas('tags', fn ($tq) => $tq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('categories', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status !== '' && $status !== 'all', function ($q) use ($status): void {
                if ($status === 'pending') {
                    $q->whereIn('status', [
                        VisualStyleStatus::Draft->value,
                        VisualStyleStatus::Analyzing->value,
                        VisualStyleStatus::Failed->value,
                    ]);

                    return;
                }
                $q->where('status', $status);
            })
            ->when($aspectRatio !== '', fn ($q) => $q->whereHas('shots', fn ($sq) => $sq->where('suggested_aspect_ratio', $aspectRatio)))
            ->when($lightingTone !== '', fn ($q) => $q->where('dna_json->lighting->tone', $lightingTone))
            ->when(
                array_key_exists('is_enabled', $filters) && $filters['is_enabled'] !== '' && $filters['is_enabled'] !== null,
                fn ($q) => $q->where('is_enabled', filter_var($filters['is_enabled'], FILTER_VALIDATE_BOOLEAN)),
            );

        match ($sort) {
            'name'       => $query->orderBy('name')->latest('id'),
            'confidence' => $query->orderByDesc('dna_json->confidence')->latest('id'),
            default      => $query->latest('id'),
        };

        return [
            'paginator'     => $query->paginate($perPage),
            'status_counts' => $statusCounts,
        ];
    }

    /**
     * CHỨC NĂNG: Tạo mới hồ sơ Visual Style, đồng bộ slug/taxonomy/media/shots & tự đồng bộ vector.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?int $userId = null): VisualStyle
    {
        $style = DB::transaction(function () use ($data, $userId): VisualStyle {
            $rawDna = isset($data['dna_json']) && is_array($data['dna_json']) ? $data['dna_json'] : null;
            $isV2 = $this->isV2Payload($data, $rawDna);
            $designType = (string) ($data['design_type'] ?? 'product_photo');

            $dna = $rawDna !== null
                ? ($isV2 ? VisualStyleDnaDefinition::normalizeDnaV2($rawDna, $designType) : VisualStyleDnaDefinition::normalizeDna($rawDna))
                : ($isV2 ? VisualStyleDnaDefinition::emptyDnaV2($designType) : VisualStyleDnaDefinition::emptyDna());

            [$analysisMeta, $analyzedAt] = $this->resolveAnalysisProvenance($data['analysis_task_run_id'] ?? null);

            $style = VisualStyle::query()->create([
                'name'               => trim((string) $data['name']),
                'description'        => $data['description'] ?? null,
                'reference_media_id' => $data['reference_media_id'] ?? null,
                'dna_json'           => $dna,
                'schema_version'     => $isV2 ? '2.0' : '1.0',
                'design_type'        => $designType,
                'field_locks_json'   => is_array($data['field_locks_json'] ?? null) ? $data['field_locks_json'] : null,
                'negative_prompt'    => $data['negative_prompt'] ?? null,
                'analysis_meta_json' => $analysisMeta,
                'status'             => $data['status'] ?? VisualStyleStatus::Draft->value,
                'version'            => 1,
                'is_enabled'         => array_key_exists('is_enabled', $data) ? (bool) $data['is_enabled'] : true,
                'analyzed_at'        => $analyzedAt,
                'created_by'         => $userId,
                'updated_by'         => $userId,
            ]);

            $this->recordProvenanceSafe($style, $dna, $analysisMeta, $userId);
            if (! empty($data['slug'])) {
                $style->syncSlugNow($data['slug']);
            }
            $this->syncTaxonomy($style, $data);
            if (! empty($data['reference_media_id'])) {
                $style->syncMedia([(int) $data['reference_media_id']], 'reference');
            }
            if (array_key_exists('shots', $data) && is_array($data['shots'])) {
                $this->syncShots($style, $data['shots']);
            }

            return $style->fresh(['referenceMedia', 'categories', 'tags', 'shots']);
        });

        $this->syncEmbeddingsSafe($style);

        return $style;
    }

    /**
     * CHỨC NĂNG: Cập nhật hồ sơ Visual Style (khóa hàng, tăng version) & đồng bộ vector.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(VisualStyle $visualStyle, array $data, ?int $userId = null): VisualStyle
    {
        $style = DB::transaction(function () use ($visualStyle, $data, $userId): VisualStyle {
            /** @var VisualStyle $locked */
            $locked = VisualStyle::query()->whereKey($visualStyle->id)->lockForUpdate()->firstOrFail();

            $updates = [
                'updated_by' => $userId,
                'version'    => ((int) $locked->version) + 1,
            ];

            foreach (['name', 'description', 'reference_media_id', 'negative_prompt'] as $key) {
                if (array_key_exists($key, $data)) {
                    $updates[$key] = $key === 'name' ? trim((string) $data[$key]) : $data[$key];
                }
            }
            if (array_key_exists('design_type', $data) && $data['design_type'] !== null) {
                $updates['design_type'] = $data['design_type'];
            }
            if (array_key_exists('schema_version', $data) && $data['schema_version'] !== null) {
                $updates['schema_version'] = $data['schema_version'];
            }
            if (array_key_exists('field_locks_json', $data)) {
                $updates['field_locks_json'] = is_array($data['field_locks_json']) ? $data['field_locks_json'] : null;
            }
            if (array_key_exists('dna_json', $data)) {
                $rawDna = $data['dna_json'];
                $targetType = (string) ($updates['design_type'] ?? $locked->design_type ?? 'product_photo');
                $isV2 = ($updates['schema_version'] ?? $locked->schema_version) === '2.0' || $this->isV2Payload($data, is_array($rawDna) ? $rawDna : null);
                if ($isV2) {
                    $updates['schema_version'] = '2.0';
                }
                $updates['dna_json'] = is_array($rawDna)
                    ? ($isV2 ? VisualStyleDnaDefinition::normalizeDnaV2($rawDna, $targetType) : VisualStyleDnaDefinition::normalizeDna($rawDna))
                    : null;
            }
            if (array_key_exists('status', $data) && $data['status'] !== null) {
                $updates['status'] = $data['status'];
            }
            if (array_key_exists('is_enabled', $data) && $data['is_enabled'] !== null) {
                $updates['is_enabled'] = (bool) $data['is_enabled'];
            }

            $locked->fill($updates);
            $locked->save();

            if (array_key_exists('slug', $data) && ! empty($data['slug']) && $data['slug'] !== $locked->slug_text) {
                $locked->syncSlugNow($data['slug']);
            }
            $this->syncTaxonomy($locked, $data);
            if (array_key_exists('reference_media_id', $data)) {
                if (! empty($data['reference_media_id'])) {
                    $locked->syncMedia([(int) $data['reference_media_id']], 'reference');
                } else {
                    $locked->detachAllMedia('reference');
                }
            }
            if (array_key_exists('shots', $data) && is_array($data['shots'])) {
                $this->syncShots($locked, $data['shots']);
            }

            return $locked->fresh(['referenceMedia', 'categories', 'tags', 'shots']);
        });

        $this->syncEmbeddingsSafe($style);

        return $style;
    }

    /** CHỨC NĂNG: Gỡ media usages và xóa hồ sơ Visual Style trong transaction. */
    public function delete(VisualStyle $visualStyle): void
    {
        DB::transaction(static function () use ($visualStyle): void {
            $visualStyle->detachAllMedia('reference');
            $visualStyle->delete();
        });
    }

    /** @param array<string, mixed> $data @param ?array<string, mixed> $rawDna */
    private function isV2Payload(array $data, ?array $rawDna): bool
    {
        return ($data['schema_version'] ?? null) === '2.0'
            || ! empty($data['design_type'])
            || (is_array($rawDna) && (array_key_exists('typography', $rawDna) || array_key_exists('illustration', $rawDna) || array_key_exists('decoration', $rawDna)));
    }

    /** @return array{0: ?array<string, mixed>, 1: mixed} */
    private function resolveAnalysisProvenance(?string $taskRunId): array
    {
        if (empty($taskRunId)) {
            return [null, null];
        }
        $taskRun = SystemTaskRun::query()
            ->whereKey($taskRunId)
            ->where('module', 'visualstyle')
            ->where('task_type', 'visual_style.analyze')
            ->where('status', SystemTaskRun::STATUS_COMPLETED)
            ->first();
        if ($taskRun === null) {
            return [null, null];
        }
        $meta = is_array($taskRun->meta_json) ? $taskRun->meta_json : [];

        return [is_array($meta['analysis_meta_json'] ?? null) ? $meta['analysis_meta_json'] : null, $taskRun->completed_at ?? now()];
    }

    /** CHỨC NĂNG: Ghi nguồn gốc AI của DNA; lỗi thì bỏ qua để không chặn lưu Style. */
    private function recordProvenanceSafe(VisualStyle $style, array $dna, ?array $analysisMeta, ?int $userId): void
    {
        if (empty($analysisMeta['ai_run_id']) || $style->dna_json === null) {
            return;
        }
        try {
            $aiRun = AiRun::find($analysisMeta['ai_run_id']);
            if ($aiRun !== null) {
                AiProvenance::record($style, 'dna_json', json_encode($dna), $aiRun, $userId);
            }
        } catch (Throwable) {
            // Provenance không chặn lưu hồ sơ.
        }
    }

    /** CHỨC NĂNG: Đồng bộ danh mục và nhãn của Style. */
    private function syncTaxonomy(VisualStyle $style, array $data): void
    {
        $payload = [];
        foreach (['category_ids' => 'categories', 'new_categories' => 'new_categories', 'tag_ids' => 'tags', 'new_tags' => 'new_tags'] as $in => $out) {
            if (array_key_exists($in, $data)) {
                $payload[$out] = $data[$in] ?? [];
            }
        }
        if ($payload !== []) {
            $style->syncTaxonomyWithNew($payload);
        }
    }

    /** CHỨC NĂNG: Đồng bộ danh sách góc chụp của Style. */
    private function syncShots(VisualStyle $style, array $shots): void
    {
        $keptCodes = [];
        foreach ($shots as $index => $item) {
            $code = strtolower(trim((string) ($item['code'] ?? '')));
            if ($code === '') {
                continue;
            }
            $keptCodes[] = $code;
            VisualStyleShot::query()->updateOrCreate(
                ['visual_style_id' => $style->id, 'code' => $code],
                [
                    'name'                      => trim((string) $item['name']),
                    'description'               => $item['description'] ?? null,
                    'composition_override_json' => $item['composition_override_json'] ?? null,
                    'camera_override_json'      => $item['camera_override_json'] ?? null,
                    'prompt_suffix'             => $item['prompt_suffix'] ?? null,
                    'suggested_aspect_ratio'    => $item['suggested_aspect_ratio'] ?? '16:9',
                    'sort_order'                => isset($item['sort_order']) ? (int) $item['sort_order'] : ($index * 10),
                    'is_active'                 => array_key_exists('is_active', $item) ? (bool) $item['is_active'] : true,
                ],
            );
        }
        $style->shots()->whereNotIn('code', $keptCodes)->delete();
    }

    /** Tự đồng bộ chỉ mục vector khi Style đang hoạt động (fail-safe không chặn lưu hồ sơ). */
    private function syncEmbeddingsSafe(VisualStyle $style): void
    {
        $service = $this->embeddingService ?? (app()->bound(VisualStyleEmbeddingService::class) ? app(VisualStyleEmbeddingService::class) : null);
        if ($service === null) {
            return;
        }
        try {
            if ($style->isActive()) {
                $service->syncStyle($style);
            } else {
                $service->purgeStyle((int) $style->id);
            }
        } catch (Throwable $e) {
            Log::warning('[VisualStyle] Auto-sync embedding sau store/update thất bại (bỏ qua an toàn).', [
                'style_id' => $style->id,
                'error'    => $e->getMessage(),
            ]);
        }
    }
}
