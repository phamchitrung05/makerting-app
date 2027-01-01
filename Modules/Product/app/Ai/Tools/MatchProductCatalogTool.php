<?php

namespace Modules\Product\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\Product\Models\Product;
use Modules\Product\Services\ProductCatalogMatcherService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `product.match_catalog` chọn đúng sản phẩm từ
 * danh mục đang bán bằng LLM (có xác thực ID thật & fallback PHP scoring).
 * =====================================================================
 *
 * Khắc phục tình huống câu mô tả tự nhiên từ khách/chủ shop (vd `"Ly nhựa 500ml
 * loại thông dụng, gồm in"`) không khớp chuỗi `LIKE` cứng nhắc.
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - key() / module() / label() / description(): cung cấp metadata Tool.
 * - requiredPermission() / toolType() / impactLevel(): khai báo quyền, loại và tác động.
 * - toSdkTool() / execute(): bọc SDK và gọi dịch vụ khớp danh mục bằng AI.
 * - Adapter SDK: __construct() / description() / handle() / schema() / name(): nối SDK với Tool.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Tham số Tool, cấu hình và ngữ cảnh Agent.
 * - OUTPUT: Metadata/schema Workflow hoặc JSON sản phẩm khớp; gọi ProductCatalogMatcherService.
 * =====================================================================
 */
class MatchProductCatalogTool implements HasToolMetadataContract, StudioToolContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'product.match_catalog';

    /** CHỨC NĂNG: Trả mã định danh duy nhất của Tool. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu Tool. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'product';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trong Studio. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Khớp & Chọn Sản phẩm Thông minh';
    }

    /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Khớp mô tả tự nhiên của khách/chủ shop (kể cả cách gọi đời thường như "ly thông dụng") với đúng `product_id` đang bán trong danh mục, kèm độ tin cậy (`high` | `medium` | `low`).';
    }

    /** CHỨC NĂNG: Trả quyền cần có để sử dụng Tool. INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'product.view';
    }

    /** CHỨC NĂNG: Phân loại nghiệp vụ của Tool. INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Khai báo mức tác động của Tool. INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /** CHỨC NĂNG: Khai báo cách chạy Tool trong Workflow. INPUT: không. OUTPUT: php hoặc ai. */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_AI;
    }

    /** CHỨC NĂNG: Gom nhóm Tool trên Workflow Canvas. INPUT: không. OUTPUT: nhãn tiếng Việt. */
    public function workflowCategoryLabel(): string
    {
        return 'Sản phẩm & Báo giá AI';
    }

    /** CHỨC NĂNG: Khai báo trường dùng chung cho Workflow và SDK. INPUT: không. OUTPUT: danh sách schema trường. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'query', 'type' => 'text', 'label' => 'Mô tả sản phẩm cần khớp', 'required' => true, 'placeholder' => '{{ message }}', 'description' => 'Mô tả sản phẩm cần khớp (vd "Ly nhựa 500ml loại thông dụng").'],
            ['key' => 'size', 'type' => 'text', 'label' => 'Kích thước / Dung tích', 'placeholder' => '{{ slots.size }}', 'description' => 'Kích thước hoặc dung tích bổ sung nếu tách riêng (vd "500ml", "4x6cm").'],
            ['key' => 'limit', 'type' => 'integer', 'label' => 'Số ứng viên tối đa', 'default' => 5, 'description' => 'Số ứng viên tối đa trả về (mặc định 5).'],
        ];
    }

    /** CHỨC NĂNG: Bọc Tool cùng ngữ cảnh thực thi để SDK sử dụng. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $tool = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($tool, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $owner, $context. OUTPUT: void. */
            public function __construct(
                private readonly MatchProductCatalogTool $owner,
                private readonly AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Trả tên Tool cho SDK. INPUT: không. OUTPUT: string. */
            public function name(): string
            {
                return $this->owner->key();
            }

            /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: Stringable|string. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chuyển tham số SDK và ngữ cảnh sang Tool nghiệp vụ. INPUT: $request. OUTPUT: Stringable|string. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Dựng schema SDK từ trường Workflow và giữ ràng buộc riêng. INPUT: $schema. OUTPUT: array. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Gọi dịch vụ khớp danh mục và trả ứng viên cùng độ tin cậy.
     * INPUT: $args chứa mô tả, kích thước, giới hạn; $context là ngữ cảnh Agent. OUTPUT: string JSON.
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $query = trim((string) ($args['query'] ?? ''));
        $size = isset($args['size']) ? trim((string) $args['size']) : null;
        $limit = max(1, min(20, (int) ($args['limit'] ?? 5)));

        $result = app(ProductCatalogMatcherService::class)->matchWithLlm(
            query: $query,
            size: $size !== '' ? $size : null,
            limit: $limit,
        );

        $items = $result['items']->map(static function (Product $p): array {
            return [
                'id'            => (int) $p->id,
                'name'          => (string) $p->name,
                'sku'           => $p->sku,
                'price'         => (float) $p->price,
                'unit'          => (string) ($p->unit ?? 'cái'),
                'min_order_qty' => (int) $p->min_order_qty,
                'has_variants'  => (bool) $p->has_variants,
                'price_tiers'   => ($p->relationLoaded('priceTiers') ? $p->priceTiers : collect())
                    ->map(static fn ($t): array => [
                        'min_qty' => (int) $t->min_qty,
                        'max_qty' => $t->max_qty !== null ? (int) $t->max_qty : null,
                        'price'   => (float) $t->price,
                    ])->values()->all(),
                'variants'      => ($p->relationLoaded('variants') ? $p->variants : collect())
                    ->map(static fn ($v): array => [
                        'id'            => (int) $v->id,
                        'name'          => (string) $v->name,
                        'sku'           => $v->sku,
                        'price'         => (float) $v->price,
                        'unit'          => (string) ($v->unit ?: ($p->unit ?: 'cái')),
                        'min_order_qty' => (int) $v->min_order_qty,
                    ])->values()->all(),
            ];
        })->values()->all();

        return (string) json_encode([
            'ok'                 => $result['ok'],
            'source'             => $result['source'],
            'confidence'         => $result['confidence'],
            'reason'             => $result['reason'],
            'matched_product_id' => $result['matched_product_id'],
            'count'              => count($items),
            'items'              => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
