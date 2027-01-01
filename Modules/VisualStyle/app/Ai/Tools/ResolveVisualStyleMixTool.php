<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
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
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class ResolveVisualStyleMixTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'visual_style.resolve_mix';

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
        return 'Thiết kế & Visual Style';
    }

    /**
     * CHỨC NĂNG: Dùng chung tham số cho Workflow và SDK. INPUT: Không có. OUTPUT: Danh sách trường.
     */
    public function workflowFieldsSchema(): array
    {
        return [
            [
                'key' => 'case_id', 'type' => 'text', 'label' => 'Mã ca thiết kế (case_id)', 'required' => true,
                'description' => 'Mã ca thiết kế / mã hội thoại (bắt buộc) để theo dõi brief_version và giữ nguyên bố cục khi khách sửa nhỏ.',
            ],
            [
                'key' => 'style_id', 'type' => 'integer', 'label' => 'ID Visual Style nền',
                'description' => 'ID Visual Style nền đã chọn từ visual_style.search (có thể bỏ trống nếu khách chỉ sửa chi tiết nhỏ như SĐT trên bản đã chốt).',
            ],
            [
                'key' => 'style_version', 'type' => 'integer', 'label' => 'Phiên bản Style',
                'description' => 'Phiên bản phát hành của Style (bỏ trống sẽ lấy bản đang hoạt động).',
            ],
            [
                'key' => 'design_type', 'type' => 'select', 'label' => 'Loại thiết kế',
                'options' => [['value' => 'print_label', 'label' => 'Tem nhãn in'], ['value' => 'logo', 'label' => 'Logo'], ['value' => 'cup_screen_print', 'label' => 'In lụa ly'], ['value' => 'illustration', 'label' => 'Minh họa'], ['value' => 'packaging_menu', 'label' => 'Bao bì / Thực đơn'], ['value' => 'product_photo', 'label' => 'Ảnh sản phẩm']],
                'description' => 'Loại thiết kế: print_label, logo, cup_screen_print, illustration, packaging_menu hoặc product_photo.',
            ],
            [
                'key' => 'brief_text', 'type' => 'textarea', 'label' => 'Tin nhắn yêu cầu mới nhất', 'placeholder' => '{{ message }}',
                'description' => 'Tin nhắn yêu cầu mới nhất của khách hàng.',
            ],
            [
                'key' => 'brief_json', 'type' => 'json', 'label' => 'Nội dung chữ cần in (JSON)',
                'description' => 'Chuỗi JSON nội dung in của khách (vd: {"brand_name":"CHÚT","product_name":"TRÀ SỮA HẠT","phone":"0909888777"}).',
            ],
            [
                'key' => 'dna_sources_json', 'type' => 'json', 'label' => 'Nguồn ảnh theo từng nhóm DNA (JSON)',
                'description' => 'Chuỗi JSON nguồn ảnh theo từng nhóm DNA (vd: {"composition":"ref:12","typography":"ref:15","color_mood":"brief_v3"}).',
            ],
            [
                'key' => 'overrides_json', 'type' => 'json', 'label' => 'Ghi đè nhóm DNA (JSON)',
                'description' => 'Chuỗi JSON ghi đè từng nhóm DNA. Khi khách nói màu, dùng color_intent, ví dụ {"color_intent":{"roles":[{"role":"background","hex":"#F5EBD2","name":"be"}],"avoid":[],"questions":[]}}. Bỏ color_intent khi khách không nói màu.',
            ],
            [
                'key' => 'print_profile_json', 'type' => 'json', 'label' => 'Ràng buộc kỹ thuật in (JSON)',
                'description' => 'Chuỗi JSON ràng buộc kỹ thuật in (vd: {"width_mm":40,"height_mm":70,"bleed_mm":2,"max_colors":1}).',
            ],
            [
                'key' => 'lock_by_user', 'type' => 'boolean', 'label' => 'Khóa cố định Style & bố cục', 'default' => false,
                'description' => 'Đặt true để khóa cố định Style & bố cục sau khi khách/nhân viên chốt.',
            ],
        ];
    }

    /** CHỨC NĂNG: Trả mã định danh của công cụ. INPUT: không có. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả mã module sở hữu. INPUT: không có. OUTPUT: string. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. INPUT: không có. OUTPUT: string. */
    public function label(): string
    {
        return 'Phối trộn DNA 3 lớp & Chốt Bản phối Thiết kế';
    }

    /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. INPUT: không có. OUTPUT: chuỗi mô tả. */
    public function description(): string
    {
        return 'Chốt bản phối DNA 3 lớp theo case_id và brief_version (ưu tiên: Quyền & Print Profile → Ghi đè mới nhất của khách → Nguồn ảnh từng nhóm dna_sources → Style đã phát hành). Tự bỏ thông số camera cho thiết kế 2D, giữ nguyên Style/bố cục khi khách chỉ sửa chi tiết nhỏ (như SĐT), kiểm tra xung đột/OCR tiếng Việt và trả prompt_payload gọn sạch để gọi media.generate_image.';
    }

    /** CHỨC NĂNG: Trả quyền người dùng cần có để gọi công cụ. INPUT: không có. OUTPUT: tên quyền. */
    public function requiredPermission(): ?string
    {
        return 'visual.style.view';
    }

    /** CHỨC NĂNG: Trả loại công cụ. INPUT: không có. OUTPUT: TYPE_SPECIFIC. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Trả mức độ ảnh hưởng (đọc hoặc ghi) của công cụ. INPUT: không có. OUTPUT: mức tác động. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    /** CHỨC NĂNG: Tạo công cụ gắn với ngữ cảnh của lượt chạy Agent. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG FILE: Adapter SDK; INPUT: owner, context. OUTPUT: mô tả, schema, kết quả handle(). */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo đối tượng. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
            public function __construct(
                protected ResolveVisualStyleMixTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. INPUT: không có. OUTPUT: chuỗi mô tả. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chạy công cụ với tham số AI gửi và trả kết quả JSON. INPUT: $request. OUTPUT: JSON; gọi nghiệp vụ của Tool. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeResolveMix($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Khai báo tham số công cụ nhận từ AI. INPUT: $schema. OUTPUT: mảng thuộc tính SDK. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['style_id']->min(1);
                $props['style_version']->min(1);

                return $props;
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
