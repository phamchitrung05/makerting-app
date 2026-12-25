<?php

namespace Modules\Imposition\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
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
 * =====================================================================
 */
class ImpositionQuoteTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'imposition.calculate_and_quote';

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

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected ImpositionQuoteTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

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
        return [
            'shape' => $schema->string()
                ->description('Hình dạng tem: "circle" (tròn), "rectangle" (vuông/chữ nhật), "ellipse" (oval/elip) hoặc "freeform" (bế hình).')
                ->required(),
            'width_mm' => $schema->number()
                ->description('Chiều rộng hoặc đường kính tem tính bằng mm (vd 5cm -> 50, 4.2cm -> 42).')
                ->required(),
            'height_mm' => $schema->number()
                ->description('Chiều cao tem tính bằng mm (bỏ trống nếu là hình tròn hoặc hình vuông).'),
            'material' => $schema->string()
                ->description('Chất liệu decal cần tra bảng giá DC-A3: "NHUA" (decal nhựa chống nước/sữa), "GIAY" (decal giấy), "TRONG" (decal trong), "KRAFT", "XI_BAC"... Mặc định "NHUA".'),
            'quantity' => $schema->integer()
                ->description('Số lượng tem khách đặt (dùng cho trường hợp chỉ có 1 mẫu duy nhất).'),
            'items_json' => $schema->string()
                ->description('Chuỗi JSON danh sách nhiều nội dung cùng kích thước nhưng khác số lượng (vd đơn Cơm Nắm): [{"label":"Vị Bò","quantity":100},{"label":"Vị Gà","quantity":200}]. Nếu truyền trường này, mặc định tách riêng số tờ từng mẫu.'),
            'multi_item_policy' => $schema->string()
                ->description('Quy tắc chia tờ khi có nhiều mẫu: "separate_sheets" (mặc định — tách riêng từng tờ cho từng mẫu) hoặc "combined_sheets" (chỉ dùng khi khách yêu cầu bình gộp chung 1 tờ).'),
            'sheet_preset_code' => $schema->string()
                ->description('Mã khổ giấy nếu khách/nhân viên chỉ định rõ (vd "malibu_330x420", "malibu_330x480", "33x42", "33x48"). Bỏ trống để dùng khổ mặc định của xưởng.'),
            'gap_mm' => $schema->number()
                ->description('Khe hở giữa các tem tính bằng mm (mặc định theo khổ giấy, thường 2mm).'),
            'offset_mm' => $schema->number()
                ->description('Viền trắng mở rộng quanh hình in tính bằng mm nếu kích thước nhập theo hình in (mặc định 0).'),
            'dimension_mode' => $schema->string()
                ->description('"cut_size" (mặc định — kích thước khách báo là kích thước thành phẩm bế) hoặc "artwork_size" (kích thước phần hình bên trong, sẽ cộng thêm 2*offset_mm).'),
        ];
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
