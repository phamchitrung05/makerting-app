/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số trạng thái, loại phiếu, hình thức vận chuyển & format số/tiền.
 * =====================================================================
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - SHIPMENT_TYPE_META: ánh xạ nhãn/màu/icon loại phiếu (`consignment_dispatch`, `direct_order`).
 * - SHIPMENT_STATUS_META: ánh xạ nhãn/màu/icon trạng thái vòng đời phiếu giao.
 * - SHIPPING_METHOD_META: ánh xạ nhãn/màu/icon hình thức giao hàng.
 * - formatShippingMoney(value) / formatShippingQty(value): định dạng tiền VND và số lượng nguyên.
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
