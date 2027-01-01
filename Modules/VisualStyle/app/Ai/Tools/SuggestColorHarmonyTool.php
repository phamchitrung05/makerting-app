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
use Modules\VisualStyle\Enums\VisualColorHarmony;
use Modules\VisualStyle\Services\Harmony\VisualToolHarmonyService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp tool gợi ý phối màu OKLCH không gọi AI.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - key(), module(), label(), description(): định danh và mô tả.
 * - requiredPermission(), toolType(), impactLevel(): quyền và mức tác động.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): schema Workflow.
 * - toSdkTool(): tạo adapter SDK (__construct, description, handle, schema).
 * - execute(): chuyển tham số sang dịch vụ thuần PHP và trả JSON.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Tham số SDK/Workflow → phương án và ý màu chuẩn.
 * =====================================================================
 */
class SuggestColorHarmonyTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'visual_style.suggest_color_harmony';

    /** CHỨC NĂNG: Định danh tool. INPUT: Không. OUTPUT: Khóa registry. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Xác định module. INPUT: Không. OUTPUT: Mã module. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Hiển thị tên tool. INPUT: Không. OUTPUT: Nhãn tiếng Việt. */
    public function label(): string
    {
        return 'Gợi ý phối màu thương hiệu';
    }

    /** CHỨC NĂNG: Mô tả cách dùng. INPUT: Không. OUTPUT: Hướng dẫn cho Agent. */
    public function description(): string
    {
        return 'Tính 9 kiểu phối OKLCH bằng PHP, giữ màu thương hiệu, lọc màu cấm và kiểm tra WCAG AA. Truyền recommended_color_intent vào overrides_json.color_intent của visual_style.resolve_mix hoặc color_intent_json của visual_style.propose_exploration_pack.';
    }

    /** CHỨC NĂNG: Khai báo quyền. INPUT: Không. OUTPUT: Quyền xem Visual Style. */
    public function requiredPermission(): ?string
    {
        return 'visual.style.view';
    }

    /** CHỨC NĂNG: Phân loại tool. INPUT: Không. OUTPUT: TYPE_SPECIFIC. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Khai báo tác động. INPUT: Không. OUTPUT: IMPACT_READ. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /** CHỨC NĂNG: Chạy Workflow tại PHP. INPUT: Không. OUTPUT: KIND_PHP. */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /** CHỨC NĂNG: Nhóm Workflow. INPUT: Không. OUTPUT: Nhãn tiếng Việt. */
    public function workflowCategoryLabel(): string
    {
        return 'Thiết kế & Visual Style';
    }

    /** CHỨC NĂNG: Khai báo tham số dùng chung. INPUT: Không. OUTPUT: Các trường SDK/Workflow. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'anchor_hexes_json', 'type' => 'json', 'label' => 'Màu thương hiệu', 'required' => true,
                'description' => 'Mảng JSON hoặc chuỗi dấu phẩy gồm 1–5 mã HEX. Workflow nhận cả anchor_hexes dạng mảng.'],
            ['key' => 'harmony_type', 'type' => 'select', 'label' => 'Kiểu phối màu',
                'options' => array_map(static fn (VisualColorHarmony $type) => ['value' => $type->value, 'label' => $type->label()], VisualColorHarmony::cases()),
                'description' => 'Bỏ trống để lấy cả 9 phương án.'],
            ['key' => 'lock_mode', 'type' => 'select', 'label' => 'Khóa màu', 'default' => 'brand_preservation',
                'options' => [['value' => 'strict_palette', 'label' => 'Giữ chặt màu gốc'],
                    ['value' => 'brand_preservation', 'label' => 'Giữ thương hiệu, thêm tối đa 1 màu nhấn'],
                    ['value' => 'expand_neutral', 'label' => 'Mở rộng tối đa 3 màu nhấn']],
                'description' => 'Luôn giữ màu gốc; giới hạn chỉ áp dụng với màu nhấn sinh thêm.'],
            ['key' => 'avoid_colors_json', 'type' => 'json', 'label' => 'Màu cần tránh',
                'description' => 'Danh sách mã HEX hoặc tên màu tiếng Việt.'],
            ['key' => 'prefer_light_background', 'type' => 'boolean', 'label' => 'Ưu tiên nền sáng', 'default' => true,
                'description' => 'Tắt để dùng nền tối và chữ sáng, vẫn đạt tương phản WCAG AA.'],
        ];
    }

    /** CHỨC NĂNG: Tạo adapter SDK. INPUT: Ngữ cảnh Agent. OUTPUT: Tool nhận schema Workflow. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        /**
         * CHỨC NĂNG FILE: Adapter công cụ màu.
         * CÁC HÀM/METHOD TRONG FILE: __construct(), description(), handle(), schema().
         * INPUT/OUTPUT CỦA CLASS (tổng thể): Tool và request → mô tả, schema, JSON.
         */
        return new class($this) implements Tool
        {
            /** CHỨC NĂNG: Giữ tool chủ. INPUT: Tool. OUTPUT: Adapter. */
            public function __construct(private SuggestColorHarmonyTool $owner) {}

            /** CHỨC NĂNG: Trả mô tả. INPUT: Không. OUTPUT: Chuỗi. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Thực thi. INPUT: Request SDK. OUTPUT: JSON. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all());
            }

            /** CHỨC NĂNG: Dựng schema. INPUT: Bộ schema SDK. OUTPUT: Thuộc tính tool. */
            public function schema(JsonSchema $schema): array
            {
                return $this->owner->buildSdkSchemaFromWorkflowFields($schema);
            }
        };
    }

    /** CHỨC NĂNG: Xử lý lỗi nhập liệu thành JSON. INPUT: Tham số. OUTPUT: JSON ok hoặc error; không gọi LLM. */
    public function execute(array $args): string
    {
        try {
            $result = app(VisualToolHarmonyService::class)->suggest($args);
        } catch (InvalidArgumentException $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
