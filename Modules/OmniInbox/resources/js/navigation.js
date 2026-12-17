/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo menu Sidebar cho module OmniInbox.
 * =====================================================================
 *
 * Đặt dưới nhóm header riêng `'CHATBOT'` (order = 60.1) ngay dưới nhóm `'Blog'` (`60`)
 * và ngay trên nhóm `'SHOP'` (`60.4`), với các mục điều hướng trực tiếp sang trang Chat
 * và trang Kênh kết nối.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: vị trí sắp xếp menu trên thanh điều hướng dọc.
 * - default export: mảng item điều hướng Vue Router (`admin-omni-inbox-chat`, `admin-omni-inbox-channels`).
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Không.
 * - OUTPUT: Cấu hình menu dùng cho auto-discovery navigation của Vuexy.
 * =====================================================================
 */
export const order = 60.1

export const position = 'top'

export default [
  { heading: 'CHATBOT' },
  {
    title: 'Chat',
    icon: { icon: 'tabler-messages' },
    to: 'admin-omni-inbox-chat',
  },
  {
    title: 'Kênh kết nối',
    icon: { icon: 'tabler-plug-connected' },
    to: 'admin-omni-inbox-channels',
  },
]
