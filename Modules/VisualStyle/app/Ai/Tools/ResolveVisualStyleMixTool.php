<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Http\Requests\ResolveVisualStyleMixRequest;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Modules\VisualStyle\Support\VisualStyleToolPayloadHelper;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.resolve_mix` — Tổng hợp & chốt bản
 * phối DNA 3 lớp (Style phát hành + Nguồn ảnh từng nhóm + Brief/Print Profile)
 * theo `case_id` & `brief_version`, xuất `prompt_payload` gọn sạch cho
 * Agent Thiết kế (không truyền cả thư viện hay nội dung mẫu cũ).
 * =====================================================================
 *
 * Thuộc `Modules/VisualStyle` (Tầng 2), implement `StudioToolContract` +
 * `HasToolMetadataContract` (`TYPE_SPECIFIC`, `IMPACT_WRITE`, quyền `visual.style.view`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata Tool.
 * - toolType() / impactLevel(): phân loại `specific` + `write`.
 * - toSdkTool() / executeResolveMix(): gọi `VisualStyleMixResolverService::resolve()`.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Brief, ghi đè và ngữ cảnh thực thi.
 * - OUTPUT: Bản phối từ dữ liệu đã kiểm tra hoặc lỗi đầu vào.
 * =====================================================================
 */
class ResolveVisualStyleMixTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'visual_style.resolve_mix';

    /** CHỨC NĂNG: Trả mã định danh của công cụ. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả mã module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return 'Phối trộn DNA 3 lớp & Chốt Bản phối Thiết kế';
    }

    /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. */
    public function description(): string
    {
        return 'Chốt bản phối DNA 3 lớp theo case_id và brief_version (ưu tiên: Quyền & Print Profile → Ghi đè mới nhất của khách → Nguồn ảnh từng nhóm dna_sources → Style đã phát hành). Tự bỏ thông số camera cho thiết kế 2D, giữ nguyên Style/bố cục khi khách chỉ sửa chi tiết nhỏ (như SĐT), kiểm tra xung đột/OCR tiếng Việt và trả prompt_payload gọn sạch để gọi media.generate_image.';
    }

    /** CHỨC NĂNG: Trả quyền người dùng cần có để gọi công cụ. */
    public function requiredPermission(): ?string
    {
        return 'visual.style.view';
    }

    /** CHỨC NĂNG: Trả loại công cụ. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Trả mức độ ảnh hưởng (đọc hoặc ghi) của công cụ. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    /** CHỨC NĂNG: Tạo công cụ gắn với ngữ cảnh của lượt chạy Agent. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo đối tượng. */
            public function __construct(
                protected ResolveVisualStyleMixTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chạy công cụ với tham số AI gửi và trả kết quả JSON. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeResolveMix($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Khai báo tham số công cụ nhận từ AI. */
            public function schema(JsonSchema $schema): array
            {
                return [
                    'case_id' => $schema->string()
                        ->required()
                        ->description('Mã ca thiết kế / mã hội thoại (bắt buộc) để theo dõi brief_version và giữ nguyên bố cục khi khách sửa nhỏ.'),
                    'style_id' => $schema->integer()
                        ->min(1)
                        ->description('ID Visual Style nền đã chọn từ visual_style.search (có thể bỏ trống nếu khách chỉ sửa chi tiết nhỏ như SĐT trên bản đã chốt).'),
                    'style_version' => $schema->integer()
                        ->min(1)
                        ->description('Phiên bản phát hành của Style (bỏ trống sẽ lấy bản đang hoạt động).'),
                    'design_type' => $schema->string()
                        ->description('Loại thiết kế: print_label, logo, cup_screen_print, illustration, packaging_menu hoặc product_photo.'),
                    'brief_text' => $schema->string()
                        ->description('Tin nhắn yêu cầu mới nhất của khách hàng.'),
                    'brief_json' => $schema->string()
                        ->description('Chuỗi JSON nội dung in của khách (vd: {"brand_name":"CHÚT","product_name":"TRÀ SỮA HẠT","phone":"0909888777"}).'),
                    'dna_sources_json' => $schema->string()
                        ->description('Chuỗi JSON nguồn ảnh theo từng nhóm DNA (vd: {"composition":"ref:12","typography":"ref:15","color_mood":"brief_v3"}).'),
                    'overrides_json' => $schema->string()
                        ->description('Chuỗi JSON ghi đè từng nhóm DNA. Khi khách nói màu, dùng color_intent, ví dụ {"color_intent":{"roles":[{"role":"background","hex":"#F5EBD2","name":"be"}],"avoid":[],"questions":[]}}. Bỏ color_intent khi khách không nói màu.'),
                    'print_profile_json' => $schema->string()
                        ->description('Chuỗi JSON ràng buộc kỹ thuật in (vd: {"width_mm":40,"height_mm":70,"bleed_mm":2,"max_colors":1}).'),
                    'lock_by_user' => $schema->boolean()
                        ->description('Đặt true để khóa cố định Style & bố cục sau khi khách/nhân viên chốt.'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Gọi `VisualStyleMixResolverService::resolve()` và trả JSON gọn cho Agent Thiết kế.
     * INPUT : array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON. SIDE EFFECT: Ghi bản phối mới vào `visual_style_mixes`.
     *
     * @param  array<string, mixed>  $args
     */
    public function executeResolveMix(array $args, AgentExecutionContextContract $context): string
    {
        $caseId = trim((string) ($args['case_id'] ?? ''));
        if ($caseId === '') {
            return (string) json_encode([
                'ok'      => false,
                'error'   => 'case_id_required',
                'message' => 'Thiếu case_id để quản lý phiên bản bản phối DNA.',
            ], JSON_UNESCAPED_UNICODE);
        }

        $overrides = ! VisualStyleToolPayloadHelper::isOmitted($args['overrides_json'] ?? null)
            ? VisualStyleToolPayloadHelper::strictObject($args['overrides_json'])
            : ($args['overrides'] ?? []);
        if (! is_array($overrides) || ($overrides !== [] && array_is_list($overrides))) {
            return (string) json_encode([
                'ok' => false, 'error' => 'invalid_input', 'message' => 'overrides_json phải là chuỗi JSON chứa một đối tượng.',
            ], JSON_UNESCAPED_UNICODE);
        }

        $request = new ResolveVisualStyleMixRequest();
        $validator = Validator::make([
            'case_id'       => $caseId,
            'style_id'      => $args['style_id'] ?? null,
            'style_version' => $args['style_version'] ?? null,
            'design_type'   => $args['design_type'] ?? null,
            'brief_text'    => $args['brief_text'] ?? null,
            'brief'         => VisualStyleToolPayloadHelper::decodeJsonObject($args['brief_json'] ?? ($args['brief'] ?? null)),
            'dna_sources'   => VisualStyleToolPayloadHelper::decodeJsonObject($args['dna_sources_json'] ?? ($args['dna_sources'] ?? null)),
            'overrides'     => $overrides,
            'print_profile' => VisualStyleToolPayloadHelper::decodeJsonObject($args['print_profile_json'] ?? ($args['print_profile'] ?? null)),
            'lock_by_user'  => (bool) ($args['lock_by_user'] ?? false),
            'persist'       => true,
        ], $request->rules(), $request->messages());
        if ($validator->fails()) {
            return (string) json_encode([
                'ok' => false, 'error' => 'invalid_input', 'message' => $validator->errors()->first(),
            ], JSON_UNESCAPED_UNICODE);
        }

        $input = VisualStyleToolPayloadHelper::cleanColorIntent($validator->validated());
        $dto = VisualStyleMixRequestDto::fromArray($input, $context->userId());

        /** @var VisualStyleMixResolverService $resolver */
        $resolver = app(VisualStyleMixResolverService::class);
        $result = $resolver->resolve($dto);

        return (string) json_encode([
            'ok'                        => true,
            'mix_id'                    => $result->mixId,
            'case_id'                   => $result->caseId,
            'brief_version'             => $result->briefVersion,
            'status'                    => $result->status,
            'style_id'                  => $result->styleId,
            'style_name'                => $result->styleName,
            'style_version'             => $result->styleVersion,
            'design_type'               => $result->designType,
            'locked_by_user'            => $result->lockedByUser,
            'preserved_previous_layout' => $result->preservedPreviousLayout,
            'kept_summary'              => $result->keptSummary,
            'overridden_summary'        => $result->overriddenSummary,
            'excluded_summary'          => $result->excludedSummary,
            'warnings'                  => $result->warnings,
            'prompt_payload'            => $result->promptPayload,
        ], JSON_UNESCAPED_UNICODE);
    }
}
