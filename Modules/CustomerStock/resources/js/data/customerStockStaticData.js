/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số trạng thái, loại biến động, cột bảng và hàm format kho ký gửi.
 * =====================================================================
 *
 * Tập trung toàn bộ dữ liệu tĩnh (> 20 dòng) dùng chung giữa Store, View và
 * các Dialog của module CustomerStock theo chuẩn `FRONTEND-FOLDER-NAMING-STANDARD`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - CUSTOMER_STOCK_STATUS_META / CUSTOMER_STOCK_STATUS_OPTIONS: ánh xạ nhãn/màu/icon trạng thái.
 * - CUSTOMER_STOCK_MOVEMENT_META / CUSTOMER_STOCK_MOVEMENT_OPTIONS: ánh xạ loại biến động sổ cái.
 * - CUSTOMER_STOCK_LIST_HEADERS: cấu hình cột bảng `CustomerStockList`.
 * - CUSTOMER_STOCK_SHIPPING_METHOD_ITEMS: danh sách hình thức vận chuyển khi xuất kho ký gửi.
 * - formatStockNumber(value): định dạng số lượng theo chuẩn vi-VN.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Giá trị enum trạng thái, loại biến động hoặc số lượng nguyên.
 * - OUTPUT: Metadata UI Vuetify/Tabler và chuỗi số dễ đọc.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const CUSTOMER_STOCK_STATUS_META = {
  in_stock: { label: 'Còn nguyên tại xưởng', color: 'success', icon: 'tabler-packages' },
  partially_delivered: { label: 'Đang lấy dần', color: 'info', icon: 'tabler-truck-delivery' },
  depleted: { label: 'Đã lấy hết', color: 'secondary', icon: 'tabler-circle-check' },
  cancelled: { label: 'Đã thu hồi / Hủy', color: 'error', icon: 'tabler-ban' },
}

export const CUSTOMER_STOCK_MOVEMENT_META = {
  stock_in: { label: 'Nhập kho ký gửi', color: 'success', icon: 'tabler-arrow-down-left' },
  stock_out: { label: 'Xuất giao cho khách', color: 'primary', icon: 'tabler-arrow-up-right' },
  return_in: { label: 'Hoàn nhập kho', color: 'info', icon: 'tabler-rotate-clockwise' },
  adjustment: { label: 'Kiểm kê / Điều chỉnh', color: 'warning', icon: 'tabler-adjustments' },
}

export const CUSTOMER_STOCK_STATUS_OPTIONS = Object.entries(CUSTOMER_STOCK_STATUS_META).map(([value, meta]) => ({
  value,
  ...meta,
}))

export const CUSTOMER_STOCK_MOVEMENT_OPTIONS = Object.entries(CUSTOMER_STOCK_MOVEMENT_META).map(([value, meta]) => ({
  value,
  ...meta,
}))

export const CUSTOMER_STOCK_LIST_HEADERS = [
  { title: 'Đơn hàng ký gửi', key: 'order_id' },
  { title: 'Khách hàng', key: 'customer_name' },
  { title: 'Sản phẩm trong đơn', key: 'product_name', sortable: false },
  { title: 'SL nhập', key: 'initial_qty', align: 'end' },
  { title: 'Đã lấy', key: 'delivered_qty', align: 'end' },
  { title: 'Còn tại xưởng', key: 'remaining_qty', align: 'end' },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Ngày nhập kho', key: 'stocked_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng số lượng nguyên theo chuẩn ngăn cách hàng nghìn Việt Nam.
 * =====================================================================
 *
 * INPUT: value (number|string|null).
 * OUTPUT: string (ví dụ `'1.500'`).
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function formatStockNumber(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0'

  return new Intl.NumberFormat('vi-VN').format(Math.round(num))
}
