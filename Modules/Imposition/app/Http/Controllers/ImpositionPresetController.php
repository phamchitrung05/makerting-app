<?php

namespace Modules\Imposition\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Imposition\Exceptions\ImpositionEngineException;
use Modules\Imposition\Http\Requests\StoreSheetPresetRequest;
use Modules\Imposition\Http\Requests\UpdateSheetPresetRequest;
use Modules\Imposition\Http\Resources\SheetPresetResource;
use Modules\Imposition\Models\ImpositionSheetPreset;
use Modules\Imposition\Services\ImpositionEngineClient;
use Modules\Imposition\Services\ImpositionPresetService;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị Phôi Khổ Giấy & Bon máy bế
 * (`/api/v1/admin/imposition/presets/*`) và trạng thái Python Engine.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `ImpositionPresetService` và `ImpositionEngineClient`.
 * - engineHealth(): kiểm tra kết nối tới Python Graphics Engine.
 * - index(): danh sách phôi khổ giấy (hỗ trợ lọc `only_active`).
 * - show(): xem chi tiết 1 phôi khổ giấy.
 * - store(): tạo mới phôi khổ giấy kèm upload & tự đọc `.pdf`/`.plt`.
 * - update(): cập nhật phôi khổ giấy & phân tích lại nếu có file mới.
 * - setDefault(): đặt 1 phôi làm khổ giấy mặc định của xưởng.
 * - destroy(): xóa phôi khổ giấy chưa được tham chiếu.
 * =====================================================================
 */
class ImpositionPresetController extends Controller
{
    /**
     * CHỨC NĂNG: Tiêm service quản lý preset và HTTP client Engine.
     * INPUT : ImpositionPresetService, ImpositionEngineClient. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly ImpositionPresetService $presetService,
        private readonly ImpositionEngineClient $engineClient,
    ) {}

    /**
     * CHỨC NĂNG: Trả tình trạng kết nối hiện tại của Python Graphics Engine (`GET /engine-health`).
     * INPUT : không (quyền `imposition.view|imposition.manage_presets`).
     * OUTPUT: JsonResponse. SIDE EFFECT: gọi HTTP `GET /health` nội bộ.
     */
    public function engineHealth(): JsonResponse
    {
        return BaseResponse::success($this->engineClient->health());
    }

    /**
     * CHỨC NĂNG: Liệt kê toàn bộ phôi khổ giấy, ưu tiên khổ mặc định đứng đầu.
     * INPUT : Request $request (query `only_active`, quyền `imposition.view|imposition.manage_presets`).
     * OUTPUT: JsonResponse `{items, total}`. SIDE EFFECT: chỉ đọc DB.
     */
    public function index(Request $request): JsonResponse
    {
        $query = ImpositionSheetPreset::query()
            ->orderByDesc('is_default')
            ->orderBy('name');

        if ($request->boolean('only_active')) {
            $query->active();
        }

        $presets = $query->get();

        return BaseResponse::success([
            'items' => SheetPresetResource::collection($presets)->resolve($request),
            'total' => $presets->count(),
        ]);
    }

    /**
     * CHỨC NĂNG: Xem chi tiết 1 phôi khổ giấy theo route model binding.
     * INPUT : Request $request, ImpositionSheetPreset $preset. OUTPUT: JsonResponse. SIDE EFFECT: chỉ đọc DB.
     */
    public function show(Request $request, ImpositionSheetPreset $preset): JsonResponse
    {
        return BaseResponse::success((new SheetPresetResource($preset))->resolve($request));
    }

    /**
     * CHỨC NĂNG: Tạo mới phôi khổ giấy (hỗ trợ multipart upload `.pdf` bon & `.plt` mẫu).
     * INPUT : StoreSheetPresetRequest $request (quyền `imposition.manage_presets`).
     * OUTPUT: JsonResponse 201 `{preset, inspect_warnings}`. SIDE EFFECT: ghi file + tạo bản ghi DB.
     */
    public function store(StoreSheetPresetRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $extractClean = array_key_exists('extract_clean_pdf', $validated)
            ? (bool) $validated['extract_clean_pdf']
            : true;

        unset($validated['template_pdf'], $validated['template_plt'], $validated['extract_clean_pdf']);

        try {
            $result = $this->presetService->create(
                data: $validated,
                pdfFile: $request->file('template_pdf'),
                pltFile: $request->file('template_plt'),
                extractCleanPdf: $extractClean,
            );
        } catch (ImpositionEngineException $e) {
            return BaseResponse::error($e->getMessage(), $e->statusCode);
        }

        return BaseResponse::created([
            'preset'           => (new SheetPresetResource($result['preset']))->resolve($request),
            'inspect_warnings' => $result['inspect_warnings'],
        ], 'Đã tạo phôi khổ giấy thành công.');
    }

    /**
     * CHỨC NĂNG: Cập nhật phôi khổ giấy và tự phân tích lại khi upload file `.pdf`/`.plt` mới.
     * INPUT : UpdateSheetPresetRequest $request, ImpositionSheetPreset $preset (quyền `imposition.manage_presets`).
     * OUTPUT: JsonResponse 200 `{preset, inspect_warnings}`. SIDE EFFECT: ghi file (nếu có) + cập nhật DB.
     */
    public function update(UpdateSheetPresetRequest $request, ImpositionSheetPreset $preset): JsonResponse
    {
        $validated = $request->validated();
        $extractClean = array_key_exists('extract_clean_pdf', $validated)
            ? (bool) $validated['extract_clean_pdf']
            : true;

        unset($validated['template_pdf'], $validated['template_plt'], $validated['extract_clean_pdf']);

        try {
            $result = $this->presetService->update(
                preset: $preset,
                data: $validated,
                pdfFile: $request->file('template_pdf'),
                pltFile: $request->file('template_plt'),
                extractCleanPdf: $extractClean,
            );
        } catch (ImpositionEngineException $e) {
            return BaseResponse::error($e->getMessage(), $e->statusCode);
        }

        return BaseResponse::success([
            'preset'           => (new SheetPresetResource($result['preset']))->resolve($request),
            'inspect_warnings' => $result['inspect_warnings'],
        ], 'Đã cập nhật phôi khổ giấy thành công.');
    }

    /**
     * CHỨC NĂNG: Đặt phôi khổ giấy được chọn làm mặc định duy nhất của xưởng.
     * INPUT : Request $request, ImpositionSheetPreset $preset (quyền `imposition.manage_presets`).
     * OUTPUT: JsonResponse 200. SIDE EFFECT: cập nhật cờ `is_default` trong transaction.
     */
    public function setDefault(Request $request, ImpositionSheetPreset $preset): JsonResponse
    {
        $updated = $this->presetService->setDefault($preset);

        return BaseResponse::success(
            (new SheetPresetResource($updated))->resolve($request),
            'Đã đặt làm phôi khổ giấy mặc định.',
        );
    }

    /**
     * CHỨC NĂNG: Xóa phôi khổ giấy chưa bị tham chiếu bởi phiên bình nào.
     * INPUT : ImpositionSheetPreset $preset (quyền `imposition.manage_presets`).
     * OUTPUT: JsonResponse 200 hoặc 422 nếu đang được sử dụng. SIDE EFFECT: xóa bản ghi DB.
     */
    public function destroy(ImpositionSheetPreset $preset): JsonResponse
    {
        try {
            $this->presetService->delete($preset);
        } catch (RuntimeException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success(null, 'Đã xóa phôi khổ giấy.');
    }
}
