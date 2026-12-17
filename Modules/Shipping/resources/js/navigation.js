/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nhóm header 'GIAO HÀNG VÀ THANH TOÁN' và menu Vận chuyển / Tài xế.
 * =====================================================================
 *
 * Đặt tại `order = 60.6`, `position = 'top'` ngay dưới nhóm `'SHOP'`
 * (`Order`, `Sản phẩm`, `Tồn kho`, `Kho ký gửi`) và ngay trên mục `'Thanh toán'` (`60.7`).
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: xác định thứ tự hiển thị trên sidebar Vuexy.
 * - default export: `{ heading: 'GIAO HÀNG VÀ THANH TOÁN' }` + mục `'Vận chuyển'`, `'Tài xế'`.
 * =====================================================================
 */
export const order = 60.6

export const position = 'top'

export default [
  { heading: 'GIAO HÀNG VÀ THANH TOÁN' },
  {
    title: 'Vận chuyển',
    icon: { icon: 'tabler-truck-delivery' },
    to: 'admin-shipping-shipments-list',
  },
  {
    title: 'Tài xế',
    icon: { icon: 'tabler-id-badge-2' },
    to: 'admin-shipping-drivers-list',
  },
]
