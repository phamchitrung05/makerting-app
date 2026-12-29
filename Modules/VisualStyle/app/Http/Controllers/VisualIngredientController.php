<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Http\Resources\VisualReferenceResource;
use Modules\VisualStyle\Http\Resources\VisualStyleResource;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Ingredients\ApprovedDesignIngestionService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDiscoveryService;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị Kho Chất liệu Thiết kế 5 Ngăn,
 * Nạp Mẫu Khách Đã Chốt & Khám phá/Lưu Chất liệu Phẳng (`< 320` dòng).
 * =====================================================================
 */
class VisualIngredientController extends Controller
{
    public function __construct(
        private readonly VisualReferenceService $referenceService,
        private readonly ApprovedDesignIngestionService $approvedIngestion,
        private readonly VisualIngredientDiscoveryService $discovery,
        private readonly VisualStylePythonClient $pythonClient,
        private readonly MediaUsageServiceContract $media,
        private readonly TaskTrackerContract $taskTracker,
        private readonly CoreAiWebSearchContract $webSearch,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 24)));
        $rawCounts = VisualReference::query()
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->selectRaw('ingredient_category, COUNT(*) as aggregate')
            ->groupBy('ingredient_category')
            ->pluck('aggregate', 'ingredient_category');

        $categoryCounts = ['all' => 0];
        foreach (VisualIngredientCategory::values() as $catVal) {
            $cnt = (int) ($rawCounts[$catVal] ?? 0);
            $categoryCounts[$catVal] = $cnt;
            $categoryCounts['all'] += $cnt;
        }

        $query = VisualReference::query()
            ->with(['mediaAsset', 'latestAnalysis'])
            ->latest('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        } else {
            $query->where('status', '!=', VisualReference::STATUS_REVOKED);
        }

        if ($request->filled('ingredient_category') && $request->query('ingredient_category') !== 'all') {
            $query->where('ingredient_category', (string) $request->query('ingredient_category'));
        }
        if ($request->filled('source_type')) {
            $query->where('source_type', (string) $request->query('source_type'));
        }
        if ($request->filled('pinterest_board_id')) {
            $query->where('pinterest_board_id', (int) $request->integer('pinterest_board_id'));
        }
        if ($request->filled('analyzed')) {
            $wantAnalyzed = filter_var($request->query('analyzed'), FILTER_VALIDATE_BOOLEAN);
            $wantAnalyzed ? $query->whereHas('latestAnalysis') : $query->whereDoesntHave('latestAnalysis');
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(static function ($sub) use ($search): void {
                $sub->where('title', 'like', "%{$search}%")
                    ->orWhere('source_note', 'like', "%{$search}%")
                    ->orWhere('source_url', 'like', "%{$search}%");
            });
        }

        $paginator = $query->paginate($perPage);

        return BaseResponse::success([
            'items'           => VisualReferenceResource::collection($paginator->items())->resolve($request),
            'category_counts' => $categoryCounts,
            'options'         => [
                'categories'            => VisualIngredientCategory::options(),
                'roles'                 => VisualReferenceRole::options(),
                'web_search_configured' => $this->webSearch->isConfigured(),
            ],
            'pagination'      => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    /** Lưu nhanh lô ảnh từ Dán `Ctrl + V` / Kéo thả (`media_asset_ids`) vào ngăn chất liệu ở chế độ 0đ LLM. */
    public function storeBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'media_asset_ids'     => ['required', 'array', 'min:1', 'max:30'],
            'media_asset_ids.*'   => ['required', 'integer', 'exists:media_assets,id'],
            'ingredient_category' => ['required', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'source_type'         => ['nullable', 'string', 'in:' . implode(',', VisualReferenceSource::values())],
            'title_prefix'        => ['nullable', 'string', 'max:140'],
            'tags'                => ['nullable', 'array'],
            'tags.*'              => ['string', 'max:60'],
            'run_analysis'        => ['nullable', 'boolean'],
            'design_type'         => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $created = [];
        $taskRunIds = [];

        foreach ($validated['media_asset_ids'] as $idx => $assetId) {
            [$sha, $metrics] = $this->measureAssetZeroLlm((int) $assetId);
            $title = ! empty($validated['title_prefix'])
                ? trim($validated['title_prefix']) . (count($validated['media_asset_ids']) > 1 ? ' #' . ($idx + 1) : '')
                : null;

            $ref = $this->referenceService->createReference([
                'media_asset_id'      => (int) $assetId,
                'title'               => $title,
                'ingredient_category' => $validated['ingredient_category'],
                'source_type'         => $validated['source_type'] ?? VisualReferenceSource::Upload->value,
                'tags'                => $validated['tags'] ?? null,
                'sha256'              => $metrics['sha256'] ?? $sha,
                'phash'               => $metrics['phash'] ?? null,
                'dhash'               => $metrics['dhash'] ?? null,
                'python_metrics_json' => $metrics,
            ], $userId);

            if ((bool) ($validated['run_analysis'] ?? false)) {
                $taskRunIds[] = $this->queueAnalysis($ref, $validated['design_type'] ?? null, $userId);
            }
            $created[] = (new VisualReferenceResource($ref->load(['mediaAsset', 'latestAnalysis'])))->resolve($request);
        }

        return BaseResponse::created([
            'items'        => $created,
            'task_run_ids' => $taskRunIds,
        ], 'Đã nạp ' . count($created) . ' chất liệu vào kho.');
    }

    public function update(Request $request, VisualReference $reference): JsonResponse
    {
        $validated = $request->validate([
            'title'               => ['sometimes', 'nullable', 'string', 'max:180'],
            'ingredient_category' => ['sometimes', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'source_note'         => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tags'                => ['sometimes', 'nullable', 'array'],
            'tags.*'              => ['string', 'max:60'],
        ]);

        $patch = [];
        foreach (['title', 'ingredient_category', 'source_note'] as $field) {
            if (array_key_exists($field, $validated)) {
                $patch[$field] = is_string($validated[$field]) ? (trim($validated[$field]) ?: null) : $validated[$field];
            }
        }
        if (array_key_exists('tags', $validated)) {
            $patch['tags_json'] = is_array($validated['tags'])
                ? array_values(array_unique(array_filter(array_map('trim', $validated['tags']))))
                : null;
        }
        if ($patch !== []) {
            $reference->update($patch);
        }

        return BaseResponse::success([
            'reference' => (new VisualReferenceResource($reference->fresh(['mediaAsset', 'latestAnalysis'])))->resolve($request),
        ], 'Đã cập nhật thông tin chất liệu.');
    }

    public function ingestApprovedOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'media_asset_id'            => ['required', 'integer', 'exists:media_assets,id'],
            'order_id'                  => ['nullable', 'integer', 'min:1'],
            'title'                     => ['nullable', 'string', 'max:180'],
            'source_note'               => ['nullable', 'string', 'max:2000'],
            'tags'                      => ['nullable', 'array'],
            'tags.*'                    => ['string', 'max:60'],
            'design_type'               => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
            'analyze_sync'              => ['nullable', 'boolean'],
            'auto_create_draft_style'   => ['nullable', 'boolean'],
            'auto_attach_matched_style' => ['nullable', 'boolean'],
            'draft_style_name'          => ['nullable', 'string', 'max:180'],
            'force'                     => ['nullable', 'boolean'],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $result = $this->approvedIngestion->ingestApprovedDesign($validated, $userId);

        return BaseResponse::success([
            'status'              => $result['status'],
            'duplicate_type'      => $result['duplicate_type'],
            'duplicate_of_id'     => $result['duplicate_of_id'],
            'reference'           => $result['reference']
                ? (new VisualReferenceResource($result['reference']))->resolve($request)
                : null,
            'recommendation'      => $result['recommendation'],
            'created_draft_style' => $result['created_draft_style']
                ? (new VisualStyleResource($result['created_draft_style']))->resolve($request)
                : null,
            'task_run_id'         => $result['task_run_id'],
        ], $result['status'] === 'duplicate_skipped'
            ? 'Mẫu thiết kế này trùng/gần trùng với mẫu đã có trong kho nên đã bỏ qua.'
            : 'Đã nạp mẫu thiết kế khách đã chốt an toàn (khóa riêng tư thương hiệu).');
    }

    public function createDraftStyle(Request $request, VisualReference $reference): JsonResponse
    {
        $validated = $request->validate([
            'name'        => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'design_type' => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
        ]);

        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $style = $this->approvedIngestion->createDraftStyleFromReference($reference, $validated, $userId);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::created([
            'style' => (new VisualStyleResource($style))->resolve($request),
        ], 'Đã tạo hồ sơ Visual Style nháp điền sẵn 8 DNA sạch.');
    }

    public function searchTopic(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'query'               => ['required', 'string', 'max:200'],
            'ingredient_category' => ['nullable', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'site_filter'         => ['nullable', 'string', 'max:100'],
            'limit'               => ['nullable', 'integer', 'min:1', 'max:60'],
            'page'                => ['nullable', 'integer', 'min:1', 'max:10'],
            'exclude_terms'       => ['nullable', 'array'],
            'exclude_terms.*'     => ['string', 'max:60'],
        ]);

        try {
            $res = $this->discovery->searchByTopic(
                query: $validated['query'],
                ingredientCategory: $validated['ingredient_category'] ?? VisualIngredientCategory::DecorationMotif->value,
                siteFilter: array_key_exists('site_filter', $validated) ? $validated['site_filter'] : 'pinterest.com',
                limit: (int) ($validated['limit'] ?? 24),
                userId: $request->user()?->id ? (int) $request->user()->id : null,
                extraExcludeTerms: $validated['exclude_terms'] ?? [],
                page: (int) ($validated['page'] ?? 1),
            );
        } catch (AiGatewayException|InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success($res);
    }

    public function searchSimilar(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'visual_reference_id' => ['nullable', 'integer', 'exists:visual_references,id'],
            'image_url'           => ['nullable', 'string', 'url', 'max:1500'],
            'query_hint'          => ['nullable', 'string', 'max:500'],
            'ingredient_category' => ['nullable', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'limit'               => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        if (empty($validated['visual_reference_id']) && empty($validated['image_url'])) {
            return BaseResponse::error('Cần truyền visual_reference_id hoặc image_url để tìm ảnh tương tự.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $limit = (int) ($validated['limit'] ?? 24);

        try {
            if (! empty($validated['visual_reference_id'])) {
                $ref = VisualReference::query()->findOrFail((int) $validated['visual_reference_id']);
                $res = $this->discovery->findSimilarFromReference($ref, $validated['query_hint'] ?? null, $limit, $userId);
            } else {
                $res = $this->discovery->findSimilarByImageUrl(
                    imageUrl: (string) $validated['image_url'],
                    queryHint: $validated['query_hint'] ?? null,
                    ingredientCategory: $validated['ingredient_category'] ?? VisualIngredientCategory::DecorationMotif->value,
                    limit: $limit,
                    userId: $userId,
                );
            }
        } catch (AiGatewayException|InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success($res);
    }

    public function importSelected(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ingredient_category'       => ['required', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'items'                     => ['required', 'array', 'min:1', 'max:30'],
            'items.*.image_url'         => ['required', 'string', 'max:1500'],
            'items.*.title'             => ['nullable', 'string', 'max:200'],
            'items.*.source_link'       => ['nullable', 'string', 'max:1500'],
            'items.*.external_source_id'=> ['nullable', 'string', 'max:100'],
            'items.*.pinterest_board_id'=> ['nullable', 'integer', 'min:1'],
            'items.*.tags'              => ['nullable', 'array'],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $summary = $this->discovery->importSelectedImages($validated['items'], $validated['ingredient_category'], $userId);

        return BaseResponse::created([
            'imported_count'          => $summary['imported_count'],
            'skipped_duplicate_count' => $summary['skipped_duplicate_count'],
            'failed_count'            => $summary['failed_count'],
            'imported'                => VisualReferenceResource::collection($summary['imported'])->resolve($request),
            'skipped'                 => $summary['skipped'],
            'failed'                  => $summary['failed'],
        ], "Đã lưu {$summary['imported_count']} chất liệu vào kho (0đ LLM).");
    }

    public function batchAnalyze(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference_ids'   => ['required', 'array', 'min:1', 'max:20'],
            'reference_ids.*' => ['required', 'integer', 'exists:visual_references,id'],
            'design_type'     => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $refs = VisualReference::query()->whereIn('id', $validated['reference_ids'])->get();
        $tasks = [];
        foreach ($refs as $ref) {
            $tasks[] = [
                'visual_reference_id' => (int) $ref->id,
                'task_run_id'         => $this->queueAnalysis($ref, $validated['design_type'] ?? null, $userId),
            ];
        }

        return BaseResponse::accepted(['tasks' => $tasks], 'Đã xếp hàng giải mã 8 DNA V2 cho ' . count($tasks) . ' chất liệu.');
    }

    /** @return array{0: ?string, 1: ?array<string, mixed>} */
    private function measureAssetZeroLlm(int $assetId): array
    {
        try {
            $stream = $this->media->openReadStream($assetId);
            try {
                $binary = (string) stream_get_contents($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            if ($binary === '') {
                return [null, null];
            }

            return [hash('sha256', $binary), $this->pythonClient->analyzeImageBase64(base64_encode($binary), null, 6)];
        } catch (Throwable) {
            return [null, null];
        }
    }

    private function queueAnalysis(VisualReference $ref, ?string $designType, ?int $userId): string
    {
        $taskRun = $this->taskTracker->create(new CreateTaskRunDto(
            dedupeKey: "visual_reference:analyze_v2:{$ref->id}:r{$ref->revision}:" . uniqid('', true),
            module: 'visualstyle',
            taskType: 'visual_style.analyze_v2',
            title: "Giải mã 8 DNA chất liệu #{$ref->id} (r{$ref->revision})",
            taskableType: VisualReference::class,
            taskableId: (string) $ref->id,
            meta: [
                'visual_reference_id' => (int) $ref->id,
                'reference_revision'  => (int) $ref->revision,
                'design_type'         => $designType,
            ],
            initiatedBy: $userId,
        ));

        AnalyzeVisualReferenceJob::dispatch((int) $ref->id, $designType, $taskRun->id, $userId);

        return $taskRun->id;
    }
}
