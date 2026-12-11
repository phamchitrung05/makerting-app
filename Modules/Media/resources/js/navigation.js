/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nhóm header 'ASSET' và mục menu Sidebar
 * cho module Media (đặt ngay dưới nhóm 'TAXANOMY' ở order = 61).
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE: export order, position + default mảng nav item.
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: mảng nav item { heading: 'ASSET' } và mục 'Thư viện Media'
 *           cho VerticalNav/HorizontalNav.
 * SIDE EFFECT: được navigation/vertical|horizontal/index.js gom lúc build.
 * =====================================================================
 */
export const order = 61.5

// Ghim lên đầu sidebar cùng nhóm top.
export const position = 'top'

export default [
  { heading: 'ASSET' },
  {
    title: 'Thư viện Media',
    icon: { icon: 'tabler-photo' },
    to: 'admin-media',
  },
]
