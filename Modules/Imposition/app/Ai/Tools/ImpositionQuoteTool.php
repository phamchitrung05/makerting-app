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
use Modules\Imposition\Services\ImpositionQuoteService;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: AI Studio Tool `imposition.calculate_and_quote` giúp
 * Agent Hoa (và AiWorkflow) tính chính xác số tem/tờ, tổng số tờ (tách
 * riêng tờ từng mẫu A/B/C) và tra bậc giá `DC-A3` tức thì.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm tùy chọn `ImpositionQuoteService`.
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toolType() / impactLevel(): khai báo tool chuyên biệt chỉ đọc (`IMPACT_READ`).
 * - toSdkTool(): bọc tool thành chuẩn `Laravel\Ai\Contracts\Tool`.
 * - buildSchema(): khai báo JSON Schema tham số đầu vào cho LLM.
 * - execute(): gọi `ImpositionQuoteService::calculateAndQuote()` và xuất JSON.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class ImpositionQuoteTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'imposition.calculate_and_quote';

    /**
     * CHỨC NĂNG: Khai báo loại thực thi Workflow. INPUT: Không có. OUTPUT: KIND_PHP.
     */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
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
                'key' => 'shape', 'type' => 'select', 'label' => 'Hình dáng con tem', 'required' => true, 'default' => 'circle',
                'options' => [['value' => 'circle', 'label' => 'Hình tròn (circle)'], ['value' => 'rectangle', 'label' => 'Vuông / Chữ nhật (rectangle)'], ['value' => 'ellipse', 'label' => 'Elip / Oval (ellipse)'], ['value' => 'freeform', 'label' => 'Bế theo viền (freeform)']],
                'description' => 'Hình dạng tem: "circle" (tròn), "rectangle" (vuông/chữ nhật), "ellipse" (oval/elip) hoặc "freeform" (bế hình).',
            ],
            [
                'key' => 'width_mm', 'type' => 'number', 'label' => 'Chiều rộng / Đường kính (mm)', 'required' => true, 'placeholder' => '{{ slots.width_mm }}',
                'description' => 'Chiều rộng hoặc đường kính tem tính bằng mm (vd 5cm -> 50, 4.2cm -> 42).',
            ],
            [
                'key' => 'height_mm', 'type' => 'number', 'label' => 'Chiều cao (mm - để trống nếu tròn/vuông)', 'placeholder' => '{{ slots.height_mm }}',
                'description' => 'Chiều cao tem tính bằng mm (bỏ trống nếu là hình tròn hoặc hình vuông).',
            ],
            [
                'key' => 'material', 'type' => 'select', 'label' => 'Chất liệu decal (DC-A3)', 'default' => 'NHUA',
                'options' => [['value' => 'NHUA', 'label' => 'Decal Nhựa sữa (NHUA)'], ['value' => 'GIAY', 'label' => 'Decal Giấy (GIAY)'], ['value' => 'TRONG', 'label' => 'Decal Trong (TRONG)'], ['value' => 'KRAFT', 'label' => 'Decal Kraft (KRAFT)'], ['value' => 'XI_BAC', 'label' => 'Decal Xi bạc (XI_BAC)']],
                'description' => 'Chất liệu decal cần tra bảng giá DC-A3: "NHUA" (decal nhựa chống nước/sữa), "GIAY" (decal giấy), "TRONG" (decal trong), "KRAFT", "XI_BAC"... Mặc định "NHUA".',
            ],
            [
                'key' => 'quantity', 'type' => 'integer', 'label' => 'Số lượng tem (1 mẫu)', 'placeholder' => '{{ slots.qty }}',
                'description' => 'Số lượng tem khách đặt (dùng cho trường hợp chỉ có 1 mẫu duy nhất).',
            ],
            [
                'key' => 'items_json', 'type' => 'json', 'label' => 'Danh sách nhiều mẫu (JSON)',
                'description' => 'Chuỗi JSON danh sách nhiều nội dung cùng kích thước nhưng khác số lượng (vd đơn Cơm Nắm): [{"label":"Vị Bò","quantity":100},{"label":"Vị Gà","quantity":200}]. Nếu truyền trường này, mặc định tách riêng số tờ từng mẫu.',
            ],
            [
                'key' => 'multi_item_policy', 'type' => 'select', 'label' => 'Chính sách chia tờ nhiều mẫu', 'default' => 'separate_sheets',
                'options' => [['value' => 'separate_sheets', 'label' => 'Tách riêng tờ từng mẫu'], ['value' => 'combined_sheets', 'label' => 'Bình gộp chung tờ']],
                'description' => 'Quy tắc chia tờ khi có nhiều mẫu: "separate_sheets" (mặc định — tách riêng từng tờ cho từng mẫu) hoặc "combined_sheets" (chỉ dùng khi khách yêu cầu bình gộp chung 1 tờ).',
            ],
            [
                'key' => 'sheet_preset_code', 'type' => 'text', 'label' => 'Mã khổ giấy (để trống dùng mặc định xưởng)', 'placeholder' => 'malibu_330x420',
                'description' => 'Mã khổ giấy nếu khách/nhân viên chỉ định rõ (vd "malibu_330x420", "malibu_330x480", "33x42", "33x48"). Bỏ trống để dùng khổ mặc định của xưởng.',
            ],
            [
                'key' => 'gap_mm', 'type' => 'number', 'label' => 'Khe hở giữa các tem (mm)',
                'description' => 'Khe hở giữa các tem tính bằng mm (mặc định theo khổ giấy, thường 2mm).',
            ],
            [
                'key' => 'offset_mm', 'type' => 'number', 'label' => 'Offset đường bế (mm)',
                'description' => 'Viền trắng mở rộng quanh hình in tính bằng mm nếu kích thước nhập theo hình in (mặc định 0).',
            ],
            [
                'key' => 'dimension_mode', 'type' => 'select', 'label' => 'Hệ kích thước nhập', 'default' => 'cut_size',
                'options' => [['value' => 'cut_size', 'label' => 'Kích thước thành phẩm bế (cut_size)'], ['value' => 'artwork_size', 'label' => 'Kích thước hình in (artwork_size)']],
                'description' => '"cut_size" (mặc định — kích thước khách báo là kích thước thành phẩm bế) hoặc "artwork_size" (kích thước phần hình bên trong, sẽ cộng thêm 2*offset_mm).',
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Khởi tạo tool kèm service tính bình bài (lazy resolve nếu null).
     * INPUT : ?ImpositionQuoteService $quoteService. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        protected ?ImpositionQuoteService $quoteService = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của tool.
     * INPUT : không. OUTPUT: string ('imposition.calculate_and_quote'). SIDE EFFECT: không.
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu tool.
     * INPUT : không. OUTPUT: string ('imposition'). SIDE EFFECT: không.
     */
    public function module(): string
    {
        return 'imposition';
    }

    /**
     * CHỨC NĂNG: Trả về nhãn hiển thị tiếng Việt trên giao diện AiAgentStudio.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Tính bình bài & báo giá tem theo tờ (DC-A3)';
    }

    /**
     * CHỨC NĂNG: Mô tả ngữ nghĩa giúp LLM biết chính xác khi nào nên gọi tool này.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function description(): string
    {
        return 'Tính chính xác số con tem trên 1 tờ khổ chuẩn xưởng (33×42 hoặc 33×48), chia số tờ cho 1 mẫu hoặc nhiều vị cùng kích thước khác số lượng (mặc định tách riêng tờ từng mẫu), tra đơn giá bậc tờ DC-A3 theo chất liệu (NHUA/GIAY/TRONG...) và trả về thành tiền + gợi ý lên đơn nháp.';
    }

    /**
     * CHỨC NĂNG: Quyền Spatie tối thiểu cần có để thực thi tool.
     * INPUT : không. OUTPUT: ?string ('imposition.view'). SIDE EFFECT: không.
     */
    public function requiredPermission(): ?string
    {
        return 'imposition.view';
    }

    /**
     * CHỨC NĂNG: Phân loại tool chuyên biệt theo domain (`specific`).
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /**
     * CHỨC NĂNG: Khai báo mức tác động chỉ đọc (`read`), không ghi DB đơn hàng.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /**
     * CHỨC NĂNG: Tạo đối tượng `Laravel\Ai\Contracts\Tool` gắn ngữ cảnh thực thi hiện tại.
     * INPUT : AgentExecutionContextContract $context. OUTPUT: Tool. SIDE EFFECT: không.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG FILE: Adapter SDK; INPUT: owner, context. OUTPUT: mô tả, schema, kết quả handle(). */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo công cụ với dịch vụ hoặc ngữ cảnh tùy chọn. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
            public function __construct(
                protected ImpositionQuoteTool $owner,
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
     * CHỨC NĂNG: Khai báo JSON Schema tham số đầu vào cho Function Calling.
     * INPUT : JsonSchema $schema. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function buildSchema(JsonSchema $schema): array
    {
        $props = $this->buildSdkSchemaFromWorkflowFields($schema);

        return $props;
    }

    /**
     * CHỨC NĂNG: Thực thi tính bình bài & tra giá `DC-A3`, trả về chuỗi JSON an toàn cho LLM.
     * INPUT : array<string, mixed> $arguments, AgentExecutionContextContract $context.
     * OUTPUT: string (JSON). SIDE EFFECT: gọi HTTP nội bộ sang Python Engine và đọc DB.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function execute(array $arguments, AgentExecutionContextContract $context): string
    {
        $service = $this->quoteService ?? app(ImpositionQuoteService::class);

        try {
            $payload = $arguments;
            if (isset($payload['items_json']) && ! isset($payload['items'])) {
                $payload['items'] = $payload['items_json'];
            }

            $quoteDto = $service->calculateAndQuote($payload);

            return json_encode($quoteDto->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":true}';
        } catch (InvalidArgumentException|ImpositionEngineException $e) {
            return json_encode([
                'ok'    => false,
                'error' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
        } catch (Throwable $e) {
            return json_encode([
                'ok'    => false,
                'error' => 'Lỗi tính bình bài & báo giá: ' . $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
        }
    }
}
