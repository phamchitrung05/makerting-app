<?php

namespace Modules\Inventory\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\InventoryMovementType;
use Modules\Inventory\Enums\InventoryStockStatus;
use Modules\Inventory\Http\Resources\InventoryItemResource;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryMovement;
use Modules\Inventory\Models\OrderInventoryReservation;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tra cứu danh sách tồn kho theo SKU / Sản phẩm,
 * KPI tổng hợp và lịch sử sổ cái (`Inventory`).
 * =====================================================================
 */
class InventoryLookupService
{
    private const SORTABLE_COLUMNS = [
        'id',
        'product_name',
        'sku',
        'on_hand_qty',
        'reserved_qty',
        'available_qty',
        'low_stock_threshold',
        'updated_at',
    ];

    private const PRODUCT_SORTABLE_COLUMNS = [
        'product_id',
        'product_name',
        'sku_count',
        'on_hand_qty',
        'reserved_qty',
        'available_qty',
        'updated_at',
    ];

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return [
            'statuses'       => InventoryStockStatus::options(),
            'movement_types' => InventoryMovementType::options(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $pagination
     */
    public function paginate(array $filters, array $pagination): LengthAwarePaginator
    {
        $perPage = min(max((int) ($pagination['per_page'] ?? config('inventory.per_page', 15)), 1), 100);
        $page = max((int) ($pagination['page'] ?? 1), 1);
        $requestedSort = (string) ($pagination['sort_by'] ?? 'id');
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'id';
        $sortDir = ! empty($pagination['sort_desc']) ? 'desc' : 'asc';

        $productId = isset($filters['product_id']) && $filters['product_id'] !== ''
            ? (int) $filters['product_id']
            : null;

        return InventoryItem::query()
            ->search(isset($filters['search']) ? (string) $filters['search'] : null)
            ->stockStatusFilter(isset($filters['status']) ? (string) $filters['status'] : null)
            ->when($productId !== null, static fn ($q) => $q->where('product_id', $productId))
            ->orderBy($sortColumn, $sortDir)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Phân trang tồn kho gộp theo từng `Product` (1 dòng / sản phẩm).
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $pagination
     */
    public function paginateProducts(array $filters, array $pagination): LengthAwarePaginator
    {
        $perPage = min(max((int) ($pagination['per_page'] ?? config('inventory.per_page', 15)), 1), 100);
        $page = max((int) ($pagination['page'] ?? 1), 1);
        $requestedSort = (string) ($pagination['sort_by'] ?? 'product_id');
        $sortColumn = in_array($requestedSort, self::PRODUCT_SORTABLE_COLUMNS, true) ? $requestedSort : 'product_id';
        $sortDir = ! empty($pagination['sort_desc']) ? 'desc' : 'asc';
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));
        $categoryId = isset($filters['category_id']) && is_numeric($filters['category_id'])
            ? (int) $filters['category_id']
            : null;
        $updatedFrom = isset($filters['updated_from']) ? trim((string) $filters['updated_from']) : '';
        $updatedTo = isset($filters['updated_to']) ? trim((string) $filters['updated_to']) : '';

        $query = InventoryItem::query()
            ->when($search !== '', static function ($q) use ($search): void {
                $matchingProductIds = InventoryItem::query()
                    ->search($search)
                    ->select('product_id');

                $q->whereIn('product_id', $matchingProductIds);
            })
            ->when($categoryId !== null && $categoryId > 0 && class_exists(Product::class), static function ($q) use ($categoryId): void {
                $matchingProductIds = Product::query()
                    ->category($categoryId)
                    ->select('id');

                $q->whereIn('product_id', $matchingProductIds);
            })
            ->select('product_id')
            ->selectRaw('MIN(product_name) as product_name')
            ->selectRaw('MIN(unit) as unit')
            ->selectRaw('COUNT(*) as sku_count')
            ->selectRaw('COALESCE(SUM(on_hand_qty), 0) as on_hand_qty')
            ->selectRaw('COALESCE(SUM(reserved_qty), 0) as reserved_qty')
            ->selectRaw('COALESCE(SUM(available_qty), 0) as available_qty')
            ->selectRaw('SUM(CASE WHEN available_qty <= 0 THEN 1 ELSE 0 END) as out_of_stock_skus')
            ->selectRaw('SUM(CASE WHEN available_qty > 0 AND available_qty <= low_stock_threshold THEN 1 ELSE 0 END) as low_stock_skus')
            ->selectRaw('SUM(CASE WHEN available_qty > low_stock_threshold THEN 1 ELSE 0 END) as in_stock_skus')
            ->selectRaw('MAX(updated_at) as updated_at')
            ->groupBy('product_id');

        if ($statusFilter === InventoryStockStatus::OutOfStock->value) {
            $query->havingRaw('COALESCE(SUM(available_qty), 0) <= 0');
        } elseif ($statusFilter === InventoryStockStatus::LowStock->value) {
            $query->havingRaw('COALESCE(SUM(available_qty), 0) > 0 AND SUM(CASE WHEN available_qty <= low_stock_threshold THEN 1 ELSE 0 END) > 0');
        } elseif ($statusFilter === InventoryStockStatus::InStock->value) {
            $query->havingRaw('COALESCE(SUM(available_qty), 0) > 0 AND SUM(CASE WHEN available_qty <= low_stock_threshold THEN 1 ELSE 0 END) = 0');
        }

        if ($updatedFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $updatedFrom) === 1) {
            $query->havingRaw('MAX(updated_at) >= ?', [Carbon::parse($updatedFrom)->startOfDay()->toDateTimeString()]);
        }
        if ($updatedTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $updatedTo) === 1) {
            $query->havingRaw('MAX(updated_at) <= ?', [Carbon::parse($updatedTo)->endOfDay()->toDateTimeString()]);
        }

        $paginator = $query
            ->orderBy($sortColumn, $sortDir)
            ->paginate($perPage, ['*'], 'page', $page);

        $productIds = collect($paginator->items())
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $productsById = $productIds !== [] && class_exists(Product::class)
            ? Product::with(['thumbnailUsage.mediaAsset.media', 'categories:id,name'])
                ->whereIn('id', $productIds)
                ->get()
                ->keyBy('id')
            : collect();

        $mapped = collect($paginator->items())->map(function ($row) use ($productsById): array {
            $productId = (int) $row->product_id;
            /** @var Product|null $product */
            $product = $productsById->get($productId);

            $availableQty = (int) $row->available_qty;
            $lowSkus = (int) $row->low_stock_skus;
            $outSkus = (int) $row->out_of_stock_skus;

            $aggStatus = $this->resolveProductStockStatus($availableQty, $lowSkus, $outSkus);
            $productMeta = $this->formatProductMeta($product, $productId, (string) $row->product_name, (string) ($row->unit ?: 'cái'));

            return [
                ...$productMeta,
                'sku_count'         => (int) $row->sku_count,
                'on_hand_qty'       => (int) $row->on_hand_qty,
                'reserved_qty'      => (int) $row->reserved_qty,
                'available_qty'     => $availableQty,
                'in_stock_skus'     => (int) $row->in_stock_skus,
                'low_stock_skus'    => $lowSkus,
                'out_of_stock_skus' => $outSkus,
                'status'            => $aggStatus->value,
                'status_label'      => $aggStatus->label(),
                'status_color'      => $aggStatus->color(),
                'updated_at'        => $row->updated_at ? Carbon::parse((string) $row->updated_at)->toIso8601String() : null,
            ];
        })->values();

        $paginator->setCollection($mapped);

        return $paginator;
    }

    /**
     * Lấy chi tiết sản phẩm kèm toàn bộ SKU trong kho cho Dialog Tồn kho SKU.
     *
     * @return array<string, mixed>
     */
    public function productDetail(Product $product, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $product->loadMissing(['thumbnailUsage.mediaAsset.media', 'categories:id,name', 'variants']);

        $items = InventoryItem::query()
            ->where('product_id', $product->id)
            ->orderByRaw('CASE WHEN product_variant_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->get();

        $variantPrices = $product->variants->pluck('price', 'id');

        $movementStats = collect();
        if ($items->isNotEmpty()) {
            $itemIds = $items->pluck('id')->all();
            $movementQuery = InventoryMovement::query()
                ->whereIn('inventory_item_id', $itemIds)
                ->select('inventory_item_id')
                ->selectRaw('COALESCE(SUM(CASE WHEN qty_delta > 0 THEN qty_delta ELSE 0 END), 0) as period_in_qty')
                ->selectRaw('COALESCE(SUM(CASE WHEN qty_delta < 0 THEN ABS(qty_delta) ELSE 0 END), 0) as period_out_qty')
                ->groupBy('inventory_item_id');

            $this->applyDateRange($movementQuery, 'created_at', $dateFrom, $dateTo);
            $movementStats = $movementQuery->get()->keyBy('inventory_item_id');
        }

        $skus = $items->map(function (InventoryItem $item) use ($product, $variantPrices, $movementStats): array {
            $base = (new InventoryItemResource($item))->resolve();
            $sellingPrice = $item->product_variant_id && $variantPrices->has($item->product_variant_id)
                ? (float) $variantPrices->get($item->product_variant_id)
                : (float) ($product->price ?? 0);

            $stat = $movementStats->get($item->id);

            return [
                ...$base,
                'display_sku'    => $item->variant_name ?: ($item->sku ?: "SP #{$product->id}"),
                'selling_price'  => $sellingPrice,
                'period_in_qty'  => (int) ($stat->period_in_qty ?? 0),
                'period_out_qty' => (int) ($stat->period_out_qty ?? 0),
            ];
        })->values()->all();

        $totalOnHand = $items->sum('on_hand_qty');
        $totalReserved = $items->sum('reserved_qty');
        $totalAvailable = $items->sum('available_qty');
        $lowStockSkus = $items->filter(fn (InventoryItem $item): bool => $item->stockStatus() === InventoryStockStatus::LowStock)->count();
        $outOfStockSkus = $items->filter(fn (InventoryItem $item): bool => $item->stockStatus() === InventoryStockStatus::OutOfStock)->count();

        return [
            'product' => $this->formatProductMeta($product, (int) $product->id, (string) $product->name, (string) ($product->unit ?: 'cái')),
            'summary' => [
                'sku_count'         => count($skus),
                'total_on_hand'     => (int) $totalOnHand,
                'total_reserved'    => (int) $totalReserved,
                'total_available'   => (int) $totalAvailable,
                'low_stock_skus'    => $lowStockSkus,
                'out_of_stock_skus' => $outOfStockSkus,
            ],
            'skus' => $skus,
        ];
    }

    /**
     * @return array<string, int>
     */
    public function summaryCounts(?int $productId = null): array
    {
        $row = InventoryItem::query()
            ->when($productId !== null, static fn ($q) => $q->where('product_id', $productId))
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN available_qty <= 0 THEN 1 ELSE 0 END) as out_of_stock_count')
            ->selectRaw('SUM(CASE WHEN available_qty > 0 AND available_qty <= low_stock_threshold THEN 1 ELSE 0 END) as low_stock_count')
            ->selectRaw('SUM(CASE WHEN available_qty > low_stock_threshold THEN 1 ELSE 0 END) as in_stock_count')
            ->selectRaw('COALESCE(SUM(on_hand_qty), 0) as sum_on_hand')
            ->selectRaw('COALESCE(SUM(reserved_qty), 0) as sum_reserved')
            ->selectRaw('COALESCE(SUM(available_qty), 0) as sum_available')
            ->first();

        return [
            'all'             => (int) ($row->total_all ?? 0),
            'in_stock'        => (int) ($row->in_stock_count ?? 0),
            'low_stock'       => (int) ($row->low_stock_count ?? 0),
            'out_of_stock'    => (int) ($row->out_of_stock_count ?? 0),
            'total_on_hand'   => (int) ($row->sum_on_hand ?? 0),
            'total_reserved'  => (int) ($row->sum_reserved ?? 0),
            'total_available' => (int) ($row->sum_available ?? 0),
        ];
    }

    /**
     * KPI tổng hợp ở cấp Sản phẩm (cho bảng `products`).
     *
     * @return array<string, int>
     */
    public function productSummaryCounts(): array
    {
        $sub = InventoryItem::query()
            ->select('product_id')
            ->selectRaw('COALESCE(SUM(on_hand_qty), 0) as sum_on_hand')
            ->selectRaw('COALESCE(SUM(reserved_qty), 0) as sum_reserved')
            ->selectRaw('COALESCE(SUM(available_qty), 0) as sum_available')
            ->selectRaw('SUM(CASE WHEN available_qty <= low_stock_threshold THEN 1 ELSE 0 END) as issue_skus')
            ->groupBy('product_id');

        $row = DB::query()
            ->fromSub($sub, 'inv_products')
            ->selectRaw('COUNT(*) as total_products')
            ->selectRaw('SUM(CASE WHEN sum_available <= 0 THEN 1 ELSE 0 END) as out_of_stock_products')
            ->selectRaw('SUM(CASE WHEN sum_available > 0 AND issue_skus > 0 THEN 1 ELSE 0 END) as low_stock_products')
            ->selectRaw('SUM(CASE WHEN sum_available > 0 AND issue_skus = 0 THEN 1 ELSE 0 END) as in_stock_products')
            ->selectRaw('COALESCE(SUM(sum_on_hand), 0) as total_on_hand')
            ->selectRaw('COALESCE(SUM(sum_reserved), 0) as total_reserved')
            ->selectRaw('COALESCE(SUM(sum_available), 0) as total_available')
            ->first();

        return [
            'all'             => (int) ($row->total_products ?? 0),
            'in_stock'        => (int) ($row->in_stock_products ?? 0),
            'low_stock'       => (int) ($row->low_stock_products ?? 0),
            'out_of_stock'    => (int) ($row->out_of_stock_products ?? 0),
            'total_on_hand'   => (int) ($row->total_on_hand ?? 0),
            'total_reserved'  => (int) ($row->total_reserved ?? 0),
            'total_available' => (int) ($row->total_available ?? 0),
        ];
    }

    public function paginateMovements(
        InventoryItem $item,
        int $perPage = 20,
        int $page = 1,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): LengthAwarePaginator {
        $query = InventoryMovement::query()
            ->with(['creator:id,name'])
            ->where('inventory_item_id', $item->id);

        $this->applyDateRange($query, 'created_at', $dateFrom, $dateTo);

        return $query
            ->orderByDesc('id')
            ->paginate(min(max($perPage, 1), 100), ['*'], 'page', max($page, 1));
    }

    /**
     * Phân trang các đơn hàng đang giữ chỗ / được cấp hàng từ SKU này.
     */
    public function paginateReservations(InventoryItem $item, int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $paginator = OrderInventoryReservation::query()
            ->with(['order.customer:id,name,phone'])
            ->where('inventory_item_id', $item->id)
            ->where('reserved_qty', '>', 0)
            ->orderByDesc('id')
            ->paginate(min(max($perPage, 1), 100), ['*'], 'page', max($page, 1));

        $mapped = collect($paginator->items())->map(static function (OrderInventoryReservation $res) use ($item): array {
            $order = $res->order;
            $statusEnum = $order?->statusEnum();
            $orderTypeEnum = $order?->orderTypeEnum();

            return [
                'id'                   => (int) $res->id,
                'order_id'             => (int) $res->order_id,
                'order_code'           => $order?->order_code ?? "#{$res->order_id}",
                'order_type'           => $orderTypeEnum?->value,
                'order_type_label'     => $orderTypeEnum?->label(),
                'order_status'         => $statusEnum?->value,
                'order_status_label'   => $statusEnum?->label(),
                'order_status_color'   => $statusEnum?->color(),
                'customer_id'          => $order?->customer_id,
                'customer_name'        => $order?->customer?->name ?? 'Khách lẻ',
                'customer_phone'       => $order?->customer?->phone,
                'reserved_qty'         => (int) $res->reserved_qty,
                'unit'                 => (string) ($item->unit ?: 'cái'),
                'total_amount'         => (float) ($order?->total_amount ?? 0),
                'expected_delivery_at' => $order?->expected_delivery_at?->toIso8601String(),
                'created_at'           => $order?->created_at?->toIso8601String(),
                'updated_at'           => $res->updated_at?->toIso8601String(),
            ];
        })->values();

        $paginator->setCollection($mapped);

        return $paginator;
    }

    private function resolveProductStockStatus(int $availableQty, int $lowSkus, int $outSkus): InventoryStockStatus
    {
        if ($availableQty <= 0) {
            return InventoryStockStatus::OutOfStock;
        }

        if ($lowSkus > 0 || $outSkus > 0) {
            return InventoryStockStatus::LowStock;
        }

        return InventoryStockStatus::InStock;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatProductMeta(?Product $product, int $productId, string $fallbackName, string $fallbackUnit): array
    {
        $thumbAsset = $product?->thumbnailUsage?->mediaAsset;
        $thumbDto = $thumbAsset ? MediaItemDto::fromModel($thumbAsset) : null;
        $thumbnailUrl = $thumbDto ? ($thumbDto->conversions['thumb'] ?? $thumbDto->url) : null;

        $categoryNames = $product?->categories
            ? $product->categories->pluck('name')->filter()->values()->all()
            : [];

        $statusEnum = $product
            ? (ProductStatus::tryFrom((string) $product->status) ?? ProductStatus::Active)
            : ProductStatus::Active;

        return [
            'product_id'           => $productId,
            'product_name'         => $product?->name ?? $fallbackName,
            'product_sku'          => $product?->sku,
            'unit'                 => (string) ($product?->unit ?: $fallbackUnit),
            'thumbnail_url'        => $thumbnailUrl,
            'category_names'       => $categoryNames,
            'category_label'       => $categoryNames !== [] ? implode(', ', $categoryNames) : null,
            'product_status'       => $statusEnum->value,
            'product_status_label' => $statusEnum->label(),
            'product_status_color' => $statusEnum->color(),
        ];
    }

    private function applyDateRange(mixed $query, string $column, ?string $dateFrom, ?string $dateTo): void
    {
        $from = trim((string) $dateFrom);
        if ($from !== '') {
            $query->where($column, '>=', Carbon::parse($from)->startOfDay());
        }

        $to = trim((string) $dateTo);
        if ($to !== '') {
            $query->where($column, '<=', Carbon::parse($to)->endOfDay());
        }
    }
}
