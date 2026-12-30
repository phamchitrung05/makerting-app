<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Http\Requests\BatchAnalyzeVisualIngredientRequest;
use Modules\VisualStyle\Http\Requests\CreateVisualDraftStyleRequest;
use Modules\VisualStyle\Http\Requests\IngestApprovedVisualDesignRequest;
use Modules\VisualStyle\Http\Requests\StoreVisualIngredientBatchRequest;
use Modules\VisualStyle\Http\Requests\UpdateVisualIngredientRequest;
use Modules\VisualStyle\Http\Resources\VisualReferenceResource;
use Modules\VisualStyle\Http\Resources\VisualStyleResource;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Ingredients\ApprovedDesignIngestionService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientMetadataService;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị Kho Chất liệu Thiết kế 5 Ngăn &
 * Nạp Mẫu Khách Đã Chốt. Tìm và lưu ảnh từ web: `VisualIngredientDiscoveryController`.
 * =====================================================================
 */
class VisualIngredientController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualReferenceService $referenceService,
        private readonly ApprovedDesignIngestionService $approvedIngestion,
        private readonly VisualIngredientMetadataService $metadataService,
        private readonly VisualStylePythonClient $pythonClient,
        private readonly MediaUsageServiceContract $media,
        private readonly TaskTrackerContract $taskTracker,
        private readonly CoreAiWebSearchContract $webSearch,
    ) {}

    /** CHỨC NĂNG: Trả danh sách có lọc và phân trang. */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 24)));
        $sourceType = $request->filled('source_type') ? (string) $request->query('source_type') : null;
        $includeStyleImages = $request->boolean('include_style_images');
        $rawCounts = VisualReference::query()
            ->forLibrary($sourceType, $includeStyleImages)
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
            ->withExists('analyses')
            ->forLibrary($sourceType, $includeStyleImages)
            ->latest('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        } else {
            $query->where('status', '!=', VisualReference::STATUS_REVOKED);
        }

        if ($request->filled('ingredient_category') && $request->query('ingredient_category') !== 'all') {
            $query->where('ingredient_category', (string) $request->query('ingredient_category'));
        }
        if ($sourceType !== null) {
            $query->where('source_type', $sourceType);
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
                    ->orWhere('search_description', 'like', "%{$search}%")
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
    public function storeBatch(StoreVisualIngredientBatchRequest $request): JsonResponse
    {
        $validated = $request->validated();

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

    /**
     * CHỨC NĂNG: Cập nhật metadata & mô tả tìm kiếm chất liệu qua `VisualIngredientMetadataService`.
     * INPUT : UpdateVisualIngredientRequest $request, VisualReference $reference.
     * OUTPUT: JsonResponse. SIDE EFFECT: ghi DB và có thể xếp hàng đồng bộ vector ở job nền.
     */
    public function update(UpdateVisualIngredientRequest $request, VisualReference $reference): JsonResponse
    {
        $updated = $this->metadataService->update($reference, $request->validated());

        return BaseResponse::success([
            'reference' => (new VisualReferenceResource($updated))->resolve($request),
        ], 'Đã cập nhật thông tin chất liệu.');
    }

    /** CHỨC NĂNG: Nạp mẫu khách đã chốt vào kho và trả đề xuất gắn Style. */
    public function ingestApprovedOrder(IngestApprovedVisualDesignRequest $request): JsonResponse
    {
        $validated = $request->validated();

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

    /** CHỨC NĂNG: Tạo Style nháp từ DNA của 1 chất liệu. */
    public function createDraftStyle(CreateVisualDraftStyleRequest $request, VisualReference $reference): JsonResponse
    {
        $validated = $request->validated();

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

    /** CHỨC NĂNG: Xếp hàng giải mã DNA cho nhiều chất liệu. */
    public function batchAnalyze(BatchAnalyzeVisualIngredientRequest $request): JsonResponse
    {
        $validated = $request->validated();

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

    /** CHỨC NĂNG: Tạo tiến trình TaskCenter và xếp hàng giải mã DNA cho 1 chất liệu. */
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
