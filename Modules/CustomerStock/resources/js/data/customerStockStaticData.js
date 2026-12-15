/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số trạng thái, loại biến động và hàm format số lượng kho ký gửi.
 * =====================================================================
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - CUSTOMER_STOCK_STATUS_META: ánh xạ nhãn/màu/icon trạng thái lô ký gửi.
 * - CUSTOMER_STOCK_MOVEMENT_META: ánh xạ nhãn/màu/icon loại biến động sổ cái.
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
