<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Http\Requests\MatchVisualStyleRequest;
use Modules\VisualStyle\Http\Requests\ReadVisualColorIntentRequest;
use Modules\VisualStyle\Http\Requests\ResolveVisualStyleMixRequest;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Matching\VisualBriefColorReader;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller REST API cho Playground Tìm Style & Phối
 * DNA 3 lớp (`POST /styles/match`, `POST /styles/mix/resolve`,
 * `GET /styles/mixes/{caseId}`, `POST /styles/mixes/{mix}/lock`) — hoàn
 * toàn không gọi model tạo ảnh (0 tốn chi phí sinh ảnh).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - readColorIntent(): đọc màu riêng khi nhân viên yêu cầu.
 * - match(): tìm kiếm & xếp hạng Top 3 Visual Style 3 kiểu (`text`/`image`/`hybrid`).
 * - resolveMix(): tổng hợp bản phối 3 lớp theo `(case_id, brief_version)`.
 * - listMixes(): lấy toàn bộ lịch sử phiên bản bản phối thuộc 1 `case_id`.
 * - lockMix(): khóa cố định bản phối đã chốt.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Yêu cầu đọc màu, tìm mẫu hoặc thao tác bản phối.
 * - OUTPUT: Phản hồi JSON theo BaseResponse.
 * =====================================================================
 */
class VisualStylePlaygroundController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualStyleMatchService $matchService,
        private readonly VisualStyleMixResolverService $mixResolver,
    ) {}

    /**
     * CHỨC NĂNG: Đọc ý màu để nhân viên duyệt trước khi phối.
     * INPUT: Câu đã kiểm tra và dịch vụ đọc. OUTPUT: JSON kể cả khi phải dùng từ khóa.
     * SIDE EFFECT: Có thể gọi CoreAi một lần và lưu bộ nhớ đệm.
     */
    public function readColorIntent(ReadVisualColorIntentRequest $request, VisualBriefColorReader $reader): JsonResponse
    {
        return BaseResponse::success($reader->read($request->validated('text'))->toArray());
    }

    /**
     * CHỨC NĂNG: Tìm kiếm Top 3 Style phù hợp theo mô tả / ảnh / kết hợp (`POST /styles/match`).
     * INPUT : MatchVisualStyleRequest $request. OUTPUT: JsonResponse. SIDE EFFECT: ghi `visual_matches` nếu `persist = true`.
     */
    public function match(MatchVisualStyleRequest $request): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $dto = VisualStyleMatchRequestDto::fromArray($request->validated(), $userId);
        $result = $this->matchService->match($dto);

        return BaseResponse::success($result->toArray(), 'Đã hoàn tất tìm kiếm & xếp hạng Visual Style.');
    }

    /**
     * CHỨC NĂNG: Phối trộn DNA 3 lớp & xuất `prompt_payload` sạch (`POST /styles/mix/resolve`).
     * INPUT : ResolveVisualStyleMixRequest $request. OUTPUT: JsonResponse. SIDE EFFECT: ghi `visual_style_mixes` nếu `persist = true`.
     */
    public function resolveMix(ResolveVisualStyleMixRequest $request): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $dto = VisualStyleMixRequestDto::fromArray($request->validated(), $userId);
        $result = $this->mixResolver->resolve($dto);

        return BaseResponse::success($result->toArray(), 'Đã tổng hợp bản phối DNA 3 lớp thành công.');
    }

    /**
     * CHỨC NĂNG: Lấy danh sách lịch sử phiên bản bản phối DNA theo `case_id` (`GET /styles/mixes/{caseId}`).
     * INPUT : string $caseId. OUTPUT: JsonResponse. SIDE EFFECT: không.
     */
    public function listMixes(string $caseId): JsonResponse
    {
        $cleanCaseId = trim($caseId);
        $items = $this->mixResolver->listByCase($cleanCaseId)->map(static fn (VisualStyleMix $mix): array => [
            'id'                 => (int) $mix->id,
            'case_id'            => (string) $mix->case_id,
            'brief_version'      => (int) $mix->brief_version,
            'style_id'           => $mix->style_id,
            'style_name'         => $mix->style?->name,
            'style_version'      => $mix->style_version,
            'design_type'        => $mix->design_type,
            'status'             => $mix->status?->value ?? (string) $mix->status,
            'locked_by_user'     => (bool) $mix->locked_by_user,
            'brief'              => $mix->brief_json ?? [],
            'dna_sources'        => $mix->dna_sources_json ?? [],
            'overrides'          => $mix->overrides_json ?? [],
            'print_profile'      => $mix->print_profile_json ?? [],
            'resolved_dna'       => $mix->resolved_dna_json ?? [],
            'warnings'           => $mix->warnings_json ?? [],
            'created_at'         => $mix->created_at?->toIso8601String(),
        ])->values()->all();

        return BaseResponse::success([
            'case_id' => $cleanCaseId,
            'count'   => count($items),
            'items'   => $items,
        ]);
    }

    /**
     * CHỨC NĂNG: Khóa cố định 1 bản phối DNA để các lượt chỉnh sửa nhỏ giữ nguyên Style & bố cục.
     * INPUT : Request $request, VisualStyleMix $mix. OUTPUT: JsonResponse. SIDE EFFECT: cập nhật DB.
     */
    public function lockMix(Request $request, VisualStyleMix $mix): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $locked = $this->mixResolver->lockMix((int) $mix->id, $userId);

        return BaseResponse::success([
            'id'             => (int) $locked->id,
            'case_id'        => (string) $locked->case_id,
            'brief_version'  => (int) $locked->brief_version,
            'status'         => $locked->status?->value ?? (string) $locked->status,
            'locked_by_user' => (bool) $locked->locked_by_user,
            'locked_at'      => $locked->locked_at?->toIso8601String(),
        ], "Đã khóa cố định bản phối v{$locked->brief_version}.");
    }
}
