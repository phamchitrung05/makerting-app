<?php

namespace Modules\Core\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract khai báo Bộ lọc & Cột hiển thị chuẩn cho trang List.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) để giữ kiến trúc một chiều:
 * Từng module nghiệp vụ (`Order`, `Product`, `Customer`...) tự implement
 * contract này, đăng ký vào `TableSchemaRegistryContract` khi `boot()` và
 * tái sử dụng chung `CoreTableController` + `<CoreTableToolbar>` ở Frontend.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - scope()              : khóa định danh trang list (vd `'order'`, `'product'`).
 * - requiredPermission() : tên quyền Spatie bắt buộc để đọc cấu hình (`null` = chỉ cần login).
 * - filters()            : danh sách định nghĩa các field bộ lọc (select, remote_select, date, boolean...).
 * - columns()            : danh sách cột của bảng phục vụ bật/tắt ẩn hiện cột.
 * - applyFilters()       : áp dụng điều kiện lọc an toàn từ `Request` lên Eloquent `Builder`.
 * =====================================================================
 */
interface TableSchemaContract
{
    /** CHỨC NĂNG: Trả khóa `scope` duy nhất của trang list (vd `'order'`, `'product'`). */
    public function scope(): string;

    /** CHỨC NĂNG: Trả quyền Spatie guard `admin` cần có để xem schema & dữ liệu bảng này. */
    public function requiredPermission(): ?string;

    /**
     * CHỨC NĂNG: Trả danh sách cấu hình bộ lọc hiển thị trong menu `Bộ lọc` ở Frontend.
     *
     * Mỗi phần tử gồm: `key`, `label`, `type` (`select`|`remote_select`|`date`|`text`|`number`|`boolean`),
     * `placeholder`, `default`, `options` (hoặc `lookup_url` / `item_title` / `item_value`).
     *
     * @return list<array<string, mixed>>
     */
    public function filters(): array;

    /**
     * CHỨC NĂNG: Trả cấu hình các cột bảng để bật/tắt ẩn hiện cột trên Frontend.
     *
     * Mỗi phần tử gồm: `key`, `title`, `sortable`, `align` (`start`|`center`|`end`),
     * `default_visible` (bool), `locked` (bool - không cho phép ẩn).
     *
     * @return list<array<string, mixed>>
     */
    public function columns(): array;

    /**
     * CHỨC NĂNG: Áp dụng toàn bộ điều kiện lọc từ `Request` lên `Builder` trước khi phân trang.
     */
    public function applyFilters(Builder $query, Request $request): Builder;
}
