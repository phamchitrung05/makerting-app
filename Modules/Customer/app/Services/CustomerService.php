<?php

namespace Modules\Customer\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Customer\Contracts\CustomerInboxLinkContract;
use Modules\Customer\Contracts\CustomerOrderSummaryContract;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý nghiệp vụ CRUD cho module Customer.
 * =====================================================================
 *
 * Bao gồm tính toán thống kê KPI `is_active` và xử lý transaction tạo mới,
 * cập nhật, xóa bản ghi trên bảng `customers` (8 cột chuẩn hóa).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - statusCounts(): thống kê tổng số, đang hoạt động và ngưng hoạt động.
 * - create(array $data): tạo mới khách hàng trong transaction.
 * - update(Customer $customer, array $data): cập nhật thông tin khách hàng.
 * - delete(Customer $customer): xóa vĩnh viễn khách hàng khỏi bảng `customers`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng dữ liệu đã qua FormRequest validation hoặc Model `Customer`.
 * - OUTPUT: Instance `Customer` đã đồng bộ hoặc mảng thống kê KPI.
 * =====================================================================
 */
class CustomerService
{
    public function __construct(
        private readonly CustomerDeletionRegistry $deletionRegistry,
    ) {}
    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê nhanh số lượng khách hàng theo trạng thái hoạt động.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: array{all: int, active: int, inactive: int}.
     * SIDE EFFECT: chỉ đọc tổng hợp 1 query trên bảng `customers`.
     * =====================================================================
     */
    public function statusCounts(): array
    {
        $row = Customer::query()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count')
            ->first();

        $total = (int) ($row?->total_count ?? 0);
        $active = (int) ($row?->active_count ?? 0);

        return [
            'all'      => $total,
            'active'   => $active,
            'inactive' => max(0, $total - $active),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới một bản ghi khách hàng trong transaction.
     * =====================================================================
     *
     * INPUT:
     * - $data: Dữ liệu đã validate từ `StoreCustomerRequest`.
     *
     * OUTPUT:
     * - Customer: bản ghi mới vừa lưu kèm giá trị mặc định DB (`created_at`).
     *
     * SIDE EFFECT:
     * - Ghi bản ghi mới vào bảng `customers`.
     * =====================================================================
     */
    public function create(array $data): Customer
    {
        return DB::transaction(function () use ($data): Customer {
            $attributes = $this->prepareAttributes($data, true);
            $customer = Customer::query()->create($attributes);

            if (! empty($data['avatar_media_id'])) {
                $customer->attachMedia((int) $data['avatar_media_id'], 'avatar');
            }

            return $customer->fresh(['avatarUsage.mediaAsset.media']);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật thông tin khách hàng hiện có.
     * =====================================================================
     *
     * INPUT:
     * - $customer: Model khách hàng cần cập nhật.
     * - $data: Mảng dữ liệu hợp lệ từ `UpdateCustomerRequest`.
     *
     * OUTPUT:
     * - Customer: bản ghi mới nhất sau cập nhật.
     *
     * SIDE EFFECT:
     * - Cập nhật dòng tương ứng trong bảng `customers`.
     * =====================================================================
     */
    public function update(Customer $customer, array $data): Customer
    {
        return DB::transaction(function () use ($customer, $data): Customer {
            $attributes = $this->prepareAttributes($data, false);
            if ($attributes !== []) {
                $customer->update($attributes);
            }

            if (array_key_exists('avatar_media_id', $data)) {
                if (! empty($data['avatar_media_id'])) {
                    $customer->attachMedia((int) $data['avatar_media_id'], 'avatar');
                } else {
                    $customer->detachAllMedia('avatar');
                }
            }

            return $customer->fresh(['avatarUsage.mediaAsset.media']);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bản ghi khách hàng khỏi hệ thống.
     * =====================================================================
     *
     * INPUT: $customer (Model `Customer`).
     * OUTPUT: void.
     * SIDE EFFECT: DELETE khỏi bảng `customers`.
     * =====================================================================
     */
    public function delete(Customer $customer, ?int $userId = null): void
    {
        $orderSummary = app()->bound(CustomerOrderSummaryContract::class)
            ? app(CustomerOrderSummaryContract::class)
            : null;
        $inboxLinks = app()->bound(CustomerInboxLinkContract::class)
            ? app(CustomerInboxLinkContract::class)
            : null;

        DB::transaction(function () use ($customer, $userId, $orderSummary, $inboxLinks): void {
            $customerId = (int) $customer->id;

            if ($orderSummary !== null && $orderSummary->hasActiveOrders($customerId)) {
                throw ValidationException::withMessages([
                    'customer' => ['Không thể xóa khách hàng đang có đơn hàng hoạt động (chưa hủy hoặc chưa hoàn thành/đã giao).'],
                ]);
            }

            if ($inboxLinks !== null && $inboxLinks->hasLinkedChats($customerId)) {
                throw ValidationException::withMessages([
                    'customer' => ['Không thể xóa khách hàng đang liên kết với box chat. Vui lòng gỡ liên kết trước.'],
                ]);
            }

            $orderIds = $orderSummary?->orderIdsForCustomer($customerId) ?? [];
            $this->deletionRegistry->purgeRelated($customerId, $orderIds);
            $orderSummary?->purgeOrdersForCustomer($customerId, $userId);

            $customer->detachAllMedia('avatar');
            $customer->delete();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa dữ liệu đầu vào trước khi ghi xuống bảng `customers`.
     * =====================================================================
     *
     * INPUT:
     * - $data: Mảng dữ liệu đầu vào.
     * - $isCreate: Cờ phân biệt tạo mới (gán mặc định `phone = ''`, `is_active = true`).
     *
     * OUTPUT:
     * - array<string, mixed>: mảng thuộc tính đã chuẩn hóa theo schema 8 cột.
     * =====================================================================
     */
    private function prepareAttributes(array $data, bool $isCreate): array
    {
        $attributes = [];

        if ($isCreate || array_key_exists('name', $data)) {
            $attributes['name'] = trim((string) ($data['name'] ?? ''));
        }

        if ($isCreate || array_key_exists('brand_name', $data)) {
            $attributes['brand_name'] = $this->nullableTrim($data['brand_name'] ?? null);
        }

        if ($isCreate || array_key_exists('phone', $data)) {
            $attributes['phone'] = trim((string) ($data['phone'] ?? ''));
        }

        if ($isCreate || array_key_exists('address', $data)) {
            $attributes['address'] = $this->nullableTrim($data['address'] ?? null);
        }

        if ($isCreate || array_key_exists('note', $data)) {
            $attributes['note'] = $this->nullableTrim($data['note'] ?? null);
        }

        if ($isCreate || array_key_exists('is_active', $data)) {
            $attributes['is_active'] = array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : true;
        }

        if ($isCreate || array_key_exists('last_order', $data)) {
            $attributes['last_order'] = ! empty($data['last_order']) ? $data['last_order'] : null;
        }

        return $attributes;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cắt khoảng trắng hai đầu và trả về `null` nếu chuỗi rỗng.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * =====================================================================
     */
    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
