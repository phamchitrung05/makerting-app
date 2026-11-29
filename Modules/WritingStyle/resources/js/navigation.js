/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nhóm header và mục menu Sidebar cho WritingStyle.
 * =====================================================================
 * Đặt tiêu đề phân nhóm 'MODULE' ở order = 62 (ngay trước VisualStyle
 * order = 63) cùng mục điều hướng 'Writing Profile' trỏ về trang danh sách.
 *
 * CÁC HÀM/METHOD TRONG FILE: export order, position và default mảng nav item.
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Mảng nav item cho VerticalNav/HorizontalNav.
 * =====================================================================
 */
export const order = 62

// Ghim lên đầu sidebar (cùng nhóm top với Blog/Media/Taxonomy/VisualStyle).
export const position = 'top'

export default [
  { heading: 'MODULE' },
  {
    title: 'Writing Profile',
    icon: { icon: 'tabler-dna' },
    to: 'admin-writing-style-writing-profiles-list',
  },
]
