/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API module VisualStyle.
 * =====================================================================
 *
 * Bọc `$api` (ofetch, tự gắn Bearer token và bóc BaseResponse.data) cho
 * các endpoint quản trị Visual Style:
 * - GET    /v1/admin/visual-style/styles/options -> options()
 * - POST   /v1/admin/visual-style/styles/analyze -> analyze()
 * - GET    /v1/admin/visual-style/styles         -> list()
 * - GET    /v1/admin/visual-style/styles/{id}    -> show()
 * - POST   /v1/admin/visual-style/styles         -> create()
 * - PUT    /v1/admin/visual-style/styles/{id}    -> update()
 * - DELETE /v1/admin/visual-style/styles/{id}    -> remove()
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : payload/params/id + AbortSignal tùy chọn cho polling.
 * - OUTPUT: Promise trả trực tiếp phần `data` của BaseResponse.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/visual-style/styles'

export const visualStyleApi = {
  /* Lấy schema 5 nhóm DNA, tỷ lệ khung hình, presets góc chụp và statuses. */
  options() {
    return $api(`${BASE}/options`)
  },

  /* Danh sách hồ sơ Visual Style phân trang kèm bộ lọc (search, status, aspect_ratio, lighting_tone, sort, per_page, page). */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /* Chi tiết 1 hồ sơ Visual Style — hỗ trợ AbortSignal khi poll tiến độ giải mã. */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /* Tiếp nhận ảnh tham chiếu, tạo task run và đẩy job Vision AI (202). */
  analyze(payload) {
    return $api(`${BASE}/analyze`, {
      method: 'POST',
      body: payload,
    })
  },

  /* Đọc trạng thái & kết quả DNA của phiên giải mã theo task_run_id (FE poll). */
  analysisStatus(taskRunId, opts = {}) {
    return $api(`${BASE}/analyses/${taskRunId}`, {
      signal: opts.signal,
    })
  },

  /* Tạo mới hồ sơ Visual Style (chế độ thủ công hoặc đầy đủ DNA). */
  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /* Cập nhật hồ sơ Visual Style (chốt lưu sau giải mã hoặc chỉnh sửa). */
  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /* Xóa cứng hồ sơ Visual Style, gỡ media usages và giải phóng slug. */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },

  /* Biên dịch trước Prompt 7 lớp cho Phòng thử DNA (không tốn AI). */
  previewPrompt(id, payload) {
    return $api(`${BASE}/${id}/preview-prompt`, {
      method: 'POST',
      body: payload,
    })
  },

  /* Gửi yêu cầu sinh ảnh thử từ DNA lên queue ai-media (202). */
  generateImage(id, payload) {
    return $api(`${BASE}/${id}/generate`, {
      method: 'POST',
      body: payload,
    })
  },

  /* Đọc trạng thái & kết quả ảnh đã sinh theo task_run_id (FE poll). */
  generationStatus(taskRunId, opts = {}) {
    return $api(`${BASE}/generations/${taskRunId}`, {
      signal: opts.signal,
    })
  },
}
