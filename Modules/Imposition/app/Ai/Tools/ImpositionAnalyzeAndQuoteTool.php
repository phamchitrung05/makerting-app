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
 * =====================================================================
 */
class ImpositionAnalyzeAndQuoteTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'imposition.analyze_and_quote_image';

    public function __construct(
        protected ?ImpositionDraftQuoteService $draftQuoteService = null,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'imposition';
    }

    public function label(): string
    {
        return 'Phân tích ảnh mẫu, lập bình bài nháp & báo giá + ảnh duyệt';
    }

    public function description(): string
    {
        return 'Phân tích trực tiếp ảnh mẫu tem khách gửi hoặc ảnh Agent Thiết kế vừa tạo: tách nền, trích đường bế thật, kiểm tra DPI & Preflight, lưu phiên bình nháp để xưởng in khớp 100% số con/tờ, tính tổng số tờ & giá DC-A3, kèm 2 ảnh PNG duyệt khách (bản sạch & bản kỹ thuật có đường bế). Không tự xuất file PDF/PLT sản xuất. Nếu khách đổi kích thước, truyền lại `project_id` cũ để cập nhật ngay không tạo rác.';
    }

    public function requiredPermission(): ?string
    {
        return 'imposition.create';
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected ImpositionAnalyzeAndQuoteTool $owner,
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

    /** @return array<string, mixed> */
    public function buildSchema(JsonSchema $schema): array
    {
        return [
            'image_path' => $schema->string()
                ->description('Đường dẫn ảnh mẫu nội bộ cần phân tích (bắt buộc ở lần gọi đầu; có thể bỏ trống nếu truyền `project_id` để đổi kích thước/offset trên phiên nháp cũ).'),
            'project_id' => $schema->integer()
                ->description('ID phiên bình nháp đã tạo ở lượt trước (truyền lại khi khách đổi size/số lượng để tái dùng Cache Mask và không tạo rác).'),
            'width_mm' => $schema->number()
                ->description('Chiều rộng hoặc đường kính tem tính bằng mm (vd 5cm -> 50, 4.2cm -> 42).')
                ->required(),
            'height_mm' => $schema->number()
                ->description('Chiều cao tem tính bằng mm (bỏ trống để tự giữ đúng tỷ lệ thật của ảnh mẫu).'),
            'quantity' => $schema->integer()
                ->description('Số lượng tem khách dự kiến đặt (mặc định 100).'),
            'material' => $schema->string()
                ->description('Chất liệu decal tra bảng giá DC-A3: "NHUA", "GIAY", "TRONG", "KRAFT", "XI_BAC"... Mặc định "NHUA".'),
            'offset_mm' => $schema->number()
                ->description('Khoảng viền trắng đường bế (mm), mặc định 1.0.'),
            'dimension_mode' => $schema->string()
                ->description('"cut_size" (mặc định — kích thước thành phẩm), "artwork_size" (kích thước hình in) hoặc "fit_box" (gọn trong khung).'),
            'cut_mode' => $schema->string()
                ->description('"single_outer" (mặc định — 1 tem liền) hoặc "split_objects" (bế rời từng chi tiết).'),
            'bg_removal_mode' => $schema->string()
                ->description('"flood_fill" (mặc định — tách nền phẳng), "ai_rembg" (nếu máy chủ bật AI) hoặc "none" (giữ nguyên PNG trong suốt).'),
            'sheet_preset_code' => $schema->string()
                ->description('Mã khổ giấy nếu khách/nhân viên chỉ định (vd "malibu_330x420", "malibu_330x480").'),
            'title' => $schema->string()
                ->description('Tên gợi nhớ cho phiên bình nháp (vd "Tem Trà Sữa Cô Ba").'),
            'order_id' => $schema->integer()
                ->description('ID đơn hàng cần gắn sẵn (nếu đã có đơn nháp).'),
        ];
    }

    /** @param array<string, mixed> $arguments */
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
