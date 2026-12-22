<?php

namespace Modules\Order\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Core\Contracts\BulkActionContract;
use Modules\Core\DTOs\BulkActionResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bulk Action `In hàng loạt` (`mode: 'client'`) cho Order.
 * =====================================================================
 *
 * Chỉ cung cấp metadata nút thao tác trên thanh bulk của `CoreTableToolbar`.
 * Khi người dùng bấm, Frontend (`OrderList.vue`) tự mở 1 tab trang in A4 duy nhất
 * qua `POST /api/v1/admin/order/orders/print-batch` (Signed URL).
 * =====================================================================
 */
class PrintOrdersBulkAction implements BulkActionContract
{
    public function scope(): string
    {
        return 'order';
    }

    public function key(): string
    {
        return 'print';
    }

    public function label(): string
    {
        return 'In hàng loạt';
    }

    public function icon(): string
    {
        return 'tabler-printer';
    }

    public function color(): string
    {
        return 'primary';
    }

    public function mode(): string
    {
        return self::MODE_CLIENT;
    }

    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    public function confirm(): ?array
    {
        return null;
    }

    public function fields(): array
    {
        return [];
    }

    /**
     * CHỨC NĂNG: Action này chạy ở phía client nên server sẽ chặn `422` trước khi gọi hàm này.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $payload
     */
    public function execute(array $ids, Authenticatable $user, array $payload = []): BulkActionResultDto
    {
        return BulkActionResultDto::fromResult([]);
    }
}
