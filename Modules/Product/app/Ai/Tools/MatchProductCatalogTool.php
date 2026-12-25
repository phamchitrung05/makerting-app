<?php

namespace Modules\Product\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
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
 */
class MatchProductCatalogTool implements HasToolMetadataContract, StudioToolContract
{
    public const KEY = 'product.match_catalog';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'product';
    }

    public function label(): string
    {
        return 'Khớp & Chọn Sản phẩm Thông minh';
    }

    public function description(): string
    {
        return 'Khớp mô tả tự nhiên của khách/chủ shop (kể cả cách gọi đời thường như "ly thông dụng") với đúng `product_id` đang bán trong danh mục, kèm độ tin cậy (`high` | `medium` | `low`).';
    }

    public function requiredPermission(): ?string
    {
        return 'product.view';
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $tool = $this;

        return new class($tool, $context) implements Tool
        {
            public function __construct(
                private readonly MatchProductCatalogTool $owner,
                private readonly AgentExecutionContextContract $context,
            ) {}

            public function name(): string
            {
                return $this->owner->key();
            }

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
                return [
                    'query' => $schema->string()
                        ->description('Mô tả sản phẩm cần khớp (vd "Ly nhựa 500ml loại thông dụng").')
                        ->required(),
                    'size' => $schema->string()
                        ->description('Kích thước hoặc dung tích bổ sung nếu tách riêng (vd "500ml", "4x6cm").'),
                    'limit' => $schema->integer()
                        ->description('Số ứng viên tối đa trả về (mặc định 5).'),
                ];
            }
        };
    }

    /**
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
