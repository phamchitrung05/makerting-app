/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo menu Sidebar cho module Product.
 * =====================================================================
 *
 * Đặt nhóm header `'SẢN PHẨM'` tại `order = 60.5`, `position = 'top'`
 * ngay dưới nhóm `'Blog'` (`60`) và ngay trên nhóm `'TAXANOMY'` (`61`).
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
export const order = 60.5

export const position = 'top'

export default [
  { heading: 'SẢN PHẨM' },
  {
    title: 'Sản phẩm',
    icon: { icon: 'tabler-package' },
    to: 'admin-product-products-list',
  },
]
