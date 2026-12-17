/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số trạng thái tồn kho, biến động sổ cái và formatter `Inventory`.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const INVENTORY_STATUS_META = {
  in_stock: { label: 'Còn hàng', color: 'success', icon: 'tabler-circle-check' },
  low_stock: { label: 'Sắp hết hàng', color: 'warning', icon: 'tabler-alert-triangle' },
  out_of_stock: { label: 'Hết hàng', color: 'error', icon: 'tabler-circle-x' },
}

export const INVENTORY_MOVEMENT_META = {
  opening_stock: { label: 'Tồn ban đầu', color: 'secondary', icon: 'tabler-flag' },
  stock_in: { label: 'Nhập kho', color: 'success', icon: 'tabler-arrow-down-left' },
  stock_out: { label: 'Xuất kho / Hủy hỏng', color: 'error', icon: 'tabler-arrow-up-right' },
  adjustment: { label: 'Kiểm kê điều chỉnh', color: 'warning', icon: 'tabler-adjustments' },
  order_reserve: { label: 'Giữ chỗ đơn hàng', color: 'info', icon: 'tabler-lock' },
  order_release: { label: 'Hoàn giữ chỗ hủy/sửa đơn', color: 'primary', icon: 'tabler-lock-open' },
  order_deduct: { label: 'Xuất bán hoàn thành đơn', color: 'success', icon: 'tabler-circle-check' },
}

export const INVENTORY_STATUS_OPTIONS = Object.entries(INVENTORY_STATUS_META).map(([value, meta]) => ({
  value,
  ...meta,
}))

export const INVENTORY_MOVEMENT_OPTIONS = Object.entries(INVENTORY_MOVEMENT_META).map(([value, meta]) => ({
  value,
  ...meta,
}))

export const INVENTORY_PRODUCT_HEADERS = [
  { title: 'Sản phẩm', key: 'product_name' },
  { title: 'Số SKU', key: 'sku_count', align: 'center' },
  { title: 'Tồn kho', key: 'on_hand_qty', align: 'end' },
  { title: 'Giữ chỗ đơn', key: 'reserved_qty', align: 'end' },
  { title: 'Có thể bán', key: 'available_qty', align: 'end' },
  { title: 'Trạng thái', key: 'status', sortable: false },
  { title: 'Cập nhật', key: 'updated_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

export const INVENTORY_PRODUCT_SKU_HEADERS = [
  { title: 'MÃ SKU', key: 'display_sku', sortable: false },
  { title: 'TỒN KHO', key: 'on_hand_qty', align: 'center', sortable: false },
  { title: 'GIỮ CHỖ', key: 'reserved_qty', align: 'center', sortable: false },
  { title: 'CÓ THỂ BÁN', key: 'available_qty', align: 'center', sortable: false },
  { title: 'GIÁ BÁN', key: 'selling_price', align: 'center', sortable: false },
  { title: 'TRẠNG THÁI', key: 'status', align: 'center', sortable: false },
  { title: 'THAO TÁC', key: 'actions', align: 'center', sortable: false },
]

export const INVENTORY_ACTION_META = {
  import: {
    title: 'Nhập hàng tăng',
    subtitle: 'Tăng số lượng tồn thực tế và tồn khả dụng bán',
    color: 'success',
    icon: 'tabler-plus',
    buttonText: 'Xác nhận nhập hàng tăng',
  },
  export: {
    title: 'Nhập hàng giảm',
    subtitle: 'Giảm tồn thực tế và tồn khả dụng (xuất kho / hao hụt, không ảnh hưởng lượng đang giữ chỗ)',
    color: 'error',
    icon: 'tabler-minus',
    buttonText: 'Xác nhận nhập hàng giảm',
  },
  adjust: {
    title: 'Kiểm kê đặt lại tồn thực tế',
    subtitle: 'Cân bằng số lượng thực tế tại xưởng khớp với kiểm kê thực tế',
    color: 'warning',
    icon: 'tabler-adjustments',
    buttonText: 'Lưu kết quả kiểm kê',
  },
  threshold: {
    title: 'Cài đặt ngưỡng cảnh báo sắp hết',
    subtitle: 'Hệ thống sẽ cảnh báo khi tồn khả dụng <= ngưỡng này',
    color: 'primary',
    icon: 'tabler-bell',
    buttonText: 'Lưu ngưỡng cảnh báo',
  },
}

/**
 * Định dạng số lượng nguyên theo chuẩn Việt Nam.
 */
export function formatInventoryNumber(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0'

  return new Intl.NumberFormat('vi-VN').format(Math.round(num))
}

/**
 * Định dạng tiền tệ VNĐ gọn (`710đ`).
 */
export function formatCurrencyVnd(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0đ'

  return `${new Intl.NumberFormat('vi-VN').format(Math.round(num))}đ`
}
