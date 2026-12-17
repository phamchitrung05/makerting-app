/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số trạng thái, loại phiếu, hình thức vận chuyển & format số/tiền.
 * =====================================================================
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - SHIPMENT_TYPE_META / SHIPMENT_TYPE_DEFAULT_OPTIONS: loại phiếu (`consignment_dispatch`, `direct_order`).
 * - SHIPMENT_STATUS_META / SHIPMENT_STATUS_DEFAULT_OPTIONS: trạng thái vòng đời phiếu giao.
 * - SHIPPING_METHOD_META / SHIPPING_METHOD_DEFAULT_OPTIONS: hình thức giao hàng.
 * - SHIPMENT_LIST_HEADERS: cột bảng danh sách phiếu giao hàng.
 * - formatShippingMoney(value) / formatShippingQty(value) / toShipmentDateTimeLocal(iso).
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Giá trị enum hoặc số liệu vận chuyển.
 * - OUTPUT: Metadata UI Vuetify/Tabler và chuỗi định dạng chuẩn Việt Nam.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const SHIPMENT_TYPE_META = {
  consignment_dispatch: { label: 'Xuất từ kho ký gửi', color: 'primary', icon: 'tabler-packages' },
  direct_order: { label: 'Giao đơn lấy 1 lần', color: 'secondary', icon: 'tabler-package-export' },
}

export const SHIPMENT_STATUS_META = {
  pending: { label: 'Chờ xuất kho', color: 'warning', icon: 'tabler-clock' },
  dispatched: { label: 'Đã xuất kho', color: 'primary', icon: 'tabler-box-seam' },
  shipping: { label: 'Đang vận chuyển', color: 'info', icon: 'tabler-truck-delivery' },
  delivered: { label: 'Đã giao khách', color: 'success', icon: 'tabler-circle-check' },
  returned: { label: 'Hoàn về xưởng', color: 'secondary', icon: 'tabler-rotate-clockwise' },
  cancelled: { label: 'Đã hủy phiếu', color: 'error', icon: 'tabler-circle-x' },
}

export const SHIPPING_METHOD_META = {
  express: { label: 'Chuyển phát nhanh (GHN/GHTK/VTP)', color: 'primary', icon: 'tabler-plane-departure' },
  local_courier: { label: 'Giao nội thành / Xe máy', color: 'info', icon: 'tabler-motorbike' },
  freight: { label: 'Chành xe / Xe tải', color: 'warning', icon: 'tabler-truck' },
  pickup: { label: 'Khách tự đến lấy tại xưởng', color: 'success', icon: 'tabler-building-store' },
}

export const SHIPMENT_TYPE_DEFAULT_OPTIONS = [
  { value: 'consignment_dispatch', ...SHIPMENT_TYPE_META.consignment_dispatch },
  { value: 'direct_order', ...SHIPMENT_TYPE_META.direct_order },
]

export const SHIPMENT_STATUS_DEFAULT_OPTIONS = [
  { value: 'pending', ...SHIPMENT_STATUS_META.pending, is_stock_holding: false },
  { value: 'dispatched', ...SHIPMENT_STATUS_META.dispatched, is_stock_holding: true },
  { value: 'shipping', ...SHIPMENT_STATUS_META.shipping, is_stock_holding: true },
  { value: 'delivered', ...SHIPMENT_STATUS_META.delivered, is_stock_holding: true },
  { value: 'returned', ...SHIPMENT_STATUS_META.returned, is_stock_holding: false },
  { value: 'cancelled', ...SHIPMENT_STATUS_META.cancelled, is_stock_holding: false },
]

export const SHIPPING_METHOD_DEFAULT_OPTIONS = [
  { value: 'express', ...SHIPPING_METHOD_META.express },
  { value: 'local_courier', ...SHIPPING_METHOD_META.local_courier },
  { value: 'freight', ...SHIPPING_METHOD_META.freight },
  { value: 'pickup', ...SHIPPING_METHOD_META.pickup },
]

export const SHIPMENT_LIST_HEADERS = [
  { title: 'Mã phiếu', key: 'shipment_code' },
  { title: 'Khách hàng / Người nhận', key: 'customer_name' },
  { title: 'Hàng xuất đợt này', key: 'items', sortable: false },
  { title: 'Vận chuyển & Cước', key: 'shipping_fee' },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Ngày tạo', key: 'created_at' },
]

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng cước phí vận chuyển theo chuẩn tiền tệ Việt Nam (đ).
 * =====================================================================
 *
 * INPUT: value (number|string|null).
 * OUTPUT: string (ví dụ `'35.000 ₫'`).
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function formatShippingMoney(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0 ₫'

  return `${new Intl.NumberFormat('vi-VN').format(Math.round(num))} ₫`
}

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng số lượng sản phẩm xuất kho theo chuẩn ngăn cách hàng nghìn Việt Nam.
 * =====================================================================
 *
 * INPUT: value (number|string|null).
 * OUTPUT: string (ví dụ `'1.200'`).
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function formatShippingQty(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0'

  return new Intl.NumberFormat('vi-VN').format(Math.round(num))
}

/**
 * =====================================================================
 * CHỨC NĂNG: Chuyển ISO datetime từ API về giá trị `YYYY-MM-DDTHH:mm` cho input datetime-local.
 * =====================================================================
 *
 * INPUT: iso (string|null).
 * OUTPUT: string.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function toShipmentDateTimeLocal(iso) {
  if (!iso)
    return ''

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return ''

  const pad = n => String(n).padStart(2, '0')

  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
