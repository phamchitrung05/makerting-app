<?php

namespace Modules\Customer\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Customer\Enums\CustomerSource;
use Modules\Customer\Enums\CustomerStatus;
use Modules\Customer\Enums\CustomerType;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý nghiệp vụ CRM của module Customer.
 * =====================================================================
 *
 * Đóng gói logic sinh mã khách hàng duy nhất (`KH-XXXXXX`), tạo/cập nhật
 * hồ sơ khách hàng trong `DB::transaction`, đồng bộ ảnh đại diện qua
 * `HasMediaSlots`, đồng bộ danh mục/thẻ qua `HasTaxonomy` và thống kê KPI
 * theo trạng thái.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - generateUniqueCode(): sinh mã khách hàng không trùng kể cả bản ghi xóa mềm.
 * - statusCounts(): thống kê số lượng khách hàng theo từng trạng thái + tổng.
 * - create(array $data): tạo mới khách hàng kèm sync taxonomy và avatar media.
 * - update(Customer $customer, array $data): khóa dòng và cập nhật khách hàng.
 * - delete(Customer $customer): xóa mềm khách hàng.
 * - restore(Customer $customer): khôi phục khách hàng đã xóa mềm.
 * - syncTaxonomy(Customer $customer, array $data): đồng bộ category/tag.
 * - syncAvatar(Customer $customer, ?int $mediaId): đồng bộ slot `customer.avatar`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng dữ liệu đã validate từ FormRequest và model `Customer`.
 * - OUTPUT: Bản ghi `Customer` đã nạp quan hệ hoặc mảng thống kê KPI.
 * =====================================================================
 */
class CustomerService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh mã khách hàng duy nhất theo cấu hình `customer.code_prefix`.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: string mã khách hàng dạng `KH-XXXXXX` chưa tồn tại trong DB.
     * SIDE EFFECT: đọc DB kiểm tra trùng (kể cả bản ghi đã xóa mềm).
     * =====================================================================
     */
    public function generateUniqueCode(): string
    {
        $prefix = strtoupper((string) config('customer.code_prefix', 'KH'));
        $nextSeq = ((int) Customer::withTrashed()->max('id')) + 1;

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $candidate = sprintf('%s-%06d', $prefix, $nextSeq + $attempt);
            if (! Customer::withTrashed()->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }

        return sprintf('%s-%s', $prefix, strtoupper(Str::random(6)));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê số lượng khách hàng theo trạng thái vòng đời.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: array<string, int> gồm `all`, `lead`, `active`, `vip`, `inactive`, `trashed`.
     * SIDE EFFECT: truy vấn aggregate trên bảng `customers`.
     * =====================================================================
     */
    public function statusCounts(): array
    {
        $grouped = Customer::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $counts = ['all' => 0];
        foreach (CustomerStatus::values() as $status) {
            $count = (int) ($grouped[$status] ?? 0);
            $counts[$status] = $count;
            $counts['all'] += $count;
        }

        $counts['trashed'] = (int) Customer::onlyTrashed()->count();

        return $counts;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới hồ sơ khách hàng kèm đồng bộ media & taxonomy.
     * =====================================================================
     *
     * INPUT:
     * - $data: array dữ liệu đã validate từ `StoreCustomerRequest`.
     *
     * OUTPUT:
     * - Customer: bản ghi vừa tạo đã nạp đủ quan hệ hiển thị.
     *
     * SIDE EFFECT:
     * - Ghi bảng `customers`, `media_asset_usages`, `categorizables`, `taggables`.
     *
     * EXCEPTION/TRANSACTION:
     * - Bọc toàn bộ trong `DB::transaction()`.
     * =====================================================================
     */
    public function create(array $data): Customer
    {
        return DB::transaction(function () use ($data): Customer {
            $code = isset($data['code']) && trim((string) $data['code']) !== ''
                ? strtoupper(trim((string) $data['code']))
                : $this->generateUniqueCode();

            $customer = Customer::query()->create([
                'code'              => $code,
                'customer_type'     => $data['customer_type'] ?? CustomerType::Individual->value,
                'name'              => trim((string) $data['name']),
                'company_name'      => $this->nullableTrim($data['company_name'] ?? null),
                'tax_code'          => $this->nullableTrim($data['tax_code'] ?? null),
                'phone'             => $this->nullableTrim($data['phone'] ?? null),
                'email'             => $this->nullableTrim($data['email'] ?? null),
                'address'           => $this->nullableTrim($data['address'] ?? null),
                'city'              => $this->nullableTrim($data['city'] ?? null),
                'source'            => $data['source'] ?? CustomerSource::Direct->value,
                'status'            => $data['status'] ?? CustomerStatus::Lead->value,
                'gender'            => $data['gender'] ?? null,
                'birthday'          => $data['birthday'] ?? null,
                'assigned_user_id'  => $data['assigned_user_id'] ?? null,
                'channel_group_id'  => $data['channel_group_id'] ?? null,
                'avatar_media_id'   => $data['avatar_media_id'] ?? null,
                'notes'             => $this->nullableTrim($data['notes'] ?? null),
                'metadata_json'     => $data['metadata_json'] ?? null,
                'last_contacted_at' => $data['last_contacted_at'] ?? null,
            ]);

            $this->syncTaxonomy($customer, $data);

            if (! empty($data['avatar_media_id'])) {
                $this->syncAvatar($customer, (int) $data['avatar_media_id']);
            }

            return $customer->fresh([
                'assignedUser:id,name,email',
                'channelGroup:id,name,code,color',
                'avatarMedia',
                'categories',
                'tags',
            ])->loadCount('customerNotes');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật hồ sơ khách hàng với khóa ghi `lockForUpdate`.
     * =====================================================================
     *
     * INPUT:
     * - $customer: Customer cần cập nhật.
     * - $data: array dữ liệu đã validate từ `UpdateCustomerRequest`.
     *
     * OUTPUT:
     * - Customer: bản ghi sau cập nhật kèm đầy đủ quan hệ.
     *
     * SIDE EFFECT:
     * - Cập nhật `customers`, đồng bộ lại slot `customer.avatar` và taxonomy.
     *
     * EXCEPTION/TRANSACTION:
     * - Bọc toàn bộ trong `DB::transaction()` và giữ `lockForUpdate()`.
     * =====================================================================
     */
    public function update(Customer $customer, array $data): Customer
    {
        return DB::transaction(function () use ($customer, $data): Customer {
            /** @var Customer $locked */
            $locked = Customer::query()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();

            $payload = [];

            foreach (['customer_type', 'source', 'status', 'gender', 'birthday', 'assigned_user_id', 'channel_group_id', 'avatar_media_id', 'metadata_json', 'last_contacted_at'] as $field) {
                if (array_key_exists($field, $data)) {
                    $payload[$field] = $data[$field];
                }
            }

            if (array_key_exists('code', $data) && trim((string) $data['code']) !== '') {
                $payload['code'] = strtoupper(trim((string) $data['code']));
            }

            if (array_key_exists('name', $data)) {
                $payload['name'] = trim((string) $data['name']);
            }

            foreach (['company_name', 'tax_code', 'phone', 'email', 'address', 'city', 'notes'] as $textField) {
                if (array_key_exists($textField, $data)) {
                    $payload[$textField] = $this->nullableTrim($data[$textField]);
                }
            }

            if ($payload !== []) {
                $locked->update($payload);
            }

            $this->syncTaxonomy($locked, $data);

            if (array_key_exists('avatar_media_id', $data)) {
                $this->syncAvatar(
                    $locked,
                    $data['avatar_media_id'] !== null ? (int) $data['avatar_media_id'] : null,
                );
            }

            return $locked->fresh([
                'assignedUser:id,name,email',
                'channelGroup:id,name,code,color',
                'avatarMedia',
                'categories',
                'tags',
            ])->loadCount('customerNotes');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm khách hàng (giữ dữ liệu để khôi phục khi cần).
     * =====================================================================
     *
     * INPUT: Customer $customer.
     * OUTPUT: void.
     * SIDE EFFECT: cập nhật cột `deleted_at` trên bảng `customers`.
     * =====================================================================
     */
    public function delete(Customer $customer): void
    {
        DB::transaction(function () use ($customer): void {
            $customer->delete();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khôi phục khách hàng đã xóa mềm.
     * =====================================================================
     *
     * INPUT: Customer $customer (bản ghi đang trashed).
     * OUTPUT: Customer sau khi khôi phục kèm quan hệ.
     * SIDE EFFECT: đặt `deleted_at = null`.
     * =====================================================================
     */
    public function restore(Customer $customer): Customer
    {
        return DB::transaction(function () use ($customer): Customer {
            $customer->restore();

            return $customer->fresh([
                'assignedUser:id,name,email',
                'channelGroup:id,name,code,color',
                'avatarMedia',
                'categories',
                'tags',
            ])->loadCount('customerNotes');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ category và tag (kể cả tag/danh mục mới) cho khách hàng.
     * =====================================================================
     *
     * INPUT: Customer $customer, array $data.
     * OUTPUT: void.
     * SIDE EFFECT: gọi `syncTaxonomyWithNew()` nếu payload có truyền taxonomy.
     * =====================================================================
     */
    protected function syncTaxonomy(Customer $customer, array $data): void
    {
        $payload = [];

        if (array_key_exists('category_ids', $data)) {
            $payload['categories'] = $data['category_ids'] ?? [];
        }
        if (array_key_exists('new_categories', $data)) {
            $payload['new_categories'] = $data['new_categories'] ?? [];
        }
        if (array_key_exists('tag_ids', $data)) {
            $payload['tags'] = $data['tag_ids'] ?? [];
        }
        if (array_key_exists('new_tags', $data)) {
            $payload['new_tags'] = $data['new_tags'] ?? [];
        }

        if ($payload !== []) {
            $customer->syncTaxonomyWithNew($payload);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ ảnh đại diện vào slot `customer.avatar`.
     * =====================================================================
     *
     * INPUT: Customer $customer, ?int $mediaId.
     * OUTPUT: void.
     * SIDE EFFECT: cập nhật bảng `media_asset_usages` cho slot `avatar`.
     * =====================================================================
     */
    protected function syncAvatar(Customer $customer, ?int $mediaId): void
    {
        if ($mediaId === null || $mediaId <= 0) {
            $customer->detachAllMedia('avatar');

            return;
        }

        $customer->syncMedia([$mediaId], 'avatar');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa chuỗi đầu vào — trim và chuyển chuỗi rỗng thành null.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    protected function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
