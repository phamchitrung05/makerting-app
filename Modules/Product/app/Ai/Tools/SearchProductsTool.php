<?php

namespace Modules\Product\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool AI `product.search` tìm kiếm sản phẩm để tư vấn khách hàng.
 * =====================================================================
 *
 * Cài đặt `StudioToolContract` (Tầng 0) để AI Agent Studio (ví dụ Agent tư vấn
 * bán hàng OmniInbox) tìm nhanh các sản phẩm đang mở bán theo từ khóa, danh mục,
 * kèm tóm tắt giới thiệu, giá tham khảo, đơn vị tính, MOQ và ảnh đại diện.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(): dựng `Laravel\Ai\Contracts\Tool`.
 * - executeSearch(): truy vấn `products` và trả JSON sạch cho LLM.
 * =====================================================================
 */
class SearchProductsTool implements StudioToolContract
{
    public const KEY = 'product.search';

    private const DEFAULT_LIMIT = 8;

    private const MAX_LIMIT = 20;

    /** INPUT: không. OUTPUT: string mã tool. */
    public function key(): string
    {
        return self::KEY;
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu (`product`). */
    public function module(): string
    {
        return 'product';
    }

    /** INPUT: không. OUTPUT: string nhãn hiển thị trên AI Agent Studio UI. */
    public function label(): string
    {
        return 'Tìm kiếm sản phẩm';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Tìm kiếm sản phẩm/dịch vụ đang mở bán theo từ khóa hoặc danh mục, trả về tên, mã SKU, giới thiệu ngắn, giá bán, đơn vị tính và MOQ.';
    }

    /** INPUT: không. OUTPUT: string quyền Spatie bắt buộc (`product.view`). */
    public function requiredPermission(): ?string
    {
        return 'product.view';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng `Laravel\Ai\Contracts\Tool` gắn vào ngữ cảnh Agent.
     * =====================================================================
     * INPUT: AgentExecutionContextContract $context.
     * OUTPUT: Tool.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;
        $maxLimit = self::MAX_LIMIT;

        return new class($owner, $maxLimit) implements Tool
        {
            public function __construct(
                protected SearchProductsTool $owner,
                protected int $maxLimit,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeSearch($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'keyword' => $schema->string()
                        ->description('Từ khóa tìm theo tên sản phẩm, mã SKU hoặc mô tả (để trống nếu muốn xem sản phẩm nổi bật/mới nhất).'),
                    'category_id' => $schema->integer()
                        ->description('ID danh mục sản phẩm (tùy chọn).'),
                    'featured_only' => $schema->boolean()
                        ->description('Đặt true để chỉ lọc sản phẩm nổi bật.'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max($this->maxLimit)
                        ->description('Số lượng sản phẩm tối đa trả về (mặc định 8, tối đa 20).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn sản phẩm đang mở bán và chuẩn hóa JSON trả LLM.
     * =====================================================================
     * INPUT: array<string, mixed> $args.
     * OUTPUT: string JSON `{ ok, count, items }`.
     * SIDE EFFECT: chỉ đọc DB (`products`, `categories`, `slugs`, media slots).
     * =====================================================================
     */
    public function executeSearch(array $args): string
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));
        $categoryId = isset($args['category_id']) ? (int) $args['category_id'] : null;
        $featuredOnly = (bool) ($args['featured_only'] ?? false);
        $limit = max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));

        $query = Product::query()
            ->with(['slug', 'categories', 'variants' => fn ($q) => $q->active(), 'thumbnailUsage.mediaAsset.media'])
            ->where('status', ProductStatus::Active->value)
            ->when($keyword !== '', fn (Builder $q) => $q->search($keyword))
            ->when($categoryId !== null && $categoryId > 0, fn (Builder $q) => $q->category($categoryId))
            ->when($featuredOnly, fn (Builder $q) => $q->featured(true));

        $items = $query
            ->orderByDesc('is_featured')
            ->orderBy('sort_order')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(static function (Product $product): array {
                return [
                    'product_id'        => (int) $product->id,
                    'name'              => $product->name,
                    'sku'               => $product->sku,
                    'slug'              => $product->slug?->slug,
                    'short_description' => $product->short_description,
                    'price'             => (float) $product->price,
                    'compare_at_price'  => $product->compare_at_price !== null ? (float) $product->compare_at_price : null,
                    'unit'              => $product->unit,
                    'min_order_qty'     => (int) $product->min_order_qty,
                    'has_variants'      => (bool) $product->has_variants,
                    'variants'          => $product->variants->map(static fn ($v): array => [
                        'id'    => (int) $v->id,
                        'name'  => $v->name,
                        'sku'   => $v->sku,
                        'price' => (float) $v->price,
                    ])->values()->all(),
                    'is_featured'       => (bool) $product->is_featured,
                    'categories'        => $product->categories->pluck('name')->values()->all(),
                    'thumbnail_url'     => $product->thumbnailUrl('thumb') ?? $product->thumbnailUrl(),
                ];
            })
            ->values()
            ->all();

        return json_encode([
            'ok'    => true,
            'count' => count($items),
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
