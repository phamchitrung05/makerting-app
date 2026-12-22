<?php

namespace Modules\Order\Services;

use Modules\Customer\Models\Customer;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tra cứu dữ liệu KPI, Khách hàng và Sản phẩm/SKU cho Order.
 * =====================================================================
 *
 * Tách riêng các truy vấn đọc phục vụ màn hình danh sách (`statusCounts`)
 * và form tạo/sửa đơn hàng (`lookupCustomers`, `lookupProducts`) khỏi
 * `OrderService` để đảm bảo mỗi service giữ đúng 1 trách nhiệm và < 450 dòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - statusCounts(): thống kê số đơn theo trạng thái và tổng doanh thu hợp lệ.
 * - lookupCustomers(?string $search, int $limit, array $ids): tra cứu nhanh khách hàng CRM.
 * - lookupProducts(?string $search, int $limit, array $ids): tra cứu sản phẩm + tồn kho SKU.
 * - mapProductLookupRow(Product $product): chuẩn hóa payload sản phẩm + danh sách `sku_options`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số tìm kiếm, giới hạn dòng hoặc danh sách ID cần hydrate.
 * - OUTPUT: Mảng KPI hoặc mảng tùy chọn Khách hàng / Sản phẩm chuẩn cho Frontend.
 * =====================================================================
 */
class OrderLookupService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI số lượng đơn theo trạng thái và doanh thu hợp lệ.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array{all: int, pending: int, processing: int, completed: int, cancelled: int, total_revenue: float}.
     * SIDE EFFECT: Chỉ đọc bảng `orders` (bỏ qua đơn `cancelled` khỏi doanh thu).
     * EXCEPTION/TRANSACTION: Không mở transaction.
     * =====================================================================
     */
    public function statusCounts(): array
    {
        $row = Order::query()
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [OrderStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as processing_count', [OrderStatus::Processing->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed_count', [OrderStatus::Completed->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_count', [OrderStatus::Cancelled->value])
            ->selectRaw(
                'SUM(CASE WHEN is_urgent = 1 AND status NOT IN (?, ?) THEN 1 ELSE 0 END) as urgent_count',
                [OrderStatus::Completed->value, OrderStatus::Cancelled->value],
            )
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN total_amount ELSE 0 END), 0) as total_revenue', [OrderStatus::Cancelled->value])
            ->first();

        return [
            'all'           => (int) ($row->total_all ?? 0),
            'pending'       => (int) ($row->pending_count ?? 0),
            'processing'    => (int) ($row->processing_count ?? 0),
            'completed'     => (int) ($row->completed_count ?? 0),
            'cancelled'     => (int) ($row->cancelled_count ?? 0),
            'urgent'        => (int) ($row->urgent_count ?? 0),
            'total_revenue' => (float) ($row->total_revenue ?? 0),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh khách hàng CRM để điền thông tin người đặt/giao hàng.
     * =====================================================================
     *
     * INPUT:
     * - $search (?string): từ khóa tên/SĐT/địa chỉ.
     * - $limit (int): số bản ghi tối đa (kẹp trong 1..30).
     * - $ids (array<int, int>): danh sách ID cụ thể khi hydrate đơn đang sửa.
     *
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Chỉ đọc bảng `customers` (trả mảng rỗng nếu module Customer tắt).
     * EXCEPTION/TRANSACTION: Không mở transaction.
     *
     * @param  array<int, int>  $ids
     * =====================================================================
     */
    public function lookupCustomers(?string $search = null, int $limit = 15, array $ids = []): array
    {
        if (! class_exists(Customer::class)) {
            return [];
        }

        $safeLimit = min(max($limit, 1), 30);
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        $query = Customer::query();
        if ($cleanIds !== []) {
            $query->whereIn('id', $cleanIds);
        } else {
            $query->search($search)
                ->orderByDesc('id')
                ->limit($safeLimit);
        }

        return $query
            ->get(['id', 'name', 'phone', 'address', 'note', 'is_active', 'last_order'])
            ->map(static fn (Customer $c): array => [
                'id'         => (int) $c->id,
                'name'       => $c->name,
                'phone'      => $c->phone,
                'address'    => $c->address,
                'note'       => $c->note,
                'is_active'  => (bool) $c->is_active,
                'last_order' => $c->last_order?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh sản phẩm + biến thể kèm tồn kho (`stock_qty`) cho form Order.
     * =====================================================================
     *
     * INPUT:
     * - $search (?string): từ khóa tên sản phẩm hoặc mã SKU.
     * - $limit (int): giới hạn dòng (1..30).
     * - $ids (array<int, int>): danh sách ID sản phẩm cần nạp lại (không lọc `Inactive`).
     *
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Eager-load `variants` đang hoạt động của từng sản phẩm.
     * EXCEPTION/TRANSACTION: Không mở transaction.
     *
     * @param  array<int, int>  $ids
     * =====================================================================
     */
    public function lookupProducts(?string $search = null, int $limit = 15, array $ids = []): array
    {
        if (! class_exists(Product::class)) {
            return [];
        }

        $safeLimit = min(max($limit, 1), 30);
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        $query = Product::query()
            ->with([
                'priceTiers',
                'variants' => static fn ($q) => $q->where('is_active', true)->with('priceTiers')->orderBy('sort_order'),
                'categories:id,name',
            ]);

        if ($cleanIds !== []) {
            $query->whereIn('id', $cleanIds);
        } else {
            $query->where('status', '!=', ProductStatus::Inactive->value)
                ->search($search)
                ->orderByDesc('is_featured')
                ->orderByDesc('id')
                ->limit($safeLimit);
        }

        return $query->get()
            ->map(fn (Product $product): array => $this->mapProductLookupRow($product))
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa 1 bản ghi `Product` thành payload dropdown + `sku_options`.
     * =====================================================================
     *
     * INPUT: Product $product (đã eager-load `variants`).
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * EXCEPTION/TRANSACTION: Không có.
     * =====================================================================
     */
    private function mapProductLookupRow(Product $product): array
    {
        $unit = (string) ($product->unit ?: 'cái');
        $productStockQty = $product->stock_qty !== null ? (int) $product->stock_qty : null;
        $productPriceTiers = ($product->relationLoaded('priceTiers') ? $product->priceTiers : collect())
            ->map(static fn ($t): array => [
                'id'      => (int) $t->id,
                'min_qty' => (int) $t->min_qty,
                'max_qty' => $t->max_qty !== null ? (int) $t->max_qty : null,
                'price'   => (float) $t->price,
                'note'    => $t->note,
            ])->values()->all();

        $variantItems = $product->variants->map(static fn ($v): array => [
            'id'          => (int) $v->id,
            'name'        => $v->name,
            'sku'         => $v->sku,
            'price'       => (float) $v->price,
            'unit'        => (string) ($v->unit ?: $unit),
            'stock_qty'   => $v->stock_qty !== null ? (int) $v->stock_qty : null,
            'is_default'  => (bool) $v->is_default,
            'price_tiers' => ($v->relationLoaded('priceTiers') ? $v->priceTiers : collect())
                ->map(static fn ($t): array => [
                    'id'      => (int) $t->id,
                    'min_qty' => (int) $t->min_qty,
                    'max_qty' => $t->max_qty !== null ? (int) $t->max_qty : null,
                    'price'   => (float) $t->price,
                    'note'    => $t->note,
                ])->values()->all(),
        ])->values()->all();

        $skuOptions = [];
        if ($product->sku !== null && trim((string) $product->sku) !== '') {
            $defaultSku = trim((string) $product->sku);
            $skuOptions[] = [
                'key'             => 'default:' . $product->id,
                'sku'             => $defaultSku,
                'variant_id'      => null,
                'variant_name'    => null,
                'name'            => 'Mặc định',
                'label'           => $defaultSku . ' (Mặc định)',
                'price'           => (float) $product->price,
                'price_tiers'     => $productPriceTiers,
                'unit'            => $unit,
                'stock_qty'       => $productStockQty,
                'is_out_of_stock' => $productStockQty !== null && $productStockQty <= 0,
                'is_default'      => $variantItems === [],
            ];
        }

        foreach ($variantItems as $variant) {
            if (empty($variant['sku'])) {
                continue;
            }

            $vStockQty = $variant['stock_qty'];
            $skuOptions[] = [
                'key'             => 'variant:' . $variant['id'],
                'sku'             => (string) $variant['sku'],
                'variant_id'      => (int) $variant['id'],
                'variant_name'    => (string) $variant['name'],
                'name'            => (string) $variant['name'],
                'label'           => $variant['sku'] . ' — ' . $variant['name'],
                'price'           => (float) $variant['price'],
                'price_tiers'     => $variant['price_tiers'],
                'unit'            => (string) ($variant['unit'] ?: $unit),
                'stock_qty'       => $vStockQty,
                'is_out_of_stock' => $vStockQty !== null && $vStockQty <= 0,
                'is_default'      => (bool) $variant['is_default'],
            ];
        }

        $categories = $product->relationLoaded('categories')
            ? $product->categories->map(static fn ($c): array => [
                'id'   => (int) $c->id,
                'name' => (string) $c->name,
            ])->values()->all()
            : [];

        return [
            'id'           => (int) $product->id,
            'name'         => $product->name,
            'sku'          => $product->sku,
            'price'        => (float) $product->price,
            'price_tiers'  => $productPriceTiers,
            'unit'         => $unit,
            'stock_qty'    => $productStockQty,
            'status'       => $product->status,
            'has_variants' => (bool) $product->has_variants,
            'category_ids' => array_map(static fn (array $c): int => (int) $c['id'], $categories),
            'categories'   => $categories,
            'variants'     => $variantItems,
            'sku_options'  => $skuOptions,
        ];
    }
}
