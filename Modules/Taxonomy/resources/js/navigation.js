/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nhóm header 'TAXANOMY' và các mục menu Sidebar
 * (Danh mục, Thẻ) cho module Taxonomy.
 * =====================================================================
 * Đặt ngay sau nhóm 'SYSTEM' (order = 65) và trước nhóm 'ASSET' (order = 70).
 *
 * CÁC HÀM/METHOD TRONG FILE: export order, position + default mảng nav item.
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: mảng nav item { heading: 'TAXANOMY' }, 'Danh mục', 'Thẻ'
 *           cho VerticalNav/HorizontalNav.
 * SIDE EFFECT: được navigation/vertical|horizontal/index.js gom lúc build.
 * =====================================================================
 */
export const order = 66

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
