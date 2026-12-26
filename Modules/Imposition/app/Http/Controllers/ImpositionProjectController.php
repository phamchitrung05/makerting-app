<?php

namespace Modules\Imposition\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Imposition\Exceptions\ImpositionEngineException;
use Modules\Imposition\Http\Requests\AnalyzeImpositionItemRequest;
use Modules\Imposition\Http\Requests\LinkOrderRequest;
use Modules\Imposition\Http\Requests\PreviewLayoutRequest;
use Modules\Imposition\Http\Requests\StoreImpositionProjectRequest;
use Modules\Imposition\Http\Requests\UpdateImpositionItemRequest;
use Modules\Imposition\Http\Requests\UpdateImpositionProjectRequest;
use Modules\Imposition\Http\Resources\ImpositionItemResource;
use Modules\Imposition\Http\Resources\ImpositionProjectResource;
use Modules\Imposition\Models\ImpositionItem;
use Modules\Imposition\Models\ImpositionProject;
use Modules\Imposition\Services\ImpositionExportService;
use Modules\Imposition\Services\ImpositionProjectService;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị phiên bình file (`projects/*`),
 * phân tích mẫu ảnh tem, xem trước bố cục, liên kết đơn hàng & xuất file.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `ImpositionProjectService` và `ImpositionExportService`.
 * - index() / store() / show() / update() / destroy(): CRUD phiên bình file.
 * - linkOrder(): gắn hoặc gỡ liên kết lỏng `order_id`.
 * - analyzeItem() / updateItem() / deleteItem() / previewItemImage(): quản lý mẫu tem.
 * - previewLayout(): gọi Python Engine tính bố cục + tạm tính giá DC-A3.
 * - export() / download(): kích hoạt Job xuất PDF/PLT/SVG qua TaskCenter & tải file.
 * =====================================================================
 */
class ImpositionProjectController extends Controller
{
    /**
     * CHỨC NĂNG: Tiêm service quản lý dự án bình file và service xuất file.
     * INPUT : ImpositionProjectService, ImpositionExportService. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly ImpositionProjectService $projectService,
        private readonly ImpositionExportService $exportService,
    ) {}

    /**
     * CHỨC NĂNG: Liệt kê phân trang danh sách phiên bình file (lọc theo trạng thái, `order_id`, từ khóa).
     * INPUT : Request $request (quyền `imposition.view`). OUTPUT: JsonResponse. SIDE EFFECT: chỉ đọc DB.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 20)));
        // Danh sách rút gọn không tải cột `layout_result_json` nặng (77 placements) và không join `sheetPreset` SVG
        $query = ImpositionProject::query()
            ->select([
                'id', 'code', 'title', 'order_id', 'sheet_preset_id', 'shape',
                'width_mm', 'height_mm', 'offset_mm', 'bleed_mm', 'gap_x_mm', 'gap_y_mm',
                'layout_mode', 'multi_item_policy', 'status', 'last_error',
                'export_pdf_path', 'export_plt_path', 'export_svg_path',
                'created_by', 'created_at', 'updated_at',
            ])
            ->withCount('items')
            ->latest('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->string('status'));
        }
        if ($request->filled('order_id')) {
            $query->where('order_id', (int) $request->integer('order_id'));
        }
        if ($request->filled('search')) {
            $kw = '%' . trim((string) $request->string('search')) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->where('code', 'like', $kw)->orWhere('title', 'like', $kw);
            });
        }

        $paginator = $query->paginate($perPage);

        return BaseResponse::success([
            'items'      => ImpositionProjectResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo mới một phiên bình file in ấn.
     * INPUT : StoreImpositionProjectRequest $request (quyền `imposition.create`).
     * OUTPUT: JsonResponse 201 hoặc 422. SIDE EFFECT: ghi DB.
     */
    public function store(StoreImpositionProjectRequest $request): JsonResponse
    {
        try {
            $project = $this->projectService->createProject($request->validated(), $request->user()?->id);
        } catch (RuntimeException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::created((new ImpositionProjectResource($project))->resolve($request), 'Đã tạo phiên bình file mới.');
    }

    /**
     * CHỨC NĂNG: Xem chi tiết 1 phiên bình file kèm phôi giấy, mẫu tem và snapshot bố cục gần nhất.
     * INPUT : Request $request, ImpositionProject $project. OUTPUT: JsonResponse. SIDE EFFECT: chỉ đọc DB.
     */
    public function show(Request $request, ImpositionProject $project): JsonResponse
    {
        $project->load(['sheetPreset', 'items']);

        return BaseResponse::success((new ImpositionProjectResource($project))->resolve($request));
    }

    /**
     * CHỨC NĂNG: Cập nhật thông số kích thước, phôi khổ giấy, khe bế hoặc chính sách ghép mẫu.
     * INPUT : UpdateImpositionProjectRequest $request, ImpositionProject $project. OUTPUT: JsonResponse. SIDE EFFECT: ghi DB.
     */
    public function update(UpdateImpositionProjectRequest $request, ImpositionProject $project): JsonResponse
    {
        $updated = $this->projectService->updateProject($project, $request->validated());

        return BaseResponse::success((new ImpositionProjectResource($updated))->resolve($request), 'Đã cập nhật phiên bình file.');
    }

    /**
     * CHỨC NĂNG: Xóa phiên bình file cùng các tệp ảnh/export đi kèm trên ổ đĩa cục bộ.
     * INPUT : ImpositionProject $project. OUTPUT: JsonResponse. SIDE EFFECT: xóa DB & file.
     */
    public function destroy(ImpositionProject $project): JsonResponse
    {
        $this->projectService->deleteProject($project);

        return BaseResponse::success(null, 'Đã xóa phiên bình file.');
    }

    /**
     * CHỨC NĂNG: Gắn hoặc gỡ liên kết lỏng `order_id` cho phiên bình file.
     * INPUT : LinkOrderRequest $request, ImpositionProject $project. OUTPUT: JsonResponse. SIDE EFFECT: cập nhật DB.
     */
    public function linkOrder(LinkOrderRequest $request, ImpositionProject $project): JsonResponse
    {
        $orderId = $request->validated('order_id');
        $updated = $this->projectService->linkOrder($project, $orderId !== null ? (int) $orderId : null);

        return BaseResponse::success((new ImpositionProjectResource($updated))->resolve($request), 'Đã cập nhật liên kết đơn hàng.');
    }

    /**
     * CHỨC NĂNG: Tải ảnh mới hoặc phân tích lại mẫu tem có sẵn bằng OpenCV Flood-Fill & Bezier.
     * INPUT : AnalyzeImpositionItemRequest $request, ImpositionProject $project.
     * OUTPUT: JsonResponse `{item, analyzed, project}`. SIDE EFFECT: ghi ảnh, gọi Python Engine, ghi DB.
     */
    public function analyzeItem(AnalyzeImpositionItemRequest $request, ImpositionProject $project): JsonResponse
    {
        $params = $request->validated();
        unset($params['image'], $params['mask_image']);

        try {
            $result = $this->projectService->analyzeItem(
                $project,
                $params,
                $request->file('image'),
                $request->file('mask_image'),
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ImpositionEngineException $e) {
            return BaseResponse::error($e->getMessage(), $e->statusCode);
        }

        $result['item']->setAttribute('_meta', $result['analyzed']->toArray());

        return BaseResponse::success([
            'item'     => (new ImpositionItemResource($result['item']))->resolve($request),
            'analyzed' => $result['analyzed']->toArray(),
            'project'  => (new ImpositionProjectResource($result['project']))->resolve($request),
        ], 'Đã phân tích mẫu tem thành công.');
    }

    /**
     * CHỨC NĂNG: Cập nhật nhanh nhãn, số lượng hoặc thứ tự hiển thị của 1 mẫu tem thuộc phiên bình.
     * INPUT : UpdateImpositionItemRequest $request, ImpositionProject $project, ImpositionItem $item.
     * OUTPUT: JsonResponse 200 hoặc 404. SIDE EFFECT: cập nhật DB.
     */
    public function updateItem(UpdateImpositionItemRequest $request, ImpositionProject $project, ImpositionItem $item): JsonResponse
    {
        if ((int) $item->project_id !== (int) $project->id) {
            return BaseResponse::error('Mẫu tem không thuộc phiên bình này.', Response::HTTP_NOT_FOUND);
        }

        $updated = $this->projectService->updateItem($item, $request->validated());
        $updated->setRelation('project', $project);

        return BaseResponse::success((new ImpositionItemResource($updated))->resolve($request), 'Đã cập nhật mẫu tem.');
    }

    /**
     * CHỨC NĂNG: Xóa 1 mẫu tem khỏi phiên bình file.
     * INPUT : ImpositionProject $project, ImpositionItem $item. OUTPUT: JsonResponse 200 hoặc 404. SIDE EFFECT: xóa DB.
     */
    public function deleteItem(ImpositionProject $project, ImpositionItem $item): JsonResponse
    {
        if ((int) $item->project_id !== (int) $project->id) {
            return BaseResponse::error('Mẫu tem không thuộc phiên bình này.', Response::HTTP_NOT_FOUND);
        }

        $this->projectService->deleteItem($project, $item);

        return BaseResponse::success(null, 'Đã xóa mẫu tem khỏi phiên bình.');
    }

    /**
     * CHỨC NĂNG: Stream ảnh preview của mẫu tem (`processed`, `bleed` hoặc `original`) từ path-jail cho Canvas Studio.
     * INPUT : Request $request, ImpositionProject $project, ImpositionItem $item.
     * OUTPUT: BinaryFileResponse hoặc JsonResponse 404. SIDE EFFECT: chỉ đọc đĩa cục bộ.
     */
    public function previewItemImage(Request $request, ImpositionProject $project, ImpositionItem $item): BinaryFileResponse|JsonResponse
    {
        if ((int) $item->project_id !== (int) $project->id) {
            return BaseResponse::error('Mẫu tem không thuộc phiên bình này.', Response::HTTP_NOT_FOUND);
        }

        $variant = (string) $request->query('variant', 'processed');
        $meta = data_get($project->layout_result_json, 'items_meta.' . $item->id, []);
        $metaArr = is_array($meta) ? $meta : [];

        // Sinh on-demand 2 bản PNG duyệt khách/kỹ thuật chỉ khi người dùng thực sự bấm tải
        if (
            in_array($variant, ['client_preview', 'tech_proof'], true)
            && empty($metaArr["{$variant}_path"])
            && ! empty($item->processed_path)
        ) {
            try {
                $metaArr = $this->projectService->ensureItemProofs($project, $item);
            } catch (Throwable $e) {
                return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $relPath = match ($variant) {
            'preview'        => (string) (($metaArr['studio_preview_path'] ?? '') ?: ($item->processed_path ?: $item->original_path)),
            'bleed'          => (string) ($metaArr['print_bleed_path'] ?? ''),
            'client_preview' => (string) ($metaArr['client_preview_path'] ?? ''),
            'tech_proof'     => (string) ($metaArr['tech_proof_path'] ?? ''),
            'mask'           => (string) ($item->mask_path ?? ''),
            'original'       => (string) ($item->original_path ?? ''),
            default          => (string) ($item->processed_path ?: $item->original_path),
        };

        try {
            $absPath = $this->projectService->resolveStoredFilePath($relPath);
        } catch (RuntimeException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_NOT_FOUND);
        }

        if ($request->boolean('download')) {
            return response()->download($absPath, "{$project->code}-item{$item->id}-{$variant}.png", ['Content-Type' => 'image/png']);
        }

        return response()->file($absPath, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * CHỨC NĂNG: Tính bố cục bình bài kèm tọa độ từng con tem (`include_placements=true`) & tạm tính giá `DC-A3`.
     * INPUT : PreviewLayoutRequest $request, ImpositionProject $project.
     * OUTPUT: JsonResponse `{layout, pricing, project}`. SIDE EFFECT: gọi Python Engine, cập nhật DB.
     */
    public function previewLayout(PreviewLayoutRequest $request, ImpositionProject $project): JsonResponse
    {
        try {
            $result = $this->projectService->previewLayout($project, $request->validated());
        } catch (ImpositionEngineException $e) {
            return BaseResponse::error($e->getMessage(), $e->statusCode);
        } catch (RuntimeException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'layout'  => $result['layout'],
            'pricing' => $result['pricing'],
            'project' => (new ImpositionProjectResource($result['project']))->resolve($request),
        ], 'Đã tính xong bố cục bình bài.');
    }

    /**
     * CHỨC NĂNG: Đẩy yêu cầu xuất trọn bộ `.pdf` + `.plt` + `.svg` vào Queue & theo dõi trên `TaskCenter`.
     * INPUT : Request $request, ImpositionProject $project (quyền `imposition.export`).
     * OUTPUT: JsonResponse 202 `{task_run_id, project}`. SIDE EFFECT: ghi `system_task_runs`, dispatch Job.
     */
    public function export(Request $request, ImpositionProject $project): JsonResponse
    {
        try {
            $result = $this->exportService->dispatchExport($project, $request->user()?->id);
        } catch (RuntimeException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'task_run_id' => $result['task_run_id'],
            'project'     => (new ImpositionProjectResource($result['project']))->resolve($request),
        ], 'Đã đưa yêu cầu xuất file sản xuất vào hàng đợi.')->setStatusCode(Response::HTTP_ACCEPTED);
    }

    /**
     * CHỨC NĂNG: Tải tệp sản xuất đã xuất (`pdf`, `plt` hoặc `svg`) qua kiểm tra path-jail và phân quyền.
     * INPUT : ImpositionProject $project, string $format (quyền `imposition.export`).
     * OUTPUT: BinaryFileResponse hoặc JsonResponse 404/422. SIDE EFFECT: chỉ đọc tệp cục bộ.
     */
    public function download(ImpositionProject $project, string $format): BinaryFileResponse|JsonResponse
    {
        $fmt = strtolower($format);
        $relPath = match ($fmt) {
            'pdf'   => (string) ($project->export_pdf_path ?? ''),
            'plt'   => (string) ($project->export_plt_path ?? ''),
            'svg'   => (string) ($project->export_svg_path ?? ''),
            default => null,
        };

        if ($relPath === null) {
            return BaseResponse::error('Định dạng tải xuống không hỗ trợ (chỉ nhận pdf, plt, svg).', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($relPath === '') {
            return BaseResponse::error('Phiên bình này chưa có tệp ' . strtoupper($fmt) . ' để tải xuống.', Response::HTTP_NOT_FOUND);
        }

        try {
            $absPath = $this->projectService->resolveStoredFilePath($relPath);
        } catch (RuntimeException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_NOT_FOUND);
        }

        $mime = match ($fmt) {
            'pdf' => 'application/pdf',
            'svg' => 'image/svg+xml',
            default => 'application/octet-stream',
        };

        return response()->download($absPath, "{$project->code}.{$fmt}", ['Content-Type' => $mime]);
    }
}
