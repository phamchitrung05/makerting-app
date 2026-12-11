<?php

namespace Modules\Product\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool AI `product.get_detail` đọc thông tin giới thiệu &
 * hướng dẫn tư vấn chi tiết của một sản phẩm.
 * =====================================================================
 *
 * Cấp cho AI Agent đầy đủ bài giới thiệu sản phẩm (`description`), lưu ý
 * tư vấn/báo giá (`consultation_notes`), bảng quy cách (`specifications_json`),
 * giá bán, MOQ và danh sách ảnh sản phẩm khi khách hàng hỏi sâu.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(): dựng `Laravel\Ai\Contracts\Tool`.
 * - executeGet(): tra cứu theo `product_id`, `sku` hoặc `slug`.
 * =====================================================================
 */
class GetProductDetailTool implements StudioToolContract
{
    public const KEY = 'product.get_detail';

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
        return 'Xem chi tiết & giới thiệu sản phẩm';
    }

    /** INPUT: không. OUTPUT: string mô tả chức năng cho Admin & LLM. */
    public function description(): string
    {
        return 'Lấy thông tin giới thiệu chi tiết, thông số quy cách, lưu ý tư vấn báo giá và hình ảnh của 1 sản phẩm theo ID, mã SKU hoặc slug.';
    }

    /** INPUT: không. OUTPUT: string quyền Spatie bắt buộc (`product.view`). */
    public function requiredPermission(): ?string
    {
        return 'product.view';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng `Laravel\Ai\Contracts\Tool` đọc chi tiết sản phẩm.
     * =====================================================================
     * INPUT: AgentExecutionContextContract $context.
     * OUTPUT: Tool.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner) implements Tool
        {
            public function __construct(
                protected GetProductDetailTool $owner,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeGet($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'product_id' => $schema->integer()
                        ->description('ID sản phẩm cần xem chi tiết.'),
                    'sku' => $schema->string()
                        ->description('Mã SKU sản phẩm (dùng khi không có product_id).'),
                    'slug' => $schema->string()
                        ->description('Slug URL sản phẩm (dùng khi không có product_id và sku).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy xuất thông tin chi tiết & bài giới thiệu sản phẩm.
     * =====================================================================
     * INPUT: array<string, mixed> $args (`product_id`, `sku`, `slug`).
     * OUTPUT: string JSON `{ ok, product }` hoặc thông báo lỗi.
     * SIDE EFFECT: chỉ đọc DB (`products` + quan hệ).
     * =====================================================================
     */
    public function executeGet(array $args): string
    {
        $productId = isset($args['product_id']) ? (int) $args['product_id'] : 0;
        $sku = trim((string) ($args['sku'] ?? ''));
        $slug = trim((string) ($args['slug'] ?? ''));

        if ($productId <= 0 && $sku === '' && $slug === '') {
            return $this->encodeJson([
                'ok'    => false,
                'error' => 'Cần truyền ít nhất 1 tham số: product_id, sku hoặc slug.',
            ]);
        }

        $query = Product::query()
            ->with(['slug', 'categories', 'tags', 'variants' => fn ($q) => $q->active(), 'thumbnailUsage.mediaAsset.media', 'galleryUsages.mediaAsset.media'])
            ->where('status', ProductStatus::Active->value);

        if ($productId > 0) {
            $query->whereKey($productId);
        } elseif ($sku !== '') {
            $query->where('sku', $sku);
        } else {
            $query->whereHas('slug', static fn ($q) => $q->where('slug', $slug)->where('is_primary', true));
        }

        $product = $query->first();
        if (! $product instanceof Product) {
            return $this->encodeJson([
                'ok'    => false,
                'error' => 'Không tìm thấy sản phẩm đang mở bán tương ứng.',
            ]);
        }

        return $this->encodeJson([
            'ok'      => true,
            'product' => [
                'id'                 => (int) $product->id,
                'name'               => $product->name,
                'sku'                => $product->sku,
                'slug'               => $product->slug?->slug,
                'short_description'  => $product->short_description,
                'description'        => $product->description,
                'consultation_notes' => $product->consultation_notes,
                'specifications'     => $product->specifications_json ?? [],
                'price'              => (float) $product->price,
                'compare_at_price'   => $product->compare_at_price !== null ? (float) $product->compare_at_price : null,
                'unit'               => $product->unit,
                'min_order_qty'      => (int) $product->min_order_qty,
                'stock_qty'          => $product->stock_qty,
                'has_variants'       => (bool) $product->has_variants,
                'variants'           => $product->variants->map(static fn ($v): array => [
                    'id'               => (int) $v->id,
                    'name'             => $v->name,
                    'sku'              => $v->sku,
                    'price'            => (float) $v->price,
                    'compare_at_price' => $v->compare_at_price !== null ? (float) $v->compare_at_price : null,
                    'min_order_qty'    => (int) $v->min_order_qty,
                    'stock_qty'        => $v->stock_qty,
                    'is_default'       => (bool) $v->is_default,
                ])->values()->all(),
                'categories'         => $product->categories->pluck('name')->values()->all(),
                'tags'               => $product->tags->pluck('name')->values()->all(),
                'thumbnail_url'      => $product->thumbnailUrl(),
                'gallery_urls'       => $product->galleryUrls(),
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Mã hóa payload JSON UTF-8 an toàn cho LLM.
     * INPUT: array<string, mixed> $payload. OUTPUT: string JSON.
     */
    private function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
