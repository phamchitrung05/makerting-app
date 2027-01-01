<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;
use Modules\VisualStyle\Support\VisualStyleToolPayloadHelper;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.select_taste_variant` — chốt phương
 * án khách đã chọn (vd "chốt mẫu B", "nền mẫu B chữ mẫu A"), khóa công
 * thức vào `case_id` và ghi nhớ gu khách.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata Tool.
 * - toolType() / impactLevel(): phân loại `specific` + `write`.
 * - toSdkTool() / executeSelect(): tìm bộ phương án và gọi `selectVariant()`.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - fail(), json(): chuẩn hóa phản hồi và mã hóa JSON.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class SelectVisualTasteVariantTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'visual_style.select_taste_variant';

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
                'description' => 'Mã ca thiết kế của bộ phương án.',
            ],
            [
                'key' => 'slot_code', 'type' => 'text', 'label' => 'Mã mẫu khách chốt (A, B, C...)', 'required' => true, 'placeholder' => '{{ slots.selected_slot }}',
                'description' => 'Chữ cái của mẫu được chốt (A, B, C...).',
            ],
            [
                'key' => 'pack_id', 'type' => 'integer', 'label' => 'ID bộ phương án (bỏ trống lấy mới nhất)',
                'description' => 'ID bộ phương án. Bỏ trống sẽ lấy bộ mới nhất của case_id.',
            ],
            [
                'key' => 'hybrid_sections_json', 'type' => 'json', 'label' => 'Mượn thành phần từ mẫu khác (JSON)',
                'description' => 'Chuỗi JSON phần mượn từ mẫu khác, dạng {"<nhóm>":"<mẫu>"}. Nhóm: typography (chữ), composition (bố cục/khung), environment (nền), decoration (họa tiết), color_mood (màu). Vd "nền mẫu B chữ mẫu A" = slot_code "B" và {"typography":"A"}.',
            ],
            [
                'key' => 'feedback', 'type' => 'textarea', 'label' => 'Góp ý nguyên văn của khách', 'placeholder' => '{{ message }}',
                'description' => 'Góp ý nguyên văn của khách khi chốt.',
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
        return 'Chốt phương án khách chọn';
    }

    /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. INPUT: không có. OUTPUT: chuỗi mô tả. */
    public function description(): string
    {
        return 'Chốt phương án khách đã chọn trong bộ vừa phối (vd "chốt mẫu B"), có thể mượn từng phần từ mẫu khác (vd "nền mẫu B, chữ mẫu A"). Khóa công thức vào case_id để các lần sửa sau giữ nguyên bố cục, và ghi nhớ gu của khách. Chỉ gọi khi khách/nhân viên đã nói rõ mẫu được chọn.';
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
                protected SelectVisualTasteVariantTool $owner,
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
                return $this->owner->executeSelect($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Khai báo tham số công cụ nhận từ AI. INPUT: $schema. OUTPUT: mảng thuộc tính SDK. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['pack_id']->min(1);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Chốt phương án theo `case_id` + `slot_code`, trả bản phối đã khóa cho Agent.
     * INPUT : array<string, mixed> $args, AgentExecutionContextContract $context. OUTPUT: string JSON.
     * SIDE EFFECT: ghi bản phối đã khóa, cập nhật pack/variants và hồ sơ gu khách.
     *
     * @param  array<string, mixed>  $args
     */
    public function executeSelect(array $args, AgentExecutionContextContract $context): string
    {
        $caseId = trim((string) ($args['case_id'] ?? ''));
        $slotCode = mb_strtoupper(trim((string) ($args['slot_code'] ?? '')), 'UTF-8');
        if ($caseId === '' || $slotCode === '') {
            return $this->fail('invalid_input', 'Thiếu case_id hoặc chữ cái của mẫu cần chốt.');
        }

        // Luôn lọc theo case_id, kể cả khi có pack_id, để không chốt nhầm bộ của khách khác.
        $query = VisualExplorationPack::query()->forCase($caseId);
        if (is_numeric($args['pack_id'] ?? null)) {
            $query->whereKey((int) $args['pack_id']);
        }
        $pack = $query->with('variants')->first();
        if ($pack === null) {
            return $this->fail('pack_not_found', "Không tìm thấy bộ phương án nào của ca {$caseId}.");
        }

        $variant = $pack->variants->first(
            static fn (VisualExplorationVariant $item): bool => mb_strtoupper((string) $item->slot_code, 'UTF-8') === $slotCode,
        );
        if ($variant === null) {
            return $this->fail('variant_not_found', "Bộ phương án không có mẫu {$slotCode}. Các mẫu hiện có: " . $pack->variants->pluck('slot_code')->implode(', ') . '.');
        }

        try {
            $selected = app(VisualExplorationSelectionService::class)->selectVariant(
                $pack,
                $variant,
                isset($args['feedback']) ? (string) $args['feedback'] : null,
                VisualStyleToolPayloadHelper::decodeJsonObject($args['hybrid_sections_json'] ?? null),
                $context->userId(),
            );
        } catch (InvalidArgumentException $e) {
            return $this->fail('select_failed', $e->getMessage());
        }

        return $this->json([
            'ok'             => true,
            'pack_id'        => (int) $selected->id,
            'case_id'        => (string) $selected->case_id,
            'selected_slot'  => (string) $selected->selectedVariant?->slot_code,
            'mix_id'         => $selected->locked_case_mix_id,
            'brief_version'  => $selected->lockedMix?->brief_version,
            'dna_sources'    => (object) ($selected->lockedMix?->dna_sources_json ?? []),
            'media_asset_id' => $selected->selectedVariant?->media_asset_id,
            'next_step'      => 'Khi cần sửa hoặc tạo bản cuối: gọi visual_style.resolve_mix với cùng case_id, KHÔNG truyền style_id hay dna_sources_json, rồi mới tạo ảnh.',
        ]);
    }

    /** CHỨC NĂNG: Trả JSON lỗi thống nhất. INPUT: mã lỗi, thông báo. OUTPUT: string JSON. */
    private function fail(string $error, string $message): string
    {
        return $this->json(['ok' => false, 'error' => $error, 'message' => $message]);
    }

    /** CHỨC NĂNG: Mã hóa JSON giữ nguyên tiếng Việt. INPUT: array $data. OUTPUT: string. */
    private function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
