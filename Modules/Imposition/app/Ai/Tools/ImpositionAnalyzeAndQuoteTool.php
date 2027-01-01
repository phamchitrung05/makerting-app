<?php

namespace Modules\Imposition\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\Imposition\Exceptions\ImpositionEngineException;
use Modules\Imposition\Services\ImpositionDraftQuoteService;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: AI Studio Tool `imposition.analyze_and_quote_image`
 * cho Agent Thiết kế & Agent Tư vấn:
 * - Phân tích ảnh mẫu thật (tách nền, đường bế, DPI, Preflight).
 * - Lưu phiên bình nháp (`ImpositionProject` trạng thái `layout_ready`)
 *   để nhân viên mở Studio kiểm tra & bấm xuất PDF/PLT khi khách chốt đơn.
 * - Tính chính xác số con/tờ, tổng số tờ, giá DC-A3 & xuất 2 ảnh PNG duyệt.
 * - TUYỆT ĐỐI không tự xuất hay gửi file sản xuất `.PDF/.PLT`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), key(), module(), label(), description(), requiredPermission(): khởi tạo và metadata.
 * - toolType(), impactLevel(), toSdkTool(): phân loại và adapter SDK.
 * - buildSchema(), execute(): dựng schema và gọi dịch vụ bình bài nháp.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class ImpositionAnalyzeAndQuoteTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'imposition.analyze_and_quote_image';

    /**
     * CHỨC NĂNG: Khai báo loại thực thi Workflow. INPUT: Không có. OUTPUT: KIND_AI.
     */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_AI;
    }

    /**
     * CHỨC NĂNG: Gom nhóm công cụ trên Workflow. INPUT: Không có. OUTPUT: Nhãn tiếng Việt.
     */
    public function workflowCategoryLabel(): string
    {
        return 'Bình trang & Tính giá in';
    }

    /**
     * CHỨC NĂNG: Dùng chung tham số cho Workflow và SDK. INPUT: Không có. OUTPUT: Danh sách trường.
     */
    public function workflowFieldsSchema(): array
    {
        return [
            [
                'key' => 'width_mm', 'type' => 'number', 'label' => 'Chiều rộng / Đường kính (mm)', 'required' => true, 'placeholder' => '{{ slots.width_mm }}',
                'description' => 'Chiều rộng hoặc đường kính tem tính bằng mm (vd 5cm -> 50, 4.2cm -> 42).',
            ],
            [
                'key' => 'height_mm', 'type' => 'number', 'label' => 'Chiều cao (mm)',
                'description' => 'Chiều cao tem tính bằng mm (bỏ trống để tự giữ đúng tỷ lệ thật của ảnh mẫu).',
            ],
            [
                'key' => 'image_path', 'type' => 'text', 'label' => 'Đường dẫn ảnh mẫu cần phân tích',
                'description' => 'Đường dẫn ảnh mẫu nội bộ cần phân tích (bắt buộc ở lần gọi đầu; có thể bỏ trống nếu truyền `project_id` để đổi kích thước/offset trên phiên nháp cũ).',
            ],
            [
                'key' => 'project_id', 'type' => 'integer', 'label' => 'ID phiên bình nháp cũ (khi đổi size)',
                'description' => 'ID phiên bình nháp đã tạo ở lượt trước (truyền lại khi khách đổi size/số lượng để tái dùng Cache Mask và không tạo rác).',
            ],
            [
                'key' => 'quantity', 'type' => 'integer', 'label' => 'Số lượng tem dự kiến', 'default' => 100,
                'description' => 'Số lượng tem khách dự kiến đặt (mặc định 100).',
            ],
            [
                'key' => 'material', 'type' => 'select', 'label' => 'Chất liệu decal (DC-A3)', 'default' => 'NHUA',
                'options' => [['value' => 'NHUA', 'label' => 'Decal Nhựa sữa (NHUA)'], ['value' => 'GIAY', 'label' => 'Decal Giấy (GIAY)'], ['value' => 'TRONG', 'label' => 'Decal Trong (TRONG)'], ['value' => 'KRAFT', 'label' => 'Decal Kraft (KRAFT)'], ['value' => 'XI_BAC', 'label' => 'Decal Xi bạc (XI_BAC)']],
                'description' => 'Chất liệu decal tra bảng giá DC-A3: "NHUA", "GIAY", "TRONG", "KRAFT", "XI_BAC"... Mặc định "NHUA".',
            ],
            [
                'key' => 'offset_mm', 'type' => 'number', 'label' => 'Viền trắng đường bế (mm)', 'default' => 1.0,
                'description' => 'Khoảng viền trắng đường bế (mm), mặc định 1.0.',
            ],
            [
                'key' => 'dimension_mode', 'type' => 'select', 'label' => 'Chế độ kích thước', 'default' => 'cut_size',
                'options' => [['value' => 'cut_size', 'label' => 'Kích thước thành phẩm bế (cut_size)'], ['value' => 'artwork_size', 'label' => 'Kích thước hình in (artwork_size)'], ['value' => 'fit_box', 'label' => 'Gọn trong khung (fit_box)']],
                'description' => '"cut_size" (mặc định — kích thước thành phẩm), "artwork_size" (kích thước hình in) hoặc "fit_box" (gọn trong khung).',
            ],
            [
                'key' => 'cut_mode', 'type' => 'select', 'label' => 'Chế độ bế', 'default' => 'single_outer',
                'options' => [['value' => 'single_outer', 'label' => 'Một tem liền (single_outer)'], ['value' => 'split_objects', 'label' => 'Bế rời từng chi tiết (split_objects)']],
                'description' => '"single_outer" (mặc định — 1 tem liền) hoặc "split_objects" (bế rời từng chi tiết).',
            ],
            [
                'key' => 'bg_removal_mode', 'type' => 'select', 'label' => 'Chế độ tách nền', 'default' => 'flood_fill',
                'options' => [['value' => 'flood_fill', 'label' => 'Tách nền phẳng (flood_fill)'], ['value' => 'ai_rembg', 'label' => 'Tách nền AI (ai_rembg)'], ['value' => 'none', 'label' => 'Giữ nguyên ảnh (none)']],
                'description' => '"flood_fill" (mặc định — tách nền phẳng), "ai_rembg" (nếu máy chủ bật AI) hoặc "none" (giữ nguyên PNG trong suốt).',
            ],
            [
                'key' => 'sheet_preset_code', 'type' => 'text', 'label' => 'Mã khổ giấy',
                'description' => 'Mã khổ giấy nếu khách/nhân viên chỉ định (vd "malibu_330x420", "malibu_330x480").',
            ],
            [
                'key' => 'title', 'type' => 'text', 'label' => 'Tên phiên bình nháp',
                'description' => 'Tên gợi nhớ cho phiên bình nháp (vd "Tem Trà Sữa Cô Ba").',
            ],
            [
                'key' => 'order_id', 'type' => 'integer', 'label' => 'ID đơn hàng gắn kèm',
                'description' => 'ID đơn hàng cần gắn sẵn (nếu đã có đơn nháp).',
            ],
        ];
    }

    /** CHỨC NĂNG: Khởi tạo công cụ với dịch vụ hoặc ngữ cảnh tùy chọn. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
    public function __construct(
        protected ?ImpositionDraftQuoteService $draftQuoteService = null,
    ) {}

    /** CHỨC NĂNG: Trả mã định danh công cụ. INPUT: không có. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả mã module sở hữu. INPUT: không có. OUTPUT: string. */
    public function module(): string
    {
        return 'imposition';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không có. OUTPUT: string. */
    public function label(): string
    {
        return 'Phân tích ảnh mẫu, lập bình bài nháp & báo giá + ảnh duyệt';
    }

    /** CHỨC NĂNG: Hướng dẫn Agent sử dụng công cụ. INPUT: không có. OUTPUT: chuỗi mô tả. */
    public function description(): string
    {
        return 'Phân tích trực tiếp ảnh mẫu tem khách gửi hoặc ảnh Agent Thiết kế vừa tạo: tách nền, trích đường bế thật, kiểm tra DPI & Preflight, lưu phiên bình nháp để xưởng in khớp 100% số con/tờ, tính tổng số tờ & giá DC-A3, kèm 2 ảnh PNG duyệt khách (bản sạch & bản kỹ thuật có đường bế). Không tự xuất file PDF/PLT sản xuất. Nếu khách đổi kích thước, truyền lại `project_id` cũ để cập nhật ngay không tạo rác.';
    }

    /** CHỨC NĂNG: Trả quyền bắt buộc khi gọi công cụ. INPUT: không có. OUTPUT: tên quyền. */
    public function requiredPermission(): ?string
    {
        return 'imposition.create';
    }

    /** CHỨC NĂNG: Phân loại công cụ nghiệp vụ. INPUT: không có. OUTPUT: TYPE_SPECIFIC. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Khai báo mức tác động nghiệp vụ. INPUT: không có. OUTPUT: mức tác động. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    /** CHỨC NĂNG: Tạo adapter SDK gắn ngữ cảnh Agent. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG FILE: Adapter SDK; INPUT: owner, context. OUTPUT: mô tả, schema, kết quả handle(). */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo công cụ với dịch vụ hoặc ngữ cảnh tùy chọn. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
            public function __construct(
                protected ImpositionAnalyzeAndQuoteTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Hướng dẫn Agent sử dụng công cụ. INPUT: không có. OUTPUT: chuỗi mô tả. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chuyển tham số SDK cho công cụ nghiệp vụ. INPUT: $request. OUTPUT: JSON; gọi nghiệp vụ của Tool. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Dựng schema dùng chung, giữ ràng buộc SDK. INPUT: $schema. OUTPUT: mảng thuộc tính SDK. */
            public function schema(JsonSchema $schema): array
            {
                return $this->owner->buildSchema($schema);
            }
        };
    }

    /**
     * CHỨC NĂNG: Dựng schema SDK từ khai báo Workflow.
     * INPUT: JsonSchema $schema. OUTPUT: Mảng thuộc tính SDK.
     * @return array<string, mixed>
     */
    public function buildSchema(JsonSchema $schema): array
    {
        $props = $this->buildSdkSchemaFromWorkflowFields($schema);

        return $props;
    }

    /**
     * CHỨC NĂNG: Phân tích ảnh và lập bình bài nháp qua dịch vụ hiện có.
     * INPUT: $arguments và $context. OUTPUT: JSON kết quả hoặc lỗi.
     * SIDE EFFECT: Gọi dịch vụ phân tích ảnh, lưu phiên bình nháp.
     * @param array<string, mixed> $arguments
     */
    public function execute(array $arguments, AgentExecutionContextContract $context): string
    {
        $service = $this->draftQuoteService ?? app(ImpositionDraftQuoteService::class);

        try {
            $result = $service->analyzeImageAndPrepareDraftQuote($arguments, $context->userId());

            return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":true}';
        } catch (InvalidArgumentException|RuntimeException|ImpositionEngineException $e) {
            return json_encode([
                'ok'    => false,
                'error' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
        } catch (Throwable $e) {
            return json_encode([
                'ok'    => false,
                'error' => 'Lỗi phân tích ảnh & lập bình bài nháp: ' . $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
        }
    }
}
