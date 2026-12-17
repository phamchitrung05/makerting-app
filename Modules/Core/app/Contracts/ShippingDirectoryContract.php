<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract danh mục Phương thức Vận chuyển & Tài xế (`Shipping`).
 * =====================================================================
 *
 * Giữ kiến trúc 1 chiều cho Modular Monolith: `Order` (Tầng 2) chỉ phụ thuộc
 * interface tại `Core` (Tầng 0) để lấy danh sách lựa chọn và chuẩn hóa snapshot
 * phương thức vận chuyển, tài xế/nhà xe mà không import trực tiếp `Modules\Shipping`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - methodOptions(bool $activeOnly = true): danh sách phương thức vận chuyển.
 * - driverOptions(bool $activeOnly = true, ?int $shippingMethodId = null): danh sách tài xế.
 * - resolveMethodSnapshot(?int $methodId, ?string $methodCode): chuẩn hóa snapshot phương thức.
 * - resolveDriverSnapshot(?int $driverId): chuẩn hóa snapshot tài xế.
 * - methodLabels(): bảng tra cứu tên phương thức theo ID và theo code.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số lọc danh mục hoặc ID/mã cần tra cứu snapshot.
 * - OUTPUT: Mảng dữ liệu danh mục hoặc snapshot chuẩn cho `Order`.
 * =====================================================================
 */
interface ShippingDirectoryContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách phương thức vận chuyển cho dropdown/tra cứu.
     * =====================================================================
     *
     * INPUT: bool $activeOnly (chỉ lấy bản ghi đang kích hoạt nếu true).
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function methodOptions(bool $activeOnly = true): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách tài xế / nhà xe phục vụ chọn trên đơn hàng.
     * =====================================================================
     *
     * INPUT: bool $activeOnly, ?int $shippingMethodId (lọc theo phương thức nếu truyền).
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function driverOptions(bool $activeOnly = true, ?int $shippingMethodId = null): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa snapshot phương thức vận chuyển khi lưu đơn hàng.
     * =====================================================================
     *
     * INPUT: ?int $methodId, ?string $methodCode.
     * OUTPUT: ?array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function resolveMethodSnapshot(?int $methodId, ?string $methodCode): ?array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa snapshot thông tin tài xế khi lưu đơn hàng.
     * =====================================================================
     *
     * INPUT: ?int $driverId.
     * OUTPUT: ?array{
     *     shipping_driver_id: int,
     *     driver_name: string,
     *     driver_phone: string,
     *     driver_vehicle_plate: ?string
     * }.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function resolveDriverSnapshot(?int $driverId): ?array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả bảng tra cứu tên phương thức vận chuyển theo ID và theo code.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array{by_id: array<int, string>, by_code: array<string, string>}.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function methodLabels(): array;
}
