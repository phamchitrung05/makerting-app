<?php

namespace Modules\Shipping\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\ShippingDriver;
use Modules\Shipping\Models\ShippingMethodConfig;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Implement `ShippingDirectoryContract` & CRUD danh mục Phương thức / Tài xế.
 * =====================================================================
 *
 * Kết nối 1 chiều từ `Order` (Tầng 2) xuống `Core` Contract và thực thi tại
 * `Shipping` (Tầng 3) để trả danh sách phương thức, tài xế, chuẩn hóa snapshot
 * chứng từ và phục vụ API quản lý/thêm nhanh `shipping/methods`, `shipping/drivers`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - methodOptions() / driverOptions() / resolveMethodSnapshot() / resolveDriverSnapshot().
 * - paginateMethods() / createMethod() / updateMethod() / deleteMethod().
 * - paginateDrivers() / createDriver() / updateDriver() / deleteDriver().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số lọc danh mục, payload CRUD đã validate hoặc ID/mã cần snapshot.
 * - OUTPUT: Mảng chuẩn hóa cho UI, Paginator hoặc Model `ShippingMethodConfig` / `ShippingDriver`.
 * =====================================================================
 */
class ShippingDirectoryService implements ShippingDirectoryContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách phương thức vận chuyển phục vụ chọn trên UI.
     * =====================================================================
     */
    public function methodOptions(bool $activeOnly = true): array
    {
        return ShippingMethodConfig::query()
            ->when($activeOnly, fn ($query) => $query->active(true))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (ShippingMethodConfig $method): array {
                $group = $method->groupEnum();

                return [
                    'id'              => (int) $method->id,
                    'code'            => (string) $method->code,
                    'value'           => (string) $method->code,
                    'label'           => (string) $method->name,
                    'name'            => (string) $method->name,
                    'group_type'      => (string) $method->group_type,
                    'default_fee'     => (float) $method->default_fee,
                    'requires_driver' => (bool) $method->requires_driver,
                    'color'           => $group->color(),
                    'icon'            => $group->icon(),
                    'note'            => $method->note,
                    'is_active'       => (bool) $method->is_active,
                    'sort_order'      => (int) $method->sort_order,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách tài xế / nhà xe phục vụ chọn trên đơn hàng.
     * =====================================================================
     */
    public function driverOptions(bool $activeOnly = true, ?int $shippingMethodId = null): array
    {
        return ShippingDriver::query()
            ->when($activeOnly, fn ($query) => $query->active(true))
            ->forMethod($shippingMethodId)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (ShippingDriver $driver): array => [
                'id'                 => (int) $driver->id,
                'shipping_method_id' => $driver->shipping_method_id !== null ? (int) $driver->shipping_method_id : null,
                'name'               => (string) $driver->name,
                'phone'              => (string) $driver->phone,
                'vehicle_plate'      => $driver->vehicle_plate,
                'vehicle_type'       => $driver->vehicle_type,
                'note'               => $driver->note,
                'is_active'          => (bool) $driver->is_active,
            ])
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa snapshot phương thức vận chuyển theo ID hoặc code.
     * =====================================================================
     */
    public function resolveMethodSnapshot(?int $methodId, ?string $methodCode): ?array
    {
        $method = null;

        if ($methodId !== null && $methodId > 0) {
            $method = ShippingMethodConfig::query()->find($methodId);
        }

        $cleanCode = trim((string) $methodCode);
        if ($method === null && $cleanCode !== '') {
            $method = ShippingMethodConfig::query()->where('code', $cleanCode)->first();
        }

        if ($method !== null) {
            return [
                'shipping_method_id' => (int) $method->id,
                'shipping_method'    => (string) $method->code,
                'name'               => (string) $method->name,
                'group_type'         => (string) $method->group_type,
                'default_fee'        => (float) $method->default_fee,
                'requires_driver'    => (bool) $method->requires_driver,
            ];
        }

        if ($cleanCode !== '') {
            $fallbackEnum = ShippingMethod::tryFrom($cleanCode);
            if ($fallbackEnum !== null) {
                return [
                    'shipping_method_id' => null,
                    'shipping_method'    => $fallbackEnum->value,
                    'name'               => $fallbackEnum->label(),
                    'group_type'         => $fallbackEnum->value,
                    'default_fee'        => 0.0,
                    'requires_driver'    => $fallbackEnum !== ShippingMethod::Pickup,
                ];
            }
        }

        return null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa snapshot thông tin tài xế từ ID hồ sơ.
     * =====================================================================
     */
    public function resolveDriverSnapshot(?int $driverId): ?array
    {
        if ($driverId === null || $driverId <= 0) {
            return null;
        }

        $driver = ShippingDriver::query()->find($driverId);
        if ($driver === null) {
            return null;
        }

        $plate = trim((string) $driver->vehicle_plate);

        return [
            'shipping_driver_id'   => (int) $driver->id,
            'driver_name'          => (string) $driver->name,
            'driver_phone'         => (string) $driver->phone,
            'driver_vehicle_plate' => $plate !== '' ? $plate : null,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả map tên phương thức vận chuyển theo ID và theo code (bao gồm đã ẩn).
     * =====================================================================
     */
    public function methodLabels(): array
    {
        $byId = [];
        $byCode = [];

        foreach (ShippingMethod::cases() as $case) {
            $byCode[$case->value] = $case->label();
        }

        $rows = ShippingMethodConfig::withTrashed()->get(['id', 'code', 'name']);
        foreach ($rows as $row) {
            $byId[(int) $row->id] = (string) $row->name;
            $byCode[(string) $row->code] = (string) $row->name;
        }

        return [
            'by_id'   => $byId,
            'by_code' => $byCode,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân trang và lọc danh mục phương thức vận chuyển.
     * =====================================================================
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateMethods(array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $isActive = array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== ''
            ? filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;

        return ShippingMethodConfig::query()
            ->search($filters['q'] ?? ($filters['search'] ?? null))
            ->groupType($filters['group_type'] ?? null)
            ->active($isActive)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(max(1, min($perPage, 200)));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật cấu hình phương thức vận chuyển hiện có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $data
     */
    public function updateMethod(ShippingMethodConfig $method, array $data, ?int $userId = null): ShippingMethodConfig
    {
        $updates = ['updated_by' => $userId];

        if (array_key_exists('name', $data)) {
            $updates['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('default_fee', $data)) {
            $updates['default_fee'] = round(max(0, (float) ($data['default_fee'] ?? 0)), 2);
        }
        if (array_key_exists('requires_driver', $data)) {
            $updates['requires_driver'] = (bool) $data['requires_driver'];
        }
        if (array_key_exists('note', $data)) {
            $updates['note'] = $this->nullableTrim($data['note']);
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }
        if (array_key_exists('sort_order', $data) && $data['sort_order'] !== null) {
            $updates['sort_order'] = (int) $data['sort_order'];
        }

        $method->update($updates);

        return $method->fresh();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân trang và tìm kiếm danh mục tài xế / nhà xe.
     * =====================================================================
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateDrivers(array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $isActive = array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== ''
            ? filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
        $methodId = ! empty($filters['shipping_method_id']) ? (int) $filters['shipping_method_id'] : null;

        return ShippingDriver::query()
            ->with('shippingMethod:id,code,name,group_type')
            ->search($filters['q'] ?? ($filters['search'] ?? null))
            ->forMethod($methodId)
            ->active($isActive)
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(max(1, min($perPage, 200)));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới tài xế / nhà xe và nạp kèm quan hệ phương thức.
     * =====================================================================
     *
     * @param  array<string, mixed>  $data
     */
    public function createDriver(array $data, ?int $userId = null): ShippingDriver
    {
        $driver = ShippingDriver::query()->create([
            'shipping_method_id' => ! empty($data['shipping_method_id']) ? (int) $data['shipping_method_id'] : null,
            'name'               => trim((string) $data['name']),
            'phone'              => trim((string) $data['phone']),
            'vehicle_plate'      => $this->nullableTrim($data['vehicle_plate'] ?? null),
            'vehicle_type'       => $this->nullableTrim($data['vehicle_type'] ?? null),
            'note'               => $this->nullableTrim($data['note'] ?? null),
            'is_active'          => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'created_by'         => $userId,
            'updated_by'         => $userId,
        ]);

        return $driver->load('shippingMethod:id,code,name,group_type');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật hồ sơ tài xế / nhà xe (không đè snapshot đơn/phiếu cũ).
     * =====================================================================
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDriver(ShippingDriver $driver, array $data, ?int $userId = null): ShippingDriver
    {
        $updates = ['updated_by' => $userId];

        if (array_key_exists('shipping_method_id', $data)) {
            $updates['shipping_method_id'] = ! empty($data['shipping_method_id']) ? (int) $data['shipping_method_id'] : null;
        }
        if (array_key_exists('name', $data)) {
            $updates['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('phone', $data)) {
            $updates['phone'] = trim((string) $data['phone']);
        }
        if (array_key_exists('vehicle_plate', $data)) {
            $updates['vehicle_plate'] = $this->nullableTrim($data['vehicle_plate']);
        }
        if (array_key_exists('vehicle_type', $data)) {
            $updates['vehicle_type'] = $this->nullableTrim($data['vehicle_type']);
        }
        if (array_key_exists('note', $data)) {
            $updates['note'] = $this->nullableTrim($data['note']);
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }

        $driver->update($updates);

        return $driver->fresh(['shippingMethod:id,code,name,group_type']);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm tài xế khỏi danh mục (lịch sử chứng từ vẫn giữ snapshot).
     * =====================================================================
     */
    public function deleteDriver(ShippingDriver $driver, ?int $userId = null): void
    {
        $driver->update(['updated_by' => $userId]);
        $driver->delete();
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
