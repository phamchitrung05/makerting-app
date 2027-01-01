<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\VisualStyle\Http\Requests\PreviewVisualColorPaletteRequest;
use Modules\VisualStyle\Http\Requests\StoreVisualColorPaletteRequest;
use Modules\VisualStyle\Http\Requests\SuggestVisualPaletteHarmoniesRequest;
use Modules\VisualStyle\Http\Requests\UpdateVisualColorPaletteRequest;
use Modules\VisualStyle\Http\Resources\VisualReferenceResource;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Harmony\VisualPaletteHarmonySuggestionService;
use Modules\VisualStyle\Services\Ingredients\VisualColorPaletteMeasurer;
use Modules\VisualStyle\Services\Ingredients\VisualColorPaletteService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối API xem trước, gợi ý kiểu phối, tạo và sửa bảng màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận dịch vụ bảng màu.
 * - preview(), store(), update(): Xem trước, tạo và sửa màu.
 * - harmonies(): Trả các kiểu phối theo hai màu chính.
 * - measurementError(): Chuyển riêng lỗi đo ảnh thành 503.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Yêu cầu đã kiểm tra và chất liệu khi sửa.
 * - OUTPUT: BaseResponse chứa màu, chất liệu hoặc lỗi.
 * =====================================================================
 */
class VisualColorPaletteController extends Controller
{
    /** CHỨC NĂNG: Nhận phụ thuộc. INPUT: Dịch vụ bảng màu. OUTPUT: Controller. */
    public function __construct(private readonly VisualColorPaletteService $palettes) {}

    /** CHỨC NĂNG: Gợi ý kiểu phối. INPUT: Bảng màu và cặp màu tùy chọn. OUTPUT: Chín phương án, không ghi kho. */
    public function harmonies(
        SuggestVisualPaletteHarmoniesRequest $request,
        VisualPaletteHarmonySuggestionService $suggestions,
    ): JsonResponse {
        $data = $request->validated();

        return BaseResponse::success($suggestions->suggest($data['colors'], $data['mains'] ?? null));
    }

    /** CHỨC NĂNG: Xem thử. INPUT: Một nguồn. OUTPUT: Màu có vai trò hoặc lỗi 422, 503. */
    public function preview(PreviewVisualColorPaletteRequest $request): JsonResponse
    {
        try {
            return BaseResponse::success($this->palettes->preview($request->validated()));
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->measurementError($e);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lưu bảng màu hoặc trả bảng đã có.
     * INPUT : Màu và nguồn đã kiểm tra.
     * OUTPUT: Chất liệu cùng cờ tạo mới, HTTP 201 hoặc 200.
     * SIDE EFFECT: Gọi dịch vụ lưu bảng và phân tích.
     * EXCEPTION/TRANSACTION: Dịch vụ quản lý giao dịch, lỗi nguồn 422 và lỗi đo 503.
     * =====================================================================
     */
    public function store(StoreVisualColorPaletteRequest $request): JsonResponse
    {
        try {
            $result = $this->palettes->create($request->validated(), $request->user()?->id);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->measurementError($e);
        }

        $result['reference'] = (new VisualReferenceResource(
            $result['reference']->load(['mediaAsset', 'latestAnalysis'])
        ))->resolve($request);

        return $result['created']
            ? BaseResponse::created($result, 'Đã lưu bảng màu.')
            : BaseResponse::success($result, 'Bảng màu này đã có trong kho.');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sửa màu trên bảng có sẵn.
     * INPUT : Chất liệu và màu đã kiểm tra.
     * OUTPUT: Chất liệu sau khi sửa hoặc lỗi 422.
     * SIDE EFFECT: Gọi dịch vụ lưu phiên bản phân tích.
     * EXCEPTION/TRANSACTION: Dịch vụ quản lý giao dịch và kiểm tra hiệu lực.
     * =====================================================================
     */
    public function update(UpdateVisualColorPaletteRequest $request, VisualReference $reference): JsonResponse
    {
        try {
            $updated = $this->palettes->updateColors($reference, $request->validated());
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        return BaseResponse::success([
            'reference' => (new VisualReferenceResource($updated->load(['mediaAsset', 'latestAnalysis'])))->resolve($request),
        ], 'Đã cập nhật bảng màu.');
    }

    /** CHỨC NĂNG: Phân biệt lỗi đo với lỗi hệ thống. INPUT: Ngoại lệ. OUTPUT: 503 hoặc ném lại lỗi khác. */
    private function measurementError(RuntimeException $e): JsonResponse
    {
        if ($e->getMessage() !== VisualColorPaletteMeasurer::ERROR) {
            throw $e;
        }

        return BaseResponse::error($e->getMessage(), 503);
    }
}
