/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo menu Sidebar cho module OmniInbox.
 * =====================================================================
 * Đặt dưới nhóm header riêng 'CHATBOT' (order = 64.5) với mục 'Kênh kết nối'
 * nằm trực tiếp ở cấp ngoài cùng.
 * =====================================================================
 */
export const order = 64.5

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
