/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập hằng số thương hiệu nền tảng & dữ liệu tĩnh dự phòng
 * cho các mục chưa có API động trên trang Inbox Chat (`OmniChatWorkspace`).
 * =====================================================================
 *
 * Danh sách hội thoại, tin nhắn, thông tin khách hàng, tags, trạng thái
 * xử lý và cửa sổ phản hồi 24h/48h được lấy trực tiếp từ API OmniInbox.
 * File này chỉ giữ bảng màu thương hiệu (`PLATFORM_BRANDS`) và dữ liệu
 * tĩnh bổ trợ cho các mục chưa có nguồn động từ backend (mẫu trả lời nhanh,
 * gợi ý AI fallback, ghi chú công việc nội bộ, lịch sử & chỉ số tham chiếu).
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - PLATFORM_BRANDS: bảng màu thương hiệu chuẩn theo từng nền tảng MXH/Web.
 * - CHAT_QUICK_REPLIES / CHAT_AI_SUMMARY / CHAT_AI_NEXT_ACTIONS / CHAT_AI_SMART_REPLIES.
 * - CHAT_INITIAL_TASKS / CHAT_INTERACTION_HISTORY / CHAT_METRICS.
 * - createMessageId(): sinh ID tạm thời cho ghi chú nội bộ UI.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Không.
 * - OUTPUT: Hằng số UI tĩnh dự phòng và helper tạo ID.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const PLATFORM_BRANDS = {
  facebook_messenger: {
    platformName: 'Facebook Messenger',
    platformIcon: 'tabler-brand-messenger',
    platformColor: 'info',
    brandBg: '#1877F2',
    brandTint: 'rgba(24, 119, 242, 0.14)',
    brandText: '#1877F2',
  },
  zalo_oa: {
    platformName: 'Zalo OA',
    platformText: 'Z',
    platformIcon: 'tabler-message-circle-2',
    platformColor: 'primary',
    brandBg: '#0068FF',
    brandTint: 'rgba(0, 104, 255, 0.14)',
    brandText: '#0068FF',
  },
  zalo_personal: {
    platformName: 'Zalo Cá nhân',
    platformText: 'ZP',
    platformIcon: 'tabler-message-circle-user',
    platformColor: 'primary',
    brandBg: '#0EA5E9',
    brandTint: 'rgba(14, 165, 233, 0.14)',
    brandText: '#0284C7',
  },
  web_widget: {
    platformName: 'Website Chat',
    platformIcon: 'tabler-world-www',
    platformColor: 'success',
    brandBg: '#28C76F',
    brandTint: 'rgba(40, 199, 111, 0.14)',
    brandText: '#28C76F',
  },
}

export const CHAT_DEFAULT_AGENT_NAME = 'Nhân viên CSKH'

export const CHAT_QUICK_REPLIES = [
  'Gửi báo giá tem nhãn',
  'Tư vấn gói nội dung marketing',
  'Xác nhận đơn hàng',
  'Hẹn lịch gọi lại',
]

export const CHAT_AI_SUMMARY = 'Chưa có bản tóm tắt AI tự động cho cuộc hội thoại này. Bấm "AI trả lời" để hệ thống phân tích ngữ cảnh và đề xuất phản hồi phù hợp.'

export const CHAT_AI_NEXT_ACTIONS = [
  'Kiểm tra nhu cầu chi tiết (số lượng, kích thước, chất liệu) và báo giá nhanh.',
  'Gửi mẫu thiết kế tham khảo hoặc tạo bản nháp bằng AI.',
  'Cập nhật số điện thoại / địa chỉ giao hàng vào hồ sơ khách hàng.',
]

export const CHAT_AI_SMART_REPLIES = [
  {
    preview: 'Dạ chào anh/chị, bên em đã tiếp nhận thông tin và xin phép tư vấn chi tiết...',
    fullText: 'Dạ chào anh/chị, bên em đã tiếp nhận thông tin và xin phép tư vấn chi tiết báo giá theo yêu cầu của mình ạ.',
  },
  {
    preview: 'Anh/chị cho em xin thêm kích thước, chất liệu và số lượng dự kiến để bên em...',
    fullText: 'Anh/chị cho em xin thêm kích thước, chất liệu và số lượng dự kiến để bên em tính đơn giá tối ưu nhất gửi mình tham khảo nhé!',
  },
  {
    preview: 'Nếu anh/chị cần xem trước mẫu thiết kế demo, bên em sẽ lên phương án và gửi...',
    fullText: 'Nếu anh/chị cần xem trước mẫu thiết kế demo, bên em sẽ lên phương án và gửi lại trong thời gian sớm nhất ạ.',
  },
]

export const CHAT_INITIAL_TASKS = [
  { id: 1, title: 'Xác nhận yêu cầu kích thước & số lượng với khách', time: 'Mặc định', done: false },
  { id: 2, title: 'Gửi báo giá và file thiết kế tham khảo', time: 'Mặc định', done: false },
]

export const CHAT_INTERACTION_HISTORY = [
  { id: 1, time: 'Hệ thống', text: 'Ghi nhận tương tác đồng bộ từ nền tảng kết nối OmniInbox.' },
]

export const CHAT_METRICS = [
  { label: 'Mức hài lòng', value: '4,9 / 5', note: '(Tham chiếu)', noteColor: 'text-disabled' },
  { label: 'Tỷ lệ phản hồi', value: '98%', note: 'Mục tiêu SLA', noteColor: 'text-success' },
]

/**
 * =====================================================================
 * CHỨC NĂNG: Sinh mã định danh tạm thời duy nhất cho ghi chú nội bộ UI.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: number.
 * =====================================================================
 */
export function createMessageId() {
  return Date.now() + Math.floor(Math.random() * 1000)
}
