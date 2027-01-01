<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\Http\Requests\PlanVisualExplorationRequest;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Services\Exploration\VisualExplorationGenerationService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Support\VisualStyleToolPayloadHelper;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.propose_exploration_pack` — lập bộ
 * 3–6 phương án thiết kế khác nhau cho 1 yêu cầu; chỉ tạo ảnh (có phí)
 * khi `generate_images = true`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata Tool.
 * - toolType() / impactLevel(): phân loại `specific` + `write`.
 * - describeVariants() / colorWarnings() / json(): tóm tắt phương án, gộp cảnh báo màu và trả JSON.
 * - toSdkTool() / executePropose(): lập công thức và (tùy chọn) xếp hàng tạo ảnh.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class ProposeVisualExplorationPackTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'visual_style.propose_exploration_pack';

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
        return 'Thiết kế & Visual Style';
    }

    /**
     * CHỨC NĂNG: Dùng chung tham số cho Workflow và SDK. INPUT: Không có. OUTPUT: Trường và tỷ lệ ảnh hợp lệ từ Media.
     */
    public function workflowFieldsSchema(): array
    {
        return [
            [
                'key' => 'case_id', 'type' => 'text', 'label' => 'Mã ca thiết kế (case_id)', 'required' => true,
                'description' => 'Mã ca thiết kế / mã hội thoại, dùng xuyên suốt các bước sau.',
            ],
            [
                'key' => 'brief_text', 'type' => 'textarea', 'label' => 'Yêu cầu thiết kế của khách', 'required' => true, 'placeholder' => '{{ message }}',
                'description' => 'Yêu cầu thiết kế của khách bằng tiếng Việt.',
            ],
            [
                'key' => 'design_type', 'type' => 'select', 'label' => 'Loại thiết kế',
                'options' => [['value' => 'print_label', 'label' => 'Tem nhãn in'], ['value' => 'logo', 'label' => 'Logo'], ['value' => 'cup_screen_print', 'label' => 'In lụa ly'], ['value' => 'illustration', 'label' => 'Minh họa'], ['value' => 'packaging_menu', 'label' => 'Bao bì / Thực đơn'], ['value' => 'product_photo', 'label' => 'Ảnh sản phẩm']],
                'description' => 'Loại thiết kế: print_label, logo, cup_screen_print, illustration, packaging_menu hoặc product_photo.',
            ],
            [
                'key' => 'strategy', 'type' => 'select', 'label' => 'Chiến lược số phương án', 'default' => 'balanced_4',
                'options' => [['value' => 'quick_3', 'label' => '3 mẫu nhanh (quick_3)'], ['value' => 'balanced_4', 'label' => '4 mẫu cân bằng (balanced_4)'], ['value' => 'wide_6', 'label' => '6 mẫu mở rộng (wide_6)']],
                'description' => 'Số phương án: quick_3 (3 mẫu), balanced_4 (4 mẫu, mặc định) hoặc wide_6 (6 mẫu).',
            ],
            [
                'key' => 'customer_id', 'type' => 'integer', 'label' => 'ID khách hàng CRM',
                'description' => 'ID khách hàng trong CRM nếu đã biết chắc, để ưu tiên gu khách từng chốt. Không đoán.',
            ],
            [
                'key' => 'brief_json', 'type' => 'json', 'label' => 'Nội dung chữ cần in (JSON)',
                'description' => 'Chuỗi JSON nội dung cần in: brand_name, product_name, slogan, phone, address, website.',
            ],
            [
                'key' => 'color_intent_json', 'type' => 'json', 'label' => 'Ý màu của khách (JSON)',
                'description' => 'Chuỗi JSON ý màu chung cho mọi phương án, ví dụ {"roles":[{"role":"text","hex":"#18181B"}],"avoid":[],"questions":[]}. Bỏ khóa nếu khách không nói về màu.',
            ],
            [
                'key' => 'print_profile_json', 'type' => 'json', 'label' => 'Khổ in & kỹ thuật in (JSON)',
                'description' => 'Chuỗi JSON khổ in (vd: {"width_mm":40,"height_mm":70,"max_colors":1}).',
            ],
            [
                'key' => 'aspect_ratio', 'type' => 'select', 'label' => 'Tỷ lệ ảnh (vd: 1:1, 9:16)',
                'options' => array_map(
                    static fn (string $ratio): array => ['value' => $ratio, 'label' => $ratio],
                    MediaMetadataHelper::aspectRatioValues(),
                ),
                'description' => 'Tỷ lệ ảnh (vd 1:1, 9:16). Bỏ trống để tự chọn theo khổ in.',
            ],
            [
                'key' => 'generate_images', 'type' => 'boolean', 'label' => 'Tạo ảnh AI ngay cho bộ phương án (tốn phí)', 'default' => false,
                'description' => 'true = tạo ảnh ngay cho mọi phương án (CÓ PHÍ). Mặc định false.',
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
        return 'Phối nhiều phương án thiết kế';
    }

    /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. INPUT: không có. OUTPUT: chuỗi mô tả. */
    public function description(): string
    {
        return 'Lập bộ 3, 4 hoặc 6 phương án thiết kế khác nhau (A, B, C...) cho 1 yêu cầu để khách so sánh và chọn. Mặc định chỉ lập công thức, chưa tốn phí tạo ảnh. Chỉ đặt generate_images=true khi người dùng nói rõ muốn tạo ảnh, vì mỗi phương án tốn phí 1 ảnh.';
    }

    /** CHỨC NĂNG: Trả quyền người dùng cần có để gọi công cụ. INPUT: không có. OUTPUT: tên quyền. */
    public function requiredPermission(): ?string
    {
        return 'visual.style.create';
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

    /** CHỨC NĂNG: Dựng Tool `laravel/ai` theo ngữ cảnh chạy. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG FILE: Adapter SDK; INPUT: owner, context. OUTPUT: mô tả, schema, kết quả handle(). */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo đối tượng. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
            public function __construct(
                protected ProposeVisualExplorationPackTool $owner,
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
                return $this->owner->executePropose($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Khai báo tham số công cụ nhận từ AI. INPUT: $schema. OUTPUT: mảng thuộc tính SDK. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['customer_id']->min(1);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Lập bộ phương án và (tùy chọn) xếp hàng tạo ảnh, trả JSON gọn cho Agent.
     * INPUT : array<string, mixed> $args, AgentExecutionContextContract $context. OUTPUT: string JSON.
     * SIDE EFFECT: ghi `visual_exploration_packs`/`variants`/`visual_style_mixes`; dispatch job tạo ảnh khi được yêu cầu.
     *
     * @param  array<string, mixed>  $args
     */
    public function executePropose(array $args, AgentExecutionContextContract $context): string
    {
        $input = array_filter([
            'case_id'       => trim((string) ($args['case_id'] ?? '')),
            'brief_text'    => trim((string) ($args['brief_text'] ?? '')),
            'design_type'   => $args['design_type'] ?? null,
            'strategy'      => $args['strategy'] ?? null,
            'customer_id'   => $args['customer_id'] ?? null,
            'aspect_ratio'  => $args['aspect_ratio'] ?? null,
            'brief'         => VisualStyleToolPayloadHelper::decodeJsonObject($args['brief_json'] ?? null),
            'print_profile' => VisualStyleToolPayloadHelper::decodeJsonObject($args['print_profile_json'] ?? null),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        if (! VisualStyleToolPayloadHelper::isOmitted($args['color_intent_json'] ?? null)) {
            $intent = VisualStyleToolPayloadHelper::strictObject($args['color_intent_json']);
            if ($intent === null) {
                return $this->json(['ok' => false, 'error' => 'invalid_input', 'message' => 'color_intent_json phải là chuỗi JSON chứa một đối tượng.']);
            }
            $input['overrides'] = ['color_intent' => $intent];
        }

        // Dùng chung quy tắc với API để Agent không truyền được mã khách, số mẫu hay tỷ lệ sai.
        $request = new PlanVisualExplorationRequest();
        $validator = Validator::make($input, $request->rules(), $request->messages());
        if ($validator->fails()) {
            return $this->json(['ok' => false, 'error' => 'invalid_input', 'message' => $validator->errors()->first()]);
        }

        $validated = VisualStyleToolPayloadHelper::cleanColorIntent($validator->validated());
        try {
            $pack = app(VisualExplorationPackService::class)
                ->planPack(VisualExplorationPackRequestDto::fromArray($validated, $context->userId()));
        } catch (InvalidArgumentException|AiGatewayException $e) {
            return $this->json(['ok' => false, 'error' => 'plan_failed', 'message' => $e->getMessage()]);
        }

        $taskRunId = null;
        $generationError = null;
        if (($args['generate_images'] ?? false) === true) {
            try {
                $taskRunId = (string) app(VisualExplorationGenerationService::class)
                    ->requestGeneration($pack, null, $context->userId())->id;
            } catch (InvalidArgumentException|AiGatewayException $e) {
                $generationError = $e->getMessage();
            }
        }

        return $this->json([
            'ok'               => true,
            'pack_id'          => (int) $pack->id,
            'case_id'          => (string) $pack->case_id,
            'design_type'      => (string) $pack->design_type,
            'aspect_ratio'     => (string) $pack->aspect_ratio,
            'variants'         => $this->describeVariants($pack),
            'warnings'         => $this->colorWarnings($pack),
            'images_queued'    => $taskRunId !== null,
            'task_run_id'      => $taskRunId,
            'generation_error' => $generationError,
            'where_to_view'    => 'Visual Styles → tab "Phối nhiều mẫu & chốt gu" → "Mở lại bộ gần đây".',
        ]);
    }

    /**
     * CHỨC NĂNG: Gộp cảnh báo màu và giới hạn mực, giữ các gợi ý khác nhau của từng mẫu.
     * INPUT: Bộ phương án. OUTPUT: Danh sách cảnh báo duy nhất. SIDE EFFECT: Đọc bản phối theo lô.
     */
    private function colorWarnings(VisualExplorationPack $pack): array
    {
        return $pack->variants->loadMissing('mix:id,warnings_json')
            ->flatMap(fn ($variant) => $variant->mix?->warnings_json ?? [])
            ->filter(fn (array $warning) => str_contains($warning['code'], 'color'))
            ->unique(fn (array $warning) => [$warning['code'], $warning['message']])
            ->values()->all();
    }

    /** CHỨC NĂNG: Rút gọn danh sách phương án cho Agent. INPUT: $pack. OUTPUT: list<array<string, string>>. */
    private function describeVariants(VisualExplorationPack $pack): array
    {
        return $pack->variants->map(static fn (VisualExplorationVariant $variant): array => [
            'slot_code' => (string) $variant->slot_code,
            'label'     => (string) $variant->label,
            'rationale' => (string) $variant->rationale_text,
        ])->values()->all();
    }

    /** CHỨC NĂNG: Mã hóa JSON giữ nguyên tiếng Việt. INPUT: array $data. OUTPUT: string. */
    private function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
