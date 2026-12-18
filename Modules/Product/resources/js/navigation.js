/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo menu Sidebar cho module Product.
 * =====================================================================
 *
 * Đặt mục `'Sản phẩm'` tại `order = 60.42`, `position = 'top'` nằm bên dưới
 * `'Order'` (`60.4`) trong cùng nhóm tiêu đề `'SHOP'`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: vị trí gom mục điều hướng trong sidebar Vuexy.
 * - default export: mảng item điều hướng tới danh sách sản phẩm.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Mảng cấu hình menu cho VerticalNav / HorizontalNav.
 * =====================================================================
 */
export const order = 60.42

export const position = 'top'

export default [
  {
    title: 'Sản phẩm',
    icon: { icon: 'tabler-package' },
    to: 'admin-product-products-list',
  },
  {
    title: 'Dịch vụ',
    icon: { icon: 'tabler-sparkles' },
    to: 'admin-product-services-list',
  },
]
