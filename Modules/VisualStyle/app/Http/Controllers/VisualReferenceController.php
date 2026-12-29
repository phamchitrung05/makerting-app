<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Http\Requests\UpdateVisualReferencePermissionsRequest;
use Modules\VisualStyle\Http\Resources\VisualReferenceResource;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\VisualReferenceService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị kho Ảnh tham chiếu V2
 * (`/api/v1/admin/visual-style/visual-references`).
 * =====================================================================
 */
class VisualReferenceController extends Controller
{
    public function __construct(
        private readonly VisualReferenceService $referenceService,
        private readonly TaskTrackerContract $taskTracker,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 20)));
        $query = VisualReference::query()
            ->with(['mediaAsset', 'latestAnalysis'])
            ->latest('id');

        if ($request->filled('source_type')) {
            $query->where('source_type', (string) $request->query('source_type'));
        }
        if ($request->filled('ingredient_category')) {
            $query->where('ingredient_category', (string) $request->query('ingredient_category'));
        }
        if ($request->filled('usage_scope')) {
            $query->where('usage_scope', (string) $request->query('usage_scope'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(static function ($sub) use ($search): void {
                $sub->where('title', 'like', "%{$search}%")
                    ->orWhere('source_note', 'like', "%{$search}%");
            });
        }

        $paginator = $query->paginate($perPage);

        return BaseResponse::success([
            'items'      => VisualReferenceResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'media_asset_id'       => ['required', 'integer', 'exists:media_assets,id'],
            'title'                => ['nullable', 'string', 'max:180'],
            'ingredient_category'  => ['nullable', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'source_type'          => ['nullable', 'string', 'in:' . implode(',', VisualReferenceSource::values())],
            'source_url'           => ['nullable', 'string', 'max:1000'],
            'external_source_id'   => ['nullable', 'string', 'max:100'],
            'order_id'             => ['nullable', 'integer', 'min:1'],
            'source_note'          => ['nullable', 'string', 'max:2000'],
            'tags'                 => ['nullable', 'array'],
            'tags.*'               => ['string', 'max:60'],
            'usage_scope'          => ['nullable', 'string', 'in:' . implode(',', VisualReferenceUsageScope::values())],
            'allow_image_gen_ref'  => ['nullable', 'boolean'],
            'crop_rect'            => ['nullable', 'array'],
            'crop_rect.x'          => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.y'          => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.width'      => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'crop_rect.height'     => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'duplicate_family_key' => ['nullable', 'string', 'max:80'],
            'run_analysis'         => ['nullable', 'boolean'],
            'design_type'          => ['nullable', 'string', 'max:32'],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $ref = $this->referenceService->createReference($validated, $userId);

        $taskRunId = null;
        if ((bool) ($validated['run_analysis'] ?? false)) {
            $taskRun = $this->dispatchAnalysis($ref, $validated['design_type'] ?? null, $userId);
            $taskRunId = $taskRun->id;
        }

        return BaseResponse::created([
            'reference'   => (new VisualReferenceResource($ref->load(['mediaAsset', 'latestAnalysis'])))->resolve($request),
            'task_run_id' => $taskRunId,
        ], 'Đã tạo ảnh tham chiếu.');
    }

    public function updateCrop(Request $request, VisualReference $reference): JsonResponse
    {
        $validated = $request->validate([
            'crop_rect'        => ['nullable', 'array'],
            'crop_rect.x'      => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.y'      => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.width'  => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'crop_rect.height' => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'reanalyze'        => ['nullable', 'boolean'],
            'design_type'      => ['nullable', 'string', 'max:32'],
        ]);

        $updated = $this->referenceService->updateCrop($reference, $validated['crop_rect'] ?? null);
        $taskRunId = null;
        if ((bool) ($validated['reanalyze'] ?? false)) {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $taskRunId = $this->dispatchAnalysis($updated, $validated['design_type'] ?? null, $userId)->id;
        }

        return BaseResponse::success([
            'reference'   => (new VisualReferenceResource($updated->load(['mediaAsset', 'latestAnalysis'])))->resolve($request),
            'task_run_id' => $taskRunId,
        ], 'Đã cập nhật vùng crop và tăng revision.');
    }

    public function duplicates(Request $request, VisualReference $reference): JsonResponse
    {
        $maxHamming = max(0, min(32, (int) $request->integer('max_hamming_distance', 8)));

        return BaseResponse::success($this->referenceService->findDuplicatesFor($reference, $maxHamming));
    }

    public function analyze(Request $request, VisualReference $reference): JsonResponse
    {
        $validated = $request->validate([
            'design_type' => ['nullable', 'string', 'max:32'],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $taskRun = $this->dispatchAnalysis($reference, $validated['design_type'] ?? null, $userId);

        return BaseResponse::accepted([
            'visual_reference_id' => (int) $reference->id,
            'task_run_id'         => $taskRun->id,
            'status'              => $taskRun->status,
        ], 'Đã xếp hàng phân tích 8 DNA V2.');
    }

    /**
     * CHỨC NĂNG: Cập nhật phạm vi sử dụng hoặc thu hồi quyền 1 ảnh tham chiếu và tự đồng bộ chỉ mục vector.
     * INPUT : UpdateVisualReferencePermissionsRequest $request, VisualReference $reference.
     * OUTPUT: JsonResponse. SIDE EFFECT: cập nhật DB & xóa/đồng bộ vector.
     */
    public function updatePermissions(
        UpdateVisualReferencePermissionsRequest $request,
        VisualReference $reference,
    ): JsonResponse {
        $updated = $this->referenceService->updatePermissions($reference, $request->validated());

        return BaseResponse::success([
            'reference' => (new VisualReferenceResource($updated->load(['mediaAsset', 'latestAnalysis'])))->resolve($request),
        ], $updated->status === VisualReference::STATUS_REVOKED
            ? 'Đã thu hồi quyền ảnh tham chiếu và gỡ khỏi chỉ mục tìm kiếm.'
            : 'Đã cập nhật quyền sử dụng ảnh tham chiếu.');
    }

    /**
     * CHỨC NĂNG: Thu hồi nhanh quyền sử dụng 1 ảnh tham chiếu (ngưng dùng cho tìm kiếm & sinh ảnh).
     * INPUT : Request $request, VisualReference $reference. OUTPUT: JsonResponse. SIDE EFFECT: cập nhật DB & xóa vector.
     */
    public function revoke(Request $request, VisualReference $reference): JsonResponse
    {
        $reason = is_string($request->input('reason')) ? $request->input('reason') : null;
        $updated = $this->referenceService->revokeReference($reference, $reason);

        return BaseResponse::success([
            'reference' => (new VisualReferenceResource($updated->load(['mediaAsset', 'latestAnalysis'])))->resolve($request),
        ], 'Đã thu hồi quyền ảnh tham chiếu và gỡ khỏi chỉ mục tìm kiếm.');
    }

    private function dispatchAnalysis(VisualReference $reference, ?string $designType, ?int $userId)
    {
        $taskRun = $this->taskTracker->create(new CreateTaskRunDto(
            dedupeKey: "visual_reference:analyze_v2:{$reference->id}:r{$reference->revision}:" . uniqid('', true),
            module: 'visualstyle',
            taskType: 'visual_style.analyze_v2',
            title: "Giải mã 8 DNA ảnh #{$reference->id} (r{$reference->revision})",
            taskableType: VisualReference::class,
            taskableId: (string) $reference->id,
            meta: [
                'visual_reference_id' => (int) $reference->id,
                'reference_revision'  => (int) $reference->revision,
                'design_type'         => $designType,
            ],
            initiatedBy: $userId,
        ));

        AnalyzeVisualReferenceJob::dispatch(
            visualReferenceId: (int) $reference->id,
            designType: $designType,
            taskRunId: $taskRun->id,
            initiatedBy: $userId,
        );

        return $taskRun;
    }
}
