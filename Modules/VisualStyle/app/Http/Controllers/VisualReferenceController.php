<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Http\Requests\AnalyzeVisualReferenceRequest;
use Modules\VisualStyle\Http\Requests\StoreVisualReferenceRequest;
use Modules\VisualStyle\Http\Requests\UpdateVisualReferenceCropRequest;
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
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), index(), store(): Nhận dịch vụ, liệt kê và tạo chất liệu.
 * - updateCrop(), duplicates(): Cắt ảnh và kiểm tra trùng.
 * - analyze(), dispatchAnalysis(): Xếp hàng đo bảng màu hoặc phân tích DNA.
 * - updatePermissions(), revoke(): Đổi quyền và thu hồi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Yêu cầu quản trị ảnh tham chiếu.
 * - OUTPUT: Phản hồi chất liệu hoặc tiến trình.
 * =====================================================================
 */
class VisualReferenceController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualReferenceService $referenceService,
        private readonly TaskTrackerContract $taskTracker,
    ) {}

    /** CHỨC NĂNG: Trả danh sách có lọc và phân trang. */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 20)));
        $query = VisualReference::query()
            ->with(['mediaAsset', 'latestAnalysis'])
            ->withExists('analyses')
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

    /** CHỨC NĂNG: Tạo ảnh tham chiếu và phân tích DNA nếu được yêu cầu. */
    public function store(StoreVisualReferenceRequest $request): JsonResponse
    {
        $validated = $request->validated();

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

    /** CHỨC NĂNG: Đổi vùng cắt ảnh và phân tích lại nếu được yêu cầu. */
    public function updateCrop(UpdateVisualReferenceCropRequest $request, VisualReference $reference): JsonResponse
    {
        $validated = $request->validated();

        $updated = $this->referenceService->updateCrop($reference, $validated['crop_rect'] ?? null);
        $taskRunId = null;
        if ((bool) ($validated['reanalyze'] ?? false)) {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $taskRunId = $this->dispatchAnalysis($updated, $validated['design_type'] ?? null, $userId)->id;
        }

        $updated->load(['mediaAsset', 'latestAnalysis'])->loadExists('analyses');

        return BaseResponse::success([
            'reference'   => (new VisualReferenceResource($updated))->resolve($request),
            'task_run_id' => $taskRunId,
        ], 'Đã cập nhật vùng crop và tăng revision.');
    }

    /** CHỨC NĂNG: Trả các ảnh trùng hoặc gần trùng. */
    public function duplicates(Request $request, VisualReference $reference): JsonResponse
    {
        $maxHamming = max(0, min(32, (int) $request->integer('max_hamming_distance', 8)));

        return BaseResponse::success($this->referenceService->findDuplicatesFor($reference, $maxHamming));
    }

    /** CHỨC NĂNG: Xếp hàng đo màu hoặc phân tích ảnh. INPUT: Yêu cầu, chất liệu. OUTPUT: Mã tác vụ. */
    public function analyze(AnalyzeVisualReferenceRequest $request, VisualReference $reference): JsonResponse
    {
        $validated = $request->validated();

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $taskRun = $this->dispatchAnalysis($reference, $validated['design_type'] ?? null, $userId);

        return BaseResponse::accepted([
            'visual_reference_id' => (int) $reference->id,
            'task_run_id'         => $taskRun->id,
            'status'              => $taskRun->status,
        ], $reference->ingredient_category === VisualIngredientCategory::ColorPalette->value
            ? 'Đã xếp hàng đo bảng màu.' : 'Đã xếp hàng phân tích 8 DNA V2.');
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

    /**
     * CHỨC NĂNG: Tạo tiến trình đo bảng màu hoặc phân tích DNA.
     * INPUT: Chất liệu, loại thiết kế và người tạo. OUTPUT: Tiến trình TaskCenter.
     * SIDE EFFECT: Ghi tiến trình và gửi job. EXCEPTION/TRANSACTION: Không mở giao dịch.
     */
    private function dispatchAnalysis(VisualReference $reference, ?string $designType, ?int $userId)
    {
        $taskRun = $this->taskTracker->create(new CreateTaskRunDto(
            dedupeKey: "visual_reference:analyze_v2:{$reference->id}:r{$reference->revision}:" . uniqid('', true),
            module: 'visualstyle',
            taskType: 'visual_style.analyze_v2',
            title: $reference->ingredient_category === VisualIngredientCategory::ColorPalette->value
                ? "Đo bảng màu #{$reference->id} (r{$reference->revision})"
                : "Giải mã 8 DNA ảnh #{$reference->id} (r{$reference->revision})",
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
