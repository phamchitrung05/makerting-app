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
use Modules\CoreAi\Exceptions\AiGatewayException;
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
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Brief, ý màu tùy chọn và ngữ cảnh thực thi.
 * - OUTPUT: Bộ phương án, cảnh báo màu và trạng thái tạo ảnh hoặc lỗi.
 * =====================================================================
 */
class ProposeVisualExplorationPackTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'visual_style.propose_exploration_pack';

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
        return 'Phối nhiều phương án thiết kế';
    }

    /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. */
    public function description(): string
    {
        return 'Lập bộ 3, 4 hoặc 6 phương án thiết kế khác nhau (A, B, C...) cho 1 yêu cầu để khách so sánh và chọn. Mặc định chỉ lập công thức, chưa tốn phí tạo ảnh. Chỉ đặt generate_images=true khi người dùng nói rõ muốn tạo ảnh, vì mỗi phương án tốn phí 1 ảnh.';
    }

    /** CHỨC NĂNG: Trả quyền người dùng cần có để gọi công cụ. */
    public function requiredPermission(): ?string
    {
        return 'visual.style.create';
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

    /** CHỨC NĂNG: Dựng Tool `laravel/ai` theo ngữ cảnh chạy. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo đối tượng. */
            public function __construct(
                protected ProposeVisualExplorationPackTool $owner,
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
                return $this->owner->executePropose($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Khai báo tham số công cụ nhận từ AI. */
            public function schema(JsonSchema $schema): array
            {
                return [
                    'case_id' => $schema->string()
                        ->required()
                        ->description('Mã ca thiết kế / mã hội thoại, dùng xuyên suốt các bước sau.'),
                    'brief_text' => $schema->string()
                        ->required()
                        ->description('Yêu cầu thiết kế của khách bằng tiếng Việt.'),
                    'design_type' => $schema->string()
                        ->description('Loại thiết kế: print_label, logo, cup_screen_print, illustration, packaging_menu hoặc product_photo.'),
                    'strategy' => $schema->string()
                        ->description('Số phương án: quick_3 (3 mẫu), balanced_4 (4 mẫu, mặc định) hoặc wide_6 (6 mẫu).'),
                    'customer_id' => $schema->integer()
                        ->min(1)
                        ->description('ID khách hàng trong CRM nếu đã biết chắc, để ưu tiên gu khách từng chốt. Không đoán.'),
                    'brief_json' => $schema->string()
                        ->description('Chuỗi JSON nội dung cần in: brand_name, product_name, slogan, phone, address, website.'),
                    'color_intent_json' => $schema->string()
                        ->description('Chuỗi JSON ý màu chung cho mọi phương án, ví dụ {"roles":[{"role":"text","hex":"#18181B"}],"avoid":[],"questions":[]}. Bỏ khóa nếu khách không nói về màu.'),
                    'print_profile_json' => $schema->string()
                        ->description('Chuỗi JSON khổ in (vd: {"width_mm":40,"height_mm":70,"max_colors":1}).'),
                    'aspect_ratio' => $schema->string()
                        ->description('Tỷ lệ ảnh (vd 1:1, 9:16). Bỏ trống để tự chọn theo khổ in.'),
                    'generate_images' => $schema->boolean()
                        ->description('true = tạo ảnh ngay cho mọi phương án (CÓ PHÍ). Mặc định false.'),
                ];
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
