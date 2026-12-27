/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi REST API module OmniInbox (`/v1/admin/omni-inbox`).
 * =====================================================================
 *
 * Bao gói toàn bộ HTTP requests quản lý kênh kết nối, kiểm tra kết nối
 * Facebook Graph API, danh sách & chi tiết hội thoại Live Chat, gửi/retry
 * tin nhắn và thao tác với bản nháp AI thông qua `$api` (`@/utils/api`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): lấy enum cấu hình, danh sách WritingProfile, VisualStyle, AI Agents & defaults.
 * - listChannels() / createChannel() / updateChannel() / deleteChannel() / testChannel(): CRUD & test kênh.
 * - oauthRedirect(id) / refreshChannelToken(id): ủy quyền OAuth v4 & làm mới Access Token.
 * - startChannelQr(id) / pollChannelQrStatus(id) / restoreChannelQr(id) / disconnectChannelQr(id): phiên QR Zalo Cá nhân.
 * - listConversations() / showConversation() / markConversationSeen() / updateConversation(): Live Chat hội thoại.
 * - sendMessage() / retryMessage(): gửi tin nhắn nhân viên và gửi lại tin lỗi.
 * - generateAiDraft() / approveAiDraft() / discardAiDraft(): tạo, duyệt và hủy nháp AI.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Tham số query, ID kênh/hội thoại/tin nhắn và payload form.
 * - OUTPUT: Promise dữ liệu đã unwrap bởi `$api` (nếu lỗi ném HTTP/validation error).
 * =====================================================================
 */
/* eslint-disable camelcase */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/omni-inbox'

export const omniInboxApi = {
  /**
   * CHỨC NĂNG: Lấy toàn bộ options cấu hình và giá trị mặc định OmniInbox.
   * INPUT: không. OUTPUT: Promise<Object>.
   */
  options() {
    return $api(`${BASE}/options`)
  },

  /**
   * CHỨC NĂNG: Lấy danh sách kênh kết nối có hỗ trợ AbortSignal.
   * INPUT: params (Object), opts ({ signal?: AbortSignal }). OUTPUT: Promise<{ items: Array }>.
   */
  listChannels(params = {}, opts = {}) {
    return $api(`${BASE}/channels`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tạo mới kênh kết nối kèm credentials mã hóa.
   * INPUT: payload (Object). OUTPUT: Promise<Object> chi tiết kênh vừa tạo.
   */
  createChannel(payload) {
    return $api(`${BASE}/channels`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Cập nhật cấu hình hoặc credentials cho một kênh kết nối.
   * INPUT: id (number), payload (Object). OUTPUT: Promise<Object> kênh đã cập nhật.
   */
  updateChannel(id, payload) {
    return $api(`${BASE}/channels/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Xóa mềm một kênh kết nối theo ID.
   * INPUT: id (number). OUTPUT: Promise<void>.
   */
  deleteChannel(id) {
    return $api(`${BASE}/channels/${id}`, {
      method: 'DELETE',
    })
  },

  /**
   * CHỨC NĂNG: Gọi backend kiểm tra kết nối API trực tiếp với nền tảng ngoài cho kênh.
   * INPUT: id (number). OUTPUT: Promise<{ test_result: Object, channel: Object }>.
   */
  testChannel(id) {
    return $api(`${BASE}/channels/${id}/test`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Lấy URL chuyển hướng ủy quyền OAuth v4 cho kênh (như Zalo OA).
   * INPUT: id (number). OUTPUT: Promise<{ redirect_url: string, state: string, callback_url: string }>.
   */
  oauthRedirect(id) {
    return $api(`${BASE}/channels/${id}/oauth/redirect`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Yêu cầu làm mới Access Token qua Refresh Token ngay lập tức cho kênh OAuth.
   * INPUT: id (number). OUTPUT: Promise<{ channel: Object }>.
   */
  refreshChannelToken(id) {
    return $api(`${BASE}/channels/${id}/refresh-token`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Khởi tạo phiên đăng nhập QR mới trên `zca-bridge` cho kênh Zalo Cá nhân.
   * INPUT: id (number). OUTPUT: Promise<{ qr: Object, channel: Object }>.
   */
  startChannelQr(id) {
    return $api(`${BASE}/channels/${id}/qr/start`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Kiểm tra trạng thái quét QR của kênh; backend tự lưu credentials khi kết nối xong.
   * INPUT: id (number), opts ({ signal?: AbortSignal }). OUTPUT: Promise<{ session: Object, channel: Object }>.
   */
  pollChannelQrStatus(id, opts = {}) {
    return $api(`${BASE}/channels/${id}/qr/status`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Khôi phục phiên WebSocket trên `zca-bridge` từ credentials mã hóa đã lưu ở DB.
   * INPUT: id (number). OUTPUT: Promise<{ session: Object, channel: Object }>.
   */
  restoreChannelQr(id) {
    return $api(`${BASE}/channels/${id}/qr/restore`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Ngắt phiên Zalo Cá nhân đang chạy và đưa trạng thái kênh về `disconnected`.
   * INPUT: id (number). OUTPUT: Promise<{ session: Object, channel: Object }>.
   */
  disconnectChannelQr(id) {
    return $api(`${BASE}/channels/${id}/qr/disconnect`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách hội thoại phân trang kèm bộ lọc và thống kê unread/attention.
   * INPUT: params (Object), opts ({ signal?: AbortSignal }). OUTPUT: Promise<{ items, meta, stats }>.
   */
  listConversations(params = {}, opts = {}) {
    return $api(`${BASE}/conversations`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy chi tiết một hội thoại (kèm tin nhắn, reply_window, CRM).
   * Truyền `markSeen: false` khi polling ngầm để không làm dịch dấu kẹp `staff_last_seen_message_id`.
   * INPUT: id (number), opts ({ signal?: AbortSignal, markSeen?: boolean }). OUTPUT: Promise<Object>.
   */
  showConversation(id, opts = {}) {
    const params = opts.markSeen === undefined
      ? undefined
      : { mark_seen: opts.markSeen ? 1 : 0 }

    return $api(`${BASE}/conversations/${id}`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Xác nhận nhân viên đã xem hội thoại tới tin nhắn mới nhất (tiến dấu kẹp `staff_last_seen_message_id`).
   * INPUT: id (number), upToMessageId (number|null). OUTPUT: Promise<Object>.
   */
  markConversationSeen(id, upToMessageId = null) {
    return $api(`${BASE}/conversations/${id}/mark-seen`, {
      method: 'POST',
      body: upToMessageId ? { up_to_message_id: upToMessageId } : {},
    })
  },

  /**
   * CHỨC NĂNG: Cập nhật trạng thái, AI Mode, hồ sơ Writing/Visual, CRM hoặc tags của hội thoại.
   * INPUT: id (number), payload (Object). OUTPUT: Promise<Object>.
   */
  updateConversation(id, payload) {
    return $api(`${BASE}/conversations/${id}`, {
      method: 'PATCH',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Chạy nút `Đồng bộ` liên kết hội thoại với bảng khách hàng CRM (`customers`).
   * INPUT: id (number). OUTPUT: Promise<{ status, filled_fields, diffs, candidates, customer, conversation }>.
   */
  syncConversationCustomer(id) {
    return $api(`${BASE}/conversations/${id}/customer/sync`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Tìm kiếm danh sách khách hàng CRM ứng viên để gắn thủ công vào hội thoại.
   * INPUT: id (number), params ({ search?: string, limit?: number }), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array }>.
   */
  listCustomerCandidates(id, params = {}, opts = {}) {
    return $api(`${BASE}/conversations/${id}/customer/candidates`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Gắn thủ công một khách hàng CRM có sẵn vào hội thoại.
   * INPUT: id (number), customerId (number). OUTPUT: Promise<{ conversation: Object }>.
   */
  linkConversationCustomer(id, customerId) {
    return $api(`${BASE}/conversations/${id}/customer/link`, {
      method: 'POST',
      body: { customer_id: customerId },
    })
  },

  /**
   * CHỨC NĂNG: Tạo khách hàng CRM mới từ thông tin box chat và liên kết ngay vào hội thoại.
   * INPUT: id (number), payload (Object). OUTPUT: Promise<{ customer: Object, conversation: Object }>.
   */
  createAndLinkConversationCustomer(id, payload) {
    return $api(`${BASE}/conversations/${id}/customer/create-and-link`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Gỡ liên kết khách hàng CRM khỏi hội thoại.
   * INPUT: id (number). OUTPUT: Promise<{ conversation: Object }>.
   */
  unlinkConversationCustomer(id) {
    return $api(`${BASE}/conversations/${id}/customer/link`, {
      method: 'DELETE',
    })
  },

  /**
   * CHỨC NĂNG: Đồng bộ ghi đè có chủ đích các trường `phone`/`address` từ box chat sang khách CRM.
   * INPUT: id (number), fields (Array<string>), overwrite (boolean).
   * OUTPUT: Promise<{ updated_fields: Array, customer: Object, conversation: Object }>.
   */
  pushConversationCustomerFields(id, fields, overwrite = true) {
    return $api(`${BASE}/conversations/${id}/customer/push-fields`, {
      method: 'POST',
      body: { fields, overwrite },
    })
  },

  /**
   * CHỨC NĂNG: Tải thêm lịch sử tin nhắn cũ hơn theo con trỏ `before_id` (Cursor Pagination).
   * INPUT: conversationId (number), params ({ before_id?: number, limit?: number }), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array, has_more: boolean, next_before_id: number|null, limit: number }>.
   */
  listMessages(conversationId, params = {}, opts = {}) {
    return $api(`${BASE}/conversations/${conversationId}/messages`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Nhân viên gửi tin nhắn text hoặc hình ảnh vào cuộc hội thoại.
   * INPUT: conversationId (number), payload (Object). OUTPUT: Promise<Object> tin nhắn vừa xếp hàng.
   */
  sendMessage(conversationId, payload) {
    return $api(`${BASE}/conversations/${conversationId}/messages`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Xếp lại hàng đợi gửi đi cho tin nhắn outbound bị lỗi.
   * INPUT: conversationId (number), messageId (number). OUTPUT: Promise<Object>.
   */
  retryMessage(conversationId, messageId) {
    return $api(`${BASE}/conversations/${conversationId}/messages/${messageId}/retry`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Yêu cầu AI Vision đọc thủ công (hoặc đọc lại) 1 ảnh đính kèm trong tin nhắn.
   * INPUT: conversationId (number), messageId (number), payload ({ attachment_index: number, force?: boolean }).
   * OUTPUT: Promise<Object> tin nhắn đã cập nhật `attachments_json`.
   */
  analyzeMessageImage(conversationId, messageId, payload = {}) {
    return $api(`${BASE}/conversations/${conversationId}/messages/${messageId}/analyze-image`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Yêu cầu AI Assistant phân tích lại tóm tắt, Bộ sườn 3 chặng & Đề xuất hành động (không gửi tin khách).
   * INPUT: conversationId (number). OUTPUT: Promise<{ conversation: Object, insights: Object|null }>.
   */
  refreshAiInsights(conversationId) {
    return $api(`${BASE}/conversations/${conversationId}/ai-insights/refresh`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Nén thủ công Tóm tắt cuốn chiếu dài hạn (Rolling Summary) cho hội thoại đang mở.
   * INPUT: conversationId (number). OUTPUT: Promise<{ conversation: Object, rolling_summary: Object|null, result: Object }>.
   */
  refreshRollingSummary(conversationId) {
    return $api(`${BASE}/conversations/${conversationId}/rolling-summary/refresh`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Nhân viên đánh dấu hoàn thành / chưa hoàn thành 1 chặng trong Bộ sườn Công việc 3 chặng.
   * INPUT: conversationId (number), stageKey (string), payload ({ done: boolean, note?: string|null }).
   * OUTPUT: Promise<Object> chi tiết hội thoại mới nhất.
   */
  updateWorkStage(conversationId, stageKey, payload) {
    return $api(`${BASE}/conversations/${conversationId}/work-checklist/stages/${stageKey}`, {
      method: 'PATCH',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Thêm công việc phát sinh vào hội thoại.
   * INPUT: conversationId (number), title (string). OUTPUT: Promise<Object>.
   */
  addWorkTask(conversationId, title) {
    return $api(`${BASE}/conversations/${conversationId}/work-checklist/tasks`, {
      method: 'POST',
      body: { title },
    })
  },

  /**
   * CHỨC NĂNG: Đảo trạng thái hoàn thành một công việc phát sinh.
   * INPUT: conversationId (number), taskId (string). OUTPUT: Promise<Object>.
   */
  toggleWorkTask(conversationId, taskId) {
    return $api(`${BASE}/conversations/${conversationId}/work-checklist/tasks/${taskId}/toggle`, {
      method: 'PATCH',
    })
  },

  /**
   * CHỨC NĂNG: Xóa một công việc phát sinh theo ID.
   * INPUT: conversationId (number), taskId (string). OUTPUT: Promise<Object>.
   */
  deleteWorkTask(conversationId, taskId) {
    return $api(`${BASE}/conversations/${conversationId}/work-checklist/tasks/${taskId}`, {
      method: 'DELETE',
    })
  },

  /**
   * CHỨC NĂNG: Thêm ghi chú nội bộ lưu theo hội thoại.
   * INPUT: conversationId (number), content (string). OUTPUT: Promise<Object>.
   */
  addInternalNote(conversationId, content) {
    return $api(`${BASE}/conversations/${conversationId}/notes`, {
      method: 'POST',
      body: { content },
    })
  },

  /**
   * CHỨC NĂNG: Xóa một ghi chú nội bộ theo ID.
   * INPUT: conversationId (number), noteId (string). OUTPUT: Promise<Object>.
   */
  deleteInternalNote(conversationId, noteId) {
    return $api(`${BASE}/conversations/${conversationId}/notes/${noteId}`, {
      method: 'DELETE',
    })
  },

  /**
   * CHỨC NĂNG: Yêu cầu AI Agent soạn ngay bản nháp trả lời cho hội thoại.
   * INPUT: conversationId (number). OUTPUT: Promise<{ conversation: Object, draft: Object }>.
   */
  generateAiDraft(conversationId) {
    return $api(`${BASE}/conversations/${conversationId}/ai-draft/generate`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Duyệt gửi bản nháp AI (giữ nguyên hoặc kèm nội dung nhân viên đã sửa).
   * INPUT: conversationId (number), content (string|null). OUTPUT: Promise<{ message: Object, conversation: Object }>.
   */
  approveAiDraft(conversationId, content = null) {
    return $api(`${BASE}/conversations/${conversationId}/ai-draft/approve`, {
      method: 'POST',
      body: content !== null ? { content } : {},
    })
  },

  /**
   * CHỨC NĂNG: Hủy bỏ bản nháp AI đang chờ duyệt trên hội thoại.
   * INPUT: conversationId (number). OUTPUT: Promise<Object> chi tiết hội thoại mới nhất.
   */
  discardAiDraft(conversationId) {
    return $api(`${BASE}/conversations/${conversationId}/ai-draft`, {
      method: 'DELETE',
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách toàn bộ ảnh & media thuộc hội thoại (AI, nhân viên, khách).
   * INPUT: conversationId (number), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array, counts: Object }>.
   */
  listConversationMedia(conversationId, opts = {}) {
    return $api(`${BASE}/conversations/${conversationId}/media`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy đầy đủ danh sách thành viên trong nhóm chat (`thread_type === 'group'`).
   * INPUT: conversationId (number), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ group: Object|null, members: Array, total: number, source: string }>.
   */
  listConversationMembers(conversationId, opts = {}) {
    return $api(`${BASE}/conversations/${conversationId}/members`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Gắn một MediaAsset vào hội thoại theo slot (`ai_design` | `sent` | `customer`).
   * INPUT: conversationId (number), payload ({ media_asset_id: number, slot?: string }).
   * OUTPUT: Promise<{ items: Array, counts: Object }>.
   */
  attachConversationMedia(conversationId, payload) {
    return $api(`${BASE}/conversations/${conversationId}/media/attach`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Tải ảnh khách gửi từ nền tảng ngoài về thư viện Media và gắn vào hội thoại.
   * INPUT: conversationId (number), payload ({ message_id: number, url: string }).
   * OUTPUT: Promise<{ item: Object, items: Array, counts: Object }>.
   */
  saveInboundConversationMedia(conversationId, payload) {
    return $api(`${BASE}/conversations/${conversationId}/media/save-inbound`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách mẫu Q&A AI đã lọc từ hội thoại hiện tại (cho tab AI Học).
   * INPUT: conversationId (number), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array, counts: Object, last_learned_message_id: number|null }>.
   */
  listConversationQaExamples(conversationId, opts = {}) {
    return $api(`${BASE}/conversations/${conversationId}/qa-examples`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Kích hoạt nút "Lọc bài học ngay" cho hội thoại đang mở.
   * INPUT: conversationId (number), payload (Object). OUTPUT: Promise<{ task_run_id, status }>.
   */
  distillConversationQaExamples(conversationId, payload = {}) {
    return $api(`${BASE}/conversations/${conversationId}/qa-examples/distill`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Lưu thủ công 1 mẫu Q&A cho AI từ hội thoại đang mở.
   * INPUT: conversationId (number), payload (Object). OUTPUT: Promise<Object>.
   */
  createConversationQaExample(conversationId, payload) {
    return $api(`${BASE}/conversations/${conversationId}/qa-examples`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Chỉnh sửa nhanh 1 mẫu Q&A (câu hỏi, câu trả lời, category, tags).
   * INPUT: id (number), payload (Object). OUTPUT: Promise<Object>.
   */
  updateQaExample(id, payload) {
    return $api(`${BASE}/qa-examples/${id}`, {
      method: 'PATCH',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Duyệt mẫu Q&A để AI Agent sử dụng.
   * INPUT: id (number). OUTPUT: Promise<Object>.
   */
  approveQaExample(id) {
    return $api(`${BASE}/qa-examples/${id}/approve`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Bỏ duyệt mẫu Q&A về trạng thái chờ duyệt.
   * INPUT: id (number). OUTPUT: Promise<Object>.
   */
  unapproveQaExample(id) {
    return $api(`${BASE}/qa-examples/${id}/unapprove`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Xóa 1 mẫu Q&A khỏi danh sách học.
   * INPUT: id (number). OUTPUT: Promise<{ id: number }>.
   */
  deleteQaExample(id) {
    return $api(`${BASE}/qa-examples/${id}`, {
      method: 'DELETE',
    })
  },

  /**
   * CHỨC NĂNG: Duyệt / Gộp biến thể / Cập nhật / Từ chối ứng viên Q&A từ Phòng chờ ngay tại ô chat.
   * INPUT: candidateId (number), payload ({ action, question?, answer?, target_knowledge_id?, review_note? }).
   */
  reviewQaCandidate(candidateId, payload) {
    return $api(`${BASE}/qa-candidates/${candidateId}/review`, {
      method: 'POST',
      body: payload,
    })
  },
}
