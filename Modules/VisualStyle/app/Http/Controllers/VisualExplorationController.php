<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Http\Requests\GenerateVisualExplorationRequest;
use Modules\VisualStyle\Http\Requests\PlanVisualExplorationRequest;
use Modules\VisualStyle\Http\Requests\SelectVisualExplorationVariantRequest;
use Modules\VisualStyle\Http\Resources\VisualExplorationPackResource;
use Modules\VisualStyle\Models\VisualCustomerTasteProfile;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Services\Exploration\VisualExplorationGenerationService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller REST API điều phối luồng phối đa phương án
 * (`explorations`) và tra cứu hồ sơ gu thẩm mỹ khách hàng (`taste-profile`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index(): liệt kê bộ phương án theo `case_id`, `customer_id` (mới nhất trước).
 * - store(): lập bộ công thức nhiều phương án mới (`POST /explorations/plan`).
 * - show(): xem chi tiết 1 bộ phương án kèm các biến thể và ảnh.
 * - generate(): yêu cầu sinh ảnh nền cho bộ phương án hoặc danh sách biến thể.
 * - select(): chốt 1 biến thể (kèm ghép nhóm DNA nếu có) vào `case_id` gốc.
 * - tasteProfile(): lấy hồ sơ gu thẩm mỹ tích lũy của 1 khách hàng.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Yêu cầu hợp lệ → dữ liệu bộ mẫu kèm bảng màu và cảnh báo từng bản phối hoặc hồ sơ gu.
 * =====================================================================
 */
class VisualExplorationController extends Controller
{
    /** @var list<string> Quan hệ cần eager load khi trả về bộ phương án. */
    private const PACK_RELATIONS = [
        'variants.style',
        'variants.mix:id,warnings_json,resolved_dna_json',
        'variants.mediaAsset.media',
    ];

    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualExplorationPackService $packService,
        private readonly VisualExplorationGenerationService $generationService,
        private readonly VisualExplorationSelectionService $selectionService,
    ) {}

    /**
     * CHỨC NĂNG: Liệt kê bộ phương án lọc theo `case_id`, `customer_id` (mới nhất trước).
     * INPUT : Request $request (case_id, customer_id, per_page 1..30, mặc định 10). OUTPUT: JsonResponse.
     */
    public function index(Request $request): JsonResponse
    {
        $query = VisualExplorationPack::query();
        $caseId = trim((string) $request->query('case_id', ''));
        if ($caseId !== '') {
            $query->where('case_id', $caseId);
        }

        $rawCustomerId = $request->query('customer_id');
        if ($rawCustomerId !== null && $rawCustomerId !== '' && is_numeric($rawCustomerId)) {
            $query->where('customer_id', (int) $rawCustomerId);
        }

        $perPage = max(1, min(30, $request->integer('per_page', 10)));
        $paginator = $query->with(self::PACK_RELATIONS)->orderByDesc('id')->paginate($perPage);

        return BaseResponse::success([
            'items' => VisualExplorationPackResource::collection($paginator->items())->resolve($request),
            'total' => $paginator->total(),
        ]);
    }

    /**
     * CHỨC NĂNG: Lập bộ công thức nhiều phương án mới (0đ, chưa tạo ảnh).
     * INPUT : PlanVisualExplorationRequest $request. OUTPUT: JsonResponse 201 `{pack}` hoặc 422.
     */
    public function store(PlanVisualExplorationRequest $request): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $dto = VisualExplorationPackRequestDto::fromArray($request->validated(), $userId);

        try {
            $pack = $this->packService->planPack($dto);
        } catch (InvalidArgumentException|AiGatewayException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $pack->load(self::PACK_RELATIONS);

        return BaseResponse::created([
            'pack' => (new VisualExplorationPackResource($pack))->resolve($request),
        ], 'Đã lập bộ phương án thành công.');
    }

    /**
     * CHỨC NĂNG: Xem chi tiết 1 bộ phương án kèm các biến thể, Style nền và ảnh đã sinh.
     * INPUT : Request $request, VisualExplorationPack $pack. OUTPUT: JsonResponse `{pack}`.
     */
    public function show(Request $request, VisualExplorationPack $pack): JsonResponse
    {
        $pack->load(self::PACK_RELATIONS);

        return BaseResponse::success([
            'pack' => (new VisualExplorationPackResource($pack))->resolve($request),
        ]);
    }

    /**
     * CHỨC NĂNG: Yêu cầu chạy nền sinh ảnh cho bộ phương án hoặc danh sách biến thể chỉ định.
     * INPUT : GenerateVisualExplorationRequest $request, VisualExplorationPack $pack. OUTPUT: JsonResponse 202 hoặc 422.
     */
    public function generate(GenerateVisualExplorationRequest $request, VisualExplorationPack $pack): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $variantIds = $request->validated('variant_ids');

        try {
            $taskRun = $this->generationService->requestGeneration($pack, is_array($variantIds) ? $variantIds : null, $userId);
        } catch (InvalidArgumentException|AiGatewayException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $pack->refresh()->load(self::PACK_RELATIONS);

        return BaseResponse::accepted([
            'pack'        => (new VisualExplorationPackResource($pack))->resolve($request),
            'task_run_id' => (string) $taskRun->id,
        ], 'Đã tiếp nhận yêu cầu tạo ảnh cho bộ phương án.');
    }

    /**
     * CHỨC NĂNG: Chốt 1 biến thể (kèm ghép nhóm DNA nếu có) và khóa công thức vào `case_id` gốc.
     * INPUT : SelectVisualExplorationVariantRequest $request, VisualExplorationPack $pack. OUTPUT: JsonResponse hoặc 422.
     */
    public function select(SelectVisualExplorationVariantRequest $request, VisualExplorationPack $pack): JsonResponse
    {
        $validated = $request->validated();
        $variant = VisualExplorationVariant::query()
            ->where('pack_id', $pack->id)
            ->whereKey((int) $validated['variant_id'])
            ->first();

        if ($variant === null) {
            return BaseResponse::error('Phương án được chọn không thuộc bộ phương án này.', 422);
        }

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $feedback = isset($validated['feedback']) ? (string) $validated['feedback'] : null;
        $hybridSections = is_array($validated['hybrid_sections'] ?? null) ? $validated['hybrid_sections'] : [];

        try {
            $selectedPack = $this->selectionService->selectVariant($pack, $variant, $feedback, $hybridSections, $userId);
        } catch (InvalidArgumentException|AiGatewayException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $selectedPack->load(self::PACK_RELATIONS);

        return BaseResponse::success([
            'pack' => (new VisualExplorationPackResource($selectedPack))->resolve($request),
        ], 'Đã chốt phương án thành công.');
    }

    /**
     * CHỨC NĂNG: Lấy hồ sơ gu thẩm mỹ tích lũy của 1 khách hàng.
     * INPUT : int $customerId. OUTPUT: JsonResponse `{profile: array|null}`.
     */
    public function tasteProfile(int $customerId): JsonResponse
    {
        $profile = VisualCustomerTasteProfile::query()->forCustomer($customerId)->first();
        if ($profile === null) {
            return BaseResponse::success(['profile' => null]);
        }

        $counts = is_array($profile->preferred_design_types_json) ? $profile->preferred_design_types_json : [];
        $palettes = is_array($profile->preferred_palette_hex_json) ? $profile->preferred_palette_hex_json : [];
        $designTypes = [];

        foreach ($counts as $designType => $count) {
            $typeKey = (string) $designType;
            $designTypes[] = [
                'design_type' => $typeKey,
                'label'       => VisualDesignType::tryFrom($typeKey)?->label() ?? $typeKey,
                'count'       => (int) $count,
                'palette'     => is_array($palettes[$typeKey] ?? null) ? array_values($palettes[$typeKey]) : [],
            ];
        }

        return BaseResponse::success([
            'profile' => [
                'customer_id'      => (int) $profile->customer_id,
                'summary'          => (string) ($profile->taste_summary ?? ''),
                'selection_count'  => (int) $profile->selection_count,
                'last_selected_at' => $profile->last_selected_at?->toIso8601String(),
                'design_types'     => $designTypes,
            ],
        ]);
    }
}
