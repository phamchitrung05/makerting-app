/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục menu 'Thanh toán' trong nhóm 'GIAO HÀNG VÀ THANH TOÁN'.
 * =====================================================================
 *
 * Đặt tại `order = 60.7`, `position = 'top'` để nằm ngay dưới nhóm mục
 * `'Vận chuyển'` & `'Tài xế'` (`60.6`) trong nhóm `'GIAO HÀNG VÀ THANH TOÁN'`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: xác định thứ tự hiển thị trên sidebar Vuexy.
 * - default export: mảng item điều hướng tới danh sách Thanh toán & Công nợ.
 * =====================================================================
 */
export const order = 60.7

export const position = 'top'

export default [
  {
    title: 'Thanh toán',
    icon: { icon: 'tabler-cash-register' },
    to: 'admin-payment-payments-list',
  },
]
