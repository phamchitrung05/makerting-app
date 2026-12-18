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
  pending: { label: 'Chưa giao', color: 'warning', icon: 'tabler-clock' },
  delivered: { label: 'Đã giao', color: 'success', icon: 'tabler-circle-check' },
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
  { value: 'delivered', ...SHIPMENT_STATUS_META.delivered, is_stock_holding: true },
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

export const SHIPPING_DRIVER_HEADERS = [
  { title: 'Tài xế / Nhà xe', key: 'name' },
  { title: 'Số điện thoại', key: 'phone' },
  { title: 'Phương tiện / Biển số', key: 'vehicle_plate', sortable: false },
  { title: 'Phương thức gắn', key: 'shipping_method_name', sortable: false },
  { title: 'Hiển thị', key: 'is_active', align: 'center', sortable: false },
  { title: 'Thao tác', key: 'actions', align: 'end', sortable: false },
]

export const SHIPPING_METHOD_HEADERS = [
  { title: 'Phương thức vận chuyển', key: 'name' },
  { title: 'Mã', key: 'code' },
  { title: 'Nhóm', key: 'group_label', sortable: false },
  { title: 'Cước gợi ý', key: 'default_fee', align: 'end' },
  { title: 'Gán tài xế', key: 'requires_driver', align: 'center', sortable: false },
  { title: 'Hiển thị', key: 'is_active', align: 'center', sortable: false },
  { title: 'Thao tác', key: 'actions', align: 'end', sortable: false },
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
