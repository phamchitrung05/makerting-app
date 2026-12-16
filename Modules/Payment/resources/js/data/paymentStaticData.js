/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số loại giao dịch, phương thức, trạng thái & format tiền `Payment`.
 * =====================================================================
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - PAYMENT_TRANSACTION_TYPE_META: ánh xạ nhãn/màu/icon (`payment`, `refund`).
 * - PAYMENT_METHOD_META: ánh xạ nhãn/màu/icon (`bank_transfer`, `cod`, `cash`, `other`).
 * - PAYMENT_STATUS_META: ánh xạ nhãn/màu/icon (`pending`, `confirmed`, `cancelled`).
 * - formatPaymentMoney(value): định dạng tiền VND theo chuẩn vi-VN.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Giá trị enum thanh toán hoặc số tiền.
 * - OUTPUT: Metadata UI Vuetify/Tabler và chuỗi tiền tệ.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const PAYMENT_TRANSACTION_TYPE_META = {
  payment: { label: 'Thu tiền', color: 'success', icon: 'tabler-arrow-down-left' },
  refund: { label: 'Hoàn tiền', color: 'warning', icon: 'tabler-arrow-up-right' },
}

export const PAYMENT_METHOD_META = {
  bank_transfer: { label: 'Chuyển khoản ngân hàng', color: 'primary', icon: 'tabler-building-bank' },
  cod: { label: 'Thu hộ khi giao (COD)', color: 'info', icon: 'tabler-truck-delivery' },
  cash: { label: 'Tiền mặt trực tiếp', color: 'success', icon: 'tabler-cash' },
  other: { label: 'Khác', color: 'secondary', icon: 'tabler-wallet' },
}

export const PAYMENT_STATUS_META = {
  pending: { label: 'Chờ xác nhận', color: 'warning', icon: 'tabler-clock' },
  confirmed: { label: 'Đã xác nhận', color: 'success', icon: 'tabler-circle-check' },
  cancelled: { label: 'Đã hủy', color: 'error', icon: 'tabler-circle-x' },
}

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng số tiền thanh toán theo chuẩn Việt Nam (₫).
 * =====================================================================
 *
 * INPUT: value (number|string|null).
 * OUTPUT: string (ví dụ `'500.000 ₫'`).
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function formatPaymentMoney(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0 ₫'

  return `${new Intl.NumberFormat('vi-VN').format(Math.round(num))} ₫`
}
