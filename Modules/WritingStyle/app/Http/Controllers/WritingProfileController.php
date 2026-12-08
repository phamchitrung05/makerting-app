<?php

namespace Modules\WritingStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Models\AiProvenance;
use Modules\CoreAi\Models\AiRun;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\WritingStyle\Adapters\WritingProfileAnalyzeTaskCenterAdapter;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Http\Requests\StoreWritingProfileRequest;
use Modules\WritingStyle\Http\Requests\UpdateWritingProfileRequest;
use Modules\WritingStyle\Http\Resources\WritingProfileResource;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Modules\WritingStyle\Services\TextIngestionService;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Modules\WritingStyle\Services\WritingPromptPack;
use Modules\WritingStyle\Services\WritingStyleLabService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD hồ sơ Writing Profile & cấp Blueprint/Options.
 * =====================================================================
 *
 * Cung cấp các endpoint trong nhóm `/api/v1/admin/writing-style`:
 * - GET    /options          : Trả `dna_blueprint`, `empty_dna`, enums, giới hạn mẫu & `text_models`.
 * - GET    /profiles         : Danh sách phân trang kèm lọc + `status_counts` KPI.
 * - POST   /profiles         : Lưu hồ sơ mới (từ kết quả phân tích hoặc nháp), đồng bộ samples/slug/taxonomy.
 * - GET    /profiles/{id}    : Chi tiết hồ sơ (đã hydrate theo blueprint mới nhất) + bài mẫu.
 * - PUT    /profiles/{id}    : Cập nhật hồ sơ, `overrides_json`, tự biên dịch lại `compiled_system_prompt`.
 * - DELETE /profiles/{id}    : Xóa mềm hồ sơ (`SoftDeletes`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Request / FormRequest đã validate + WritingProfile route model binding.
 * - OUTPUT: BaseResponse chuẩn (200/201/204).
 * =====================================================================
 */
class WritingProfileController extends Controller
{
    public function __construct(
        protected readonly DnaBlueprintService $blueprint,
        protected readonly WritingProfileSnapshotService $snapshots,
        protected readonly TextIngestionService $ingestion,
        protected readonly WritingStyleLabService $labService,
    ) {}

    /**
     * =====================================================================
     * GET /api/v1/admin/writing-style/options
     * =====================================================================
     * CHỨC NĂNG: Cấp cấu hình Blueprint 7 DNA, enum chuẩn và danh sách model văn bản.
     * INPUT: không. OUTPUT: JsonResponse 200 BaseResponse::success.
     * =====================================================================
     */
    public function options(): JsonResponse
    {
        $mapEnum = static fn (array $cases): array => array_map(
            static fn ($case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            $cases,
        );

        $textModelsData = $this->labService->usableTextModels();

        return BaseResponse::success([
            'prompt_version'             => WritingPromptPack::version(),
            'dna_blueprint'              => $this->blueprint->forUi(),
            'blueprints_by_content_type' => $this->blueprint->forAllContentTypes(),
            'empty_dna'                  => $this->blueprint->emptyDna(),
            'content_types'              => $mapEnum(WritingContentType::cases()),
            'statuses'                   => $mapEnum(WritingProfileStatus::cases()),
            'sample_source_types'        => $mapEnum(SampleSourceType::cases()),
            'sample_limits'              => config('writingstyle.samples', []),
            'lab_defaults'               => config('writingstyle.lab', []),
            'text_models'                => $textModelsData['models'],
            'default_text_model_id'      => $textModelsData['default_model_id'],
        ], 'Lấy cấu hình Writing Style thành công');
    }

    /**
     * =====================================================================
     * GET /api/v1/admin/writing-style/profiles
     * =====================================================================
     * CHỨC NĂNG: Danh sách phân trang hồ sơ Writing Profile kèm bộ lọc & KPI.
     * INPUT: Request (search, status, content_type, category_id, tag_id, is_active, language, sort, per_page).
     * OUTPUT: JsonResponse 200 BaseResponse::success (`items`, `itemsLength`, `status_counts`, `meta.pagination`).
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 12), 1), 100);
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $contentType = trim((string) $request->query('content_type', ''));
        $language = trim((string) $request->query('language', ''));
        $categoryId = $request->query('category_id');
        $tagId = $request->query('tag_id');
        $sort = trim((string) $request->query('sort', 'newest'));

        $rawCounts = WritingProfile::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $countOf = static fn (string $key): int => (int) ($rawCounts[$key] ?? 0);
        $draftCount = $countOf(WritingProfileStatus::Draft->value);
        $analyzingCount = $countOf(WritingProfileStatus::Analyzing->value);
        $failedCount = $countOf(WritingProfileStatus::Failed->value);
        $analyzedCount = $countOf(WritingProfileStatus::Analyzed->value);
        $activeCount = $countOf(WritingProfileStatus::Active->value);
        $archivedCount = $countOf(WritingProfileStatus::Archived->value);

        $statusCounts = [
            'all'       => $activeCount + $analyzedCount + $draftCount + $analyzingCount + $failedCount + $archivedCount,
            'active'    => $activeCount,
            'analyzed'  => $analyzedCount,
            'draft'     => $draftCount,
            'analyzing' => $analyzingCount,
            'failed'    => $failedCount,
            'pending'   => $draftCount + $analyzingCount + $failedCount,
            'archived'  => $archivedCount,
        ];

        $query = WritingProfile::query()
            ->with(['categories', 'tags'])
            ->withCount('samples')
            ->when($search !== '', static function ($q) use ($search): void {
                $q->where(static function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhereHas('tags', static fn ($tq) => $tq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('categories', static fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status !== '' && $status !== 'all', static function ($q) use ($status): void {
                if ($status === 'pending') {
                    $q->whereIn('status', [
                        WritingProfileStatus::Draft->value,
                        WritingProfileStatus::Analyzing->value,
                        WritingProfileStatus::Failed->value,
                    ]);

                    return;
                }

                $q->where('status', $status);
            })
            ->when($contentType !== '', static fn ($q) => $q->where('content_type', $contentType))
            ->when($language !== '', static fn ($q) => $q->where('language', $language))
            ->when(is_numeric($categoryId), static function ($q) use ($categoryId): void {
                $q->whereHas('categories', static fn ($cq) => $cq->where('categories.id', (int) $categoryId));
            })
            ->when(is_numeric($tagId), static function ($q) use ($tagId): void {
                $q->whereHas('tags', static fn ($tq) => $tq->where('tags.id', (int) $tagId));
            })
            ->when(
                $request->has('is_active') && $request->query('is_active') !== '',
                static fn ($q) => $q->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN)),
            );

        match ($sort) {
            'name'       => $query->orderBy('name')->latest('id'),
            'confidence' => $query->orderByDesc('dna_json->confidence')->latest('id'),
            default      => $query->orderByDesc('is_default')->latest('id'),
        };

        $paginator = $query->paginate($perPage);
        $paginator->through(
            static fn (WritingProfile $profile): array => (new WritingProfileResource($profile))->resolve($request),
        );

        return BaseResponse::success([
            'items'         => $paginator->items(),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $statusCounts,
        ], 'Lấy danh sách Writing Profile thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * =====================================================================
     * POST /api/v1/admin/writing-style/profiles
     * =====================================================================
     * CHỨC NĂNG: Lưu hồ sơ Writing Profile mới (kèm samples, DNA, overrides,
     * compiled_system_prompt, slug và taxonomy) trong DB::transaction.
     * INPUT: StoreWritingProfileRequest $request.
     * OUTPUT: JsonResponse 201 BaseResponse::created.
     * =====================================================================
     */
    public function store(StoreWritingProfileRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $samplesPayload = null;
        $metrics = is_array($data['metrics_json'] ?? null) ? $data['metrics_json'] : null;

        if (! empty($data['samples']) && is_array($data['samples'])) {
            $ingested = $this->ingestion->ingestMany($data['samples']);
            $samplesPayload = array_map(
                static fn ($dto): array => $dto->toArray(),
                $ingested['samples'],
            );
            $metrics = $ingested['aggregated_metrics'];
        }

        $profile = DB::transaction(function () use ($data, $userId, $samplesPayload, $metrics): WritingProfile {
            $taskMeta = [];
            $analyzedAt = null;
            $compiledFromTask = null;

            if (! empty($data['analysis_task_run_id'])) {
                $taskRun = SystemTaskRun::query()
                    ->whereKey($data['analysis_task_run_id'])
                    ->where('module', WritingProfileAnalyzeTaskCenterAdapter::MODULE)
                    ->where('task_type', WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE)
                    ->where('status', SystemTaskRun::STATUS_COMPLETED)
                    ->first();

                if ($taskRun !== null) {
                    $taskMeta = is_array($taskRun->meta_json) ? $taskRun->meta_json : [];
                    $analyzedAt = $taskRun->completed_at ?? now();
                    $compiledFromTask = is_string($taskMeta['compiled_system_prompt'] ?? null)
                        ? $taskMeta['compiled_system_prompt']
                        : null;
                }
            }

            if ($samplesPayload === null && is_array($taskMeta['samples'] ?? null)) {
                $samplesPayload = $taskMeta['samples'];
            }
            if ($metrics === null && is_array($taskMeta['metrics_json'] ?? null)) {
                $metrics = $taskMeta['metrics_json'];
            }

            $contentType = (string) ($data['content_type'] ?? WritingContentType::Article->value);
            $rawDna = is_array($data['dna_json'] ?? null)
                ? $data['dna_json']
                : (is_array($taskMeta['dna_json'] ?? null) ? $taskMeta['dna_json'] : null);

            $overrides = is_array($data['overrides_json'] ?? null) ? $data['overrides_json'] : null;

            if ($rawDna === null && $overrides !== null) {
                $rawDna = $this->blueprint->emptyDna($contentType);
            }

            $hydratedDna = $rawDna !== null ? $this->blueprint->hydrate($rawDna, [], $contentType) : null;
            $analysisMeta = is_array($taskMeta['analysis_meta_json'] ?? null)
                ? $taskMeta['analysis_meta_json']
                : null;

            $compiledPrompt = trim((string) ($data['compiled_system_prompt'] ?? ''));
            if ($compiledPrompt === '' && $hydratedDna !== null) {
                $compiledPrompt = $this->snapshots->compilePrompt(
                    $hydratedDna,
                    $metrics ?? [],
                    $overrides ?? [],
                    $contentType,
                );
            }
            if ($compiledPrompt === '' && $compiledFromTask !== null) {
                $compiledPrompt = $compiledFromTask;
            }

            $isDefault = (bool) ($data['is_default'] ?? false);
            if ($isDefault) {
                WritingProfile::query()->where('is_default', true)->update(['is_default' => false]);
            }

            $defaultStatus = $hydratedDna !== null
                ? WritingProfileStatus::Analyzed->value
                : WritingProfileStatus::Draft->value;

            $profile = WritingProfile::query()->create([
                'name'                   => trim((string) $data['name']),
                'description'            => $data['description'] ?? null,
                'content_type'           => $contentType,
                'objective'              => $data['objective'] ?? null,
                'language'               => $data['language'] ?? 'vi',
                'status'                 => $data['status'] ?? $defaultStatus,
                'is_active'              => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'is_default'             => $isDefault,
                'dna_schema_version'     => $this->blueprint->schemaVersion($contentType),
                'dna_json'               => $hydratedDna,
                'metrics_json'           => $metrics,
                'overrides_json'         => $overrides,
                'compiled_system_prompt' => $compiledPrompt !== '' ? $compiledPrompt : null,
                'analysis_meta_json'     => $analysisMeta,
                'version'                => 1,
                'analyzed_at'            => $analyzedAt ?? ($hydratedDna !== null ? now() : null),
                'created_by'             => $userId,
                'updated_by'             => $userId,
            ]);

            if (is_array($samplesPayload) && $samplesPayload !== []) {
                foreach (array_values($samplesPayload) as $idx => $sampleItem) {
                    if (! is_array($sampleItem)) {
                        continue;
                    }
                    $profile->samples()->create([
                        'source_type'  => (string) ($sampleItem['source_type'] ?? SampleSourceType::Paste->value),
                        'source_label' => $sampleItem['source_label'] ?? null,
                        'source_url'   => $sampleItem['source_url'] ?? null,
                        'raw_content'  => (string) ($sampleItem['raw_content'] ?? ''),
                        'word_count'   => (int) ($sampleItem['word_count'] ?? 0),
                        'metrics_json' => is_array($sampleItem['metrics_json'] ?? null)
                            ? $sampleItem['metrics_json']
                            : (is_array($sampleItem['metrics'] ?? null) ? $sampleItem['metrics'] : null),
                        'sort_order'   => isset($sampleItem['sort_order']) ? (int) $sampleItem['sort_order'] : $idx,
                    ]);
                }
            }

            if (! empty($analysisMeta['ai_run_id']) && $profile->dna_json !== null) {
                $this->recordProvenance($profile, (int) $analysisMeta['ai_run_id'], $profile->dna_json, $userId);
            }

            if (! empty($data['slug'])) {
                $profile->syncSlugNow($data['slug']);
            }

            $this->syncTaxonomy($profile, $data);

            return $profile->fresh(['samples', 'categories', 'tags']);
        });

        return BaseResponse::created(
            (new WritingProfileResource($profile))->resolve($request),
            'Tạo hồ sơ Writing Profile thành công',
        );
    }

    /**
     * =====================================================================
     * GET /api/v1/admin/writing-style/profiles/{profile}
     * =====================================================================
     * CHỨC NĂNG: Trả chi tiết 1 Writing Profile kèm bài mẫu & taxonomy.
     * INPUT: Request $request, WritingProfile $profile.
     * OUTPUT: JsonResponse 200 BaseResponse::success.
     * =====================================================================
     */
    public function show(Request $request, WritingProfile $profile): JsonResponse
    {
        $profile->load(['samples', 'categories', 'tags']);

        return BaseResponse::success(
            (new WritingProfileResource($profile))->resolve($request),
            'Lấy chi tiết Writing Profile thành công',
        );
    }

    /**
     * =====================================================================
     * PUT /api/v1/admin/writing-style/profiles/{profile}
     * =====================================================================
     * CHỨC NĂNG: Cập nhật hồ sơ, tinh chỉnh `overrides_json`, đồng bộ samples
     * và tự động biên dịch lại `compiled_system_prompt`.
     * INPUT: UpdateWritingProfileRequest $request, WritingProfile $profile.
     * OUTPUT: JsonResponse 200 BaseResponse::success.
     * =====================================================================
     */
    public function update(UpdateWritingProfileRequest $request, WritingProfile $profile): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $samplesPayload = null;
        $ingestedMetrics = null;
        if (array_key_exists('samples', $data) && is_array($data['samples']) && $data['samples'] !== []) {
            $ingested = $this->ingestion->ingestMany($data['samples']);
            $samplesPayload = array_map(
                static fn ($dto): array => $dto->toArray(),
                $ingested['samples'],
            );
            $ingestedMetrics = $ingested['aggregated_metrics'];
        }

        $updated = DB::transaction(function () use ($profile, $data, $userId, $samplesPayload, $ingestedMetrics): WritingProfile {
            /** @var WritingProfile $locked */
            $locked = WritingProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();

            $updates = [
                'updated_by' => $userId,
                'version'    => ((int) $locked->version) + 1,
            ];

            if (array_key_exists('name', $data)) {
                $updates['name'] = trim((string) $data['name']);
            }
            if (array_key_exists('description', $data)) {
                $updates['description'] = $data['description'];
            }
            if (array_key_exists('content_type', $data) && $data['content_type'] !== null) {
                $updates['content_type'] = $data['content_type'];
            }
            if (array_key_exists('objective', $data)) {
                $updates['objective'] = $data['objective'];
            }
            if (array_key_exists('language', $data) && $data['language'] !== null) {
                $updates['language'] = $data['language'];
            }
            if (array_key_exists('status', $data) && $data['status'] !== null) {
                $updates['status'] = $data['status'];
            }
            if (array_key_exists('is_active', $data) && $data['is_active'] !== null) {
                $updates['is_active'] = (bool) $data['is_active'];
            }
            if (array_key_exists('is_default', $data) && $data['is_default'] !== null) {
                $isDefault = (bool) $data['is_default'];
                if ($isDefault) {
                    WritingProfile::query()
                        ->whereKeyNot($locked->id)
                        ->where('is_default', true)
                        ->update(['is_default' => false]);
                }
                $updates['is_default'] = $isDefault;
            }

            $effectiveContentType = (string) ($updates['content_type'] ?? $locked->content_type ?? '');

            if (array_key_exists('dna_json', $data)) {
                $updates['dna_json'] = is_array($data['dna_json'])
                    ? $this->blueprint->hydrate($data['dna_json'], [], $effectiveContentType)
                    : null;
                $updates['dna_schema_version'] = $this->blueprint->schemaVersion($effectiveContentType);
            }

            if (array_key_exists('overrides_json', $data)) {
                $updates['overrides_json'] = is_array($data['overrides_json']) ? $data['overrides_json'] : null;
            }

            if ($ingestedMetrics !== null) {
                $updates['metrics_json'] = $ingestedMetrics;
            } elseif (array_key_exists('metrics_json', $data)) {
                $updates['metrics_json'] = is_array($data['metrics_json']) ? $data['metrics_json'] : null;
            }

            $effectiveRawDna = array_key_exists('dna_json', $updates)
                ? $updates['dna_json']
                : (is_array($locked->dna_json) ? $locked->dna_json : null);
            $effectiveOverrides = array_key_exists('overrides_json', $updates)
                ? ($updates['overrides_json'] ?? [])
                : (is_array($locked->overrides_json) ? $locked->overrides_json : []);
            $effectiveMetrics = array_key_exists('metrics_json', $updates)
                ? ($updates['metrics_json'] ?? [])
                : (is_array($locked->metrics_json) ? $locked->metrics_json : []);

            if (array_key_exists('compiled_system_prompt', $data) && trim((string) $data['compiled_system_prompt']) !== '') {
                $updates['compiled_system_prompt'] = trim((string) $data['compiled_system_prompt']);
            } elseif (
                $effectiveRawDna !== null
                && (array_key_exists('dna_json', $data) || array_key_exists('overrides_json', $data) || array_key_exists('metrics_json', $data) || array_key_exists('content_type', $data) || $ingestedMetrics !== null)
            ) {
                $updates['compiled_system_prompt'] = $this->snapshots->compilePrompt(
                    $effectiveRawDna,
                    $effectiveMetrics,
                    $effectiveOverrides,
                    $effectiveContentType,
                );
            }

            $locked->fill($updates);
            $locked->save();

            if (array_key_exists('samples', $data)) {
                $locked->samples()->delete();
                if (is_array($samplesPayload)) {
                    foreach ($samplesPayload as $sampleItem) {
                        $locked->samples()->create($sampleItem);
                    }
                }
            }

            if (array_key_exists('slug', $data) && ! empty($data['slug']) && $data['slug'] !== $locked->slug_text) {
                $locked->syncSlugNow($data['slug']);
            }

            $this->syncTaxonomy($locked, $data);

            return $locked->fresh(['samples', 'categories', 'tags']);
        });

        return BaseResponse::success(
            (new WritingProfileResource($updated))->resolve($request),
            'Cập nhật hồ sơ Writing Profile thành công',
        );
    }

    /**
     * =====================================================================
     * DELETE /api/v1/admin/writing-style/profiles/{profile}
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm hồ sơ Writing Profile (`SoftDeletes`).
     * INPUT: WritingProfile $profile. OUTPUT: JsonResponse 204 BaseResponse::noContent.
     * =====================================================================
     */
    public function destroy(WritingProfile $profile): JsonResponse
    {
        DB::transaction(static function () use ($profile): void {
            if ($profile->is_default) {
                $profile->forceFill(['is_default' => false])->save();
            }
            $profile->delete();
        });

        return BaseResponse::noContent();
    }

    /**
     * CHỨC NĂNG: Đồng bộ categories/tags/new_tags khi request có truyền trường tương ứng.
     *
     * @param  array<string, mixed>  $data
     */
    protected function syncTaxonomy(WritingProfile $profile, array $data): void
    {
        $payload = [];

        if (array_key_exists('category_ids', $data)) {
            $payload['categories'] = $data['category_ids'] ?? [];
        }
        if (array_key_exists('new_categories', $data)) {
            $payload['new_categories'] = $data['new_categories'] ?? [];
        }
        if (array_key_exists('tag_ids', $data)) {
            $payload['tags'] = $data['tag_ids'] ?? [];
        }
        if (array_key_exists('new_tags', $data)) {
            $payload['new_tags'] = $data['new_tags'] ?? [];
        }

        if ($payload !== []) {
            $profile->syncTaxonomyWithNew($payload);
        }
    }

    /**
     * CHỨC NĂNG: Ghi vết AI Provenance an toàn (không chặn giao dịch lưu hồ sơ nếu lỗi).
     *
     * @param  array<string, mixed>  $dna
     */
    protected function recordProvenance(WritingProfile $profile, int $aiRunId, array $dna, ?int $userId): void
    {
        try {
            $aiRun = AiRun::query()->find($aiRunId);
            if ($aiRun !== null) {
                AiProvenance::record(
                    $profile,
                    'dna_json',
                    (string) json_encode($dna, JSON_UNESCAPED_UNICODE),
                    $aiRun,
                    $userId,
                );
            }
        } catch (Throwable) {
            // Provenance không chặn thao tác lưu hồ sơ.
        }
    }
}
