/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nhóm header 'SHOP' và menu 'Order' cho module Order.
 * =====================================================================
 *
 * Đặt nhóm header `'SHOP'` và mục `'Order'` tại `order = 60.4`, `position = 'top'`
 * ngay dưới nhóm `'Blog'` (`60`) và ngay trên mục `'Sản phẩm'` (`60.5`) trong cùng nhóm `'SHOP'`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: vị trí gom mục điều hướng trong sidebar Vuexy.
 * - default export: mảng `{ heading: 'SHOP' }` + item điều hướng `'Order'`.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Mảng cấu hình menu cho VerticalNav / HorizontalNav.
 * =====================================================================
 */
export const order = 60.4

export const position = 'top'

export default [
  { heading: 'SHOP' },
  {
    title: 'Order',
    icon: { icon: 'tabler-shopping-cart' },
    to: 'admin-order-orders-list',
  },
]
