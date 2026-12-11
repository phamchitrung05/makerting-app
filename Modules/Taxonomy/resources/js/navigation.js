/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nhóm header 'TAXANOMY' và các mục menu Sidebar
 * (Danh mục, Thẻ) cho module Taxonomy.
 * =====================================================================
 * Đặt ngay dưới nhóm `'SẢN PHẨM'` (`order = 60.5`) và trên nhóm `'ASSET'` (`order = 61.5`).
 *
 * CÁC HÀM/METHOD TRONG FILE: export order, position + default mảng nav item.
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: mảng nav item { heading: 'TAXANOMY' }, 'Danh mục', 'Thẻ'
 *           cho VerticalNav/HorizontalNav.
 * SIDE EFFECT: được navigation/vertical|horizontal/index.js gom lúc build.
 * =====================================================================
 */
export const order = 61

// Ghim lên đầu sidebar cùng nhóm top.
export const position = 'top'

export default [
  { heading: 'TAXANOMY' },
  {
    title: 'Danh mục',
    icon: { icon: 'tabler-category' },
    to: 'admin-taxonomy-categories',
  },
  {
    title: 'Thẻ',
    icon: { icon: 'tabler-tags' },
    to: 'admin-taxonomy-tags',
  },
]
