/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo menu Sidebar cho module Customer.
 * =====================================================================
 *
 * Đặt nhóm header `'KHÁCH HÀNG'` tại `order = 64.7`, `position = 'top'`
 * ngay sau nhóm `'CHATBOT'` của OmniInbox và trước nhóm `'SYSTEM'`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: vị trí gom mục điều hướng trong sidebar Vuexy.
 * - default export: mảng item điều hướng tới danh sách khách hàng CRM.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Mảng cấu hình menu cho VerticalNav / HorizontalNav.
 * =====================================================================
 */
export const order = 64.7

export const position = 'top'

export default [
  { heading: 'KHÁCH HÀNG' },
  {
    title: 'Khách hàng',
    icon: { icon: 'tabler-users' },
    to: 'admin-customer-customers-list',
  },
]
