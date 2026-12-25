<?php

namespace Modules\Imposition\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Imposition\Exceptions\ImpositionEngineException;
use Modules\Imposition\Http\Requests\QuoteImpositionRequest;
use Modules\Imposition\Services\ImpositionQuoteService;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller tính bình bài nhanh & tạm tính giá `DC-A3`
 * (`/api/v1/admin/imposition/quote`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `ImpositionQuoteService`.
 * - quote(): nhận `QuoteImpositionRequest`, trả `BaseResponse::success($dto->toArray())`.
 * =====================================================================
 */
class ImpositionQuoteController extends Controller
{
    /**
     * CHỨC NĂNG: Tiêm service tính bình bài & báo giá.
     * INPUT : ImpositionQuoteService $quoteService. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly ImpositionQuoteService $quoteService,
    ) {}

    /**
     * CHỨC NĂNG: Xử lý endpoint `POST /api/v1/admin/imposition/quote` trả báo giá tức thì.
     * INPUT : QuoteImpositionRequest $request (yêu cầu quyền `imposition.view|imposition.create`).
     * OUTPUT: JsonResponse chuẩn `BaseResponse`. SIDE EFFECT: gọi Python Engine + đọc DB bảng giá.
     */
    public function quote(QuoteImpositionRequest $request): JsonResponse
    {
        try {
            $quoteDto = $this->quoteService->calculateAndQuote($request->validated());
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ImpositionEngineException $e) {
            return BaseResponse::error($e->getMessage(), $e->statusCode);
        }

        return BaseResponse::success($quoteDto->toArray(), 'Đã tính bình bài & tạm tính giá thành công.');
    }
}
