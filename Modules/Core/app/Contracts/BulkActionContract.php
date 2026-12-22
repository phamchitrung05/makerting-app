<?php

namespace Modules\Core\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Core\DTOs\BulkActionResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract khai báo thao tác hàng loạt (Bulk Action) cho trang List.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) để giữ kiến trúc một chiều:
 * Từng module nghiệp vụ (`Order`, `Product`, `Customer`...) tự implement
 * contract này, đăng ký vào `BulkActionRegistryContract` trong `RegisterCore::register()`
 * khi `boot()`, và tái sử dụng chung API + `<CoreTableToolbar>` ở Frontend.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - scope()              : khóa định danh trang list (vd `'order'`, `'product'`).
 * - key()                : khóa định danh action trong phạm vi `scope` (vd `'update_status'`).
 * - label()              : nhãn hiển thị trên nút thanh công cụ bulk.
 * - icon()               : tên icon Tabler (vd `'tabler-refresh'`).
 * - color()              : màu Vuetify (vd `'primary'`, `'error'`, `'warning'`).
 * - mode()               : chế độ `'server'` hoặc `'client'`.
 * - requiredPermission() : tên quyền Spatie guard `admin` (`null` = chỉ cần login).
 * - confirm()            : cấu hình dialog xác nhận (`title`, `message`, `confirm_text`) hoặc `null`.
 * - fields()             : danh sách field động hiển thị trong dialog xác nhận.
 * - execute()            : thực thi hàng loạt theo cơ chế partial success và trả `BulkActionResultDto`.
 * =====================================================================
 */
interface BulkActionContract
{
    public const MODE_SERVER = 'server';

    public const MODE_CLIENT = 'client';

    /** CHỨC NĂNG: Trả khóa `scope` duy nhất của trang list (vd `'order'`, `'product'`). */
    public function scope(): string;

    /** CHỨC NĂNG: Trả khóa `key` duy nhất của action trong `scope` (vd `'mark_urgent'`). */
    public function key(): string;

    /** CHỨC NĂNG: Trả nhãn hiển thị ngắn gọn trên nút thanh công cụ bulk. */
    public function label(): string;

    /** CHỨC NĂNG: Trả tên icon hiển thị kèm nút (vd `'tabler-flag'`). */
    public function icon(): string;

    /** CHỨC NĂNG: Trả màu sắc nút Vuetify (vd `'primary'`, `'error'`, `'warning'`). */
    public function color(): string;

    /** CHỨC NĂNG: Trả chế độ chạy `'server'` (qua API Core) hoặc `'client'` (emit cho trang cha). */
    public function mode(): string;

    /** CHỨC NĂNG: Trả quyền Spatie guard `admin` bắt buộc (`null` = chỉ cần đăng nhập). */
    public function requiredPermission(): ?string;

    /**
     * CHỨC NĂNG: Trả cấu hình dialog xác nhận (`title`, `message`, `confirm_text`) hoặc `null` nếu chạy ngay.
     *
     * @return array{title: string, message: string, confirm_text: string}|null
     */
    public function confirm(): ?array;

    /**
     * CHỨC NĂNG: Trả danh sách field phụ nhập trong dialog xác nhận (vd `select`, `text`).
     *
     * @return list<array<string, mixed>>
     */
    public function fields(): array;

    /**
     * CHỨC NĂNG: Thực thi action cho danh sách ID (chỉ được gọi khi `mode() === 'server'`).
     * Không bọc toàn bộ batch trong 1 transaction duy nhất khi cần partial success.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $payload
     */
    public function execute(array $ids, Authenticatable $user, array $payload = []): BulkActionResultDto;
}
