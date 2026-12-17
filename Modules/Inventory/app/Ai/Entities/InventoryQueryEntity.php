<?php

namespace Modules\Inventory\Ai\Entities;

use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Inventory\Models\InventoryItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu `inventory` cho Tool `studio.query_data`.
 * =====================================================================
 */
class InventoryQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'inventory';

    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    public function module(): string
    {
        return 'inventory';
    }

    public function label(): string
    {
        return 'Tồn kho xưởng (Inventory)';
    }

    public function description(): string
    {
        return 'Tra cứu tồn thực tế (on_hand_qty), đang giữ chỗ đơn hàng (reserved_qty), khả dụng bán (available_qty) và cảnh báo hết hàng theo SKU.';
    }

    public function requiredPermission(): ?string
    {
        return 'inventory.view';
    }

    /**
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                  => 'ID dòng tồn kho',
            'product_id'          => 'ID sản phẩm',
            'product_variant_id'  => 'ID biến thể',
            'sku'                 => 'Mã SKU',
            'product_name'        => 'Tên sản phẩm',
            'variant_name'        => 'Tên biến thể',
            'unit'                => 'Đơn vị tính',
            'on_hand_qty'         => 'Số lượng thực tế trong kho',
            'reserved_qty'        => 'Số lượng đang giữ chỗ cho đơn hàng',
            'available_qty'       => 'Số lượng khả dụng có thể bán',
            'low_stock_threshold' => 'Ngưỡng cảnh báo sắp hết hàng',
            'status'              => 'Trạng thái: in_stock, low_stock, out_of_stock',
            'status_label'        => 'Nhãn trạng thái tiếng Việt',
            'updated_at'          => 'Cập nhật gần nhất',
        ];
    }

    /**
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'sku',
            'product_name',
            'variant_name',
            'unit',
            'on_hand_qty',
            'reserved_qty',
            'available_qty',
            'status_label',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'status'     => 'Lọc trạng thái: in_stock, low_stock, out_of_stock',
            'sku'        => 'Lọc theo mã SKU',
            'product_id' => 'Lọc theo ID sản phẩm',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'movements' => 'Kèm 10 bút toán nhập/xuất/giữ chỗ gần nhất',
        ];
    }

    /**
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return [
            'id',
            'sku',
            'on_hand_qty',
            'reserved_qty',
            'available_qty',
            'updated_at',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = InventoryItem::query();
        if (in_array('movements', $request->includes, true)) {
            $query->with(['movements' => static fn ($q) => $q->limit(10)]);
        }

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('sku', strtoupper(trim($request->code)));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $query->search($request->keyword);
            }
            if ($status = trim((string) $request->filter('status', ''))) {
                $query->stockStatusFilter($status);
            }
            if ($sku = trim((string) $request->filter('sku', ''))) {
                $query->where('sku', strtoupper($sku));
            }
            $productId = (int) $request->filter('product_id', 0);
            if ($productId > 0) {
                $query->where('product_id', $productId);
            }
        }

        if ($request->sort !== null && trim($request->sort) !== '') {
            $desc = str_starts_with($request->sort, '-');
            $query->orderBy(ltrim($request->sort, '-'), $desc ? 'desc' : 'asc');
        } else {
            $query->orderByDesc('id');
        }

        $fields = array_flip($request->fields);

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->map(function (InventoryItem $item) use ($fields, $request): array {
                $status = $item->stockStatus();
                $all = [
                    'id'                  => (int) $item->id,
                    'product_id'          => (int) $item->product_id,
                    'product_variant_id'  => $item->product_variant_id,
                    'sku'                 => $item->sku,
                    'product_name'        => $item->product_name,
                    'variant_name'        => $item->variant_name,
                    'unit'                => $item->unit,
                    'on_hand_qty'         => (int) $item->on_hand_qty,
                    'reserved_qty'        => (int) $item->reserved_qty,
                    'available_qty'       => (int) $item->available_qty,
                    'low_stock_threshold' => (int) $item->low_stock_threshold,
                    'status'              => $status->value,
                    'status_label'        => $status->label(),
                    'updated_at'          => $item->updated_at?->toIso8601String(),
                ];

                $row = array_intersect_key($all, $fields);
                if (in_array('movements', $request->includes, true) && $item->relationLoaded('movements')) {
                    $row['movements'] = $item->movements->map(static fn ($m): array => [
                        'type'            => $m->type,
                        'type_label'      => $m->typeEnum()->label(),
                        'qty_delta'       => (int) $m->qty_delta,
                        'available_after' => (int) $m->available_after,
                        'note'            => $m->note,
                        'created_at'      => $m->created_at?->toIso8601String(),
                    ])->values()->all();
                }

                return $row;
            })
            ->values()
            ->all();
    }
}
