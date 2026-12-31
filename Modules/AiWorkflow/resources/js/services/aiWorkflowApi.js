/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API thuần cho module AiWorkflow.
 * =====================================================================
 *
 * Bọc `$api` (đã tự động gắn Bearer token và unwrap envelope `data` của
 * `BaseResponse`) cho toàn bộ endpoint dưới `/v1/admin/ai-workflow`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - catalog / list / show / create / update / remove / duplicate / archive / publish / validateGraph
 * - listVersions / rollbackVersion
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Tham số truy vấn, ID quy trình, payload đồ thị và optional `AbortSignal`.
 * - OUTPUT: Promise trả dữ liệu đã unwrap từ `BaseResponse`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { $api } from '@/utils/api'

const ROOT = '/v1/admin/ai-workflow'
const BASE = `${ROOT}/workflows`
const SCHEDULE_BASE = `${ROOT}/schedule`

export const aiWorkflowApi = {
  /** CHỨC NĂNG: Lấy danh mục Node types, Triggers, Agents, Skills, Tools cho Sidebar/Canvas. */
  catalog(opts = {}) {
    return $api(`${ROOT}/catalog`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy danh sách quy trình phân trang kèm `status_counts`. */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy chi tiết một quy trình theo ID. */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Tạo mới quy trình ở trạng thái bản nháp (`draft`). */
  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Cập nhật bản nháp quy trình (không ghi đè phiên bản đã publish). */
  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Xóa mềm quy trình (chặn nếu là system hoặc đang có phiên mở). */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },

  /** CHỨC NĂNG: Nhân bản quy trình thành bản sao nháp mới (`is_active = false`). */
  duplicate(id) {
    return $api(`${BASE}/${id}/duplicate`, {
      method: 'POST',
    })
  },

  /** CHỨC NĂNG: Chuyển quy trình sang lưu trữ (`archived`, `is_active = false`). */
  archive(id) {
    return $api(`${BASE}/${id}/archive`, {
      method: 'POST',
    })
  },

  /** CHỨC NĂNG: Kiểm định chặt chẽ và xuất bản phiên bản bất biến mới (`vN`). */
  publish(id, payload = {}) {
    return $api(`${BASE}/${id}/publish`, {
      method: 'POST',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Kiểm tra hợp lệ đồ thị `{ nodes, edges }` trước khi xuất bản. */
  validateGraph(graphJson) {
    return $api(`${BASE}/validate-graph`, {
      method: 'POST',
      body: { graph_json: graphJson },
    })
  },

  /** CHỨC NĂNG: Lấy danh sách lịch sử phiên bản đã xuất bản của một quy trình. */
  listVersions(id, params = {}, opts = {}) {
    return $api(`${BASE}/${id}/versions`, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Khôi phục quy trình về một phiên bản bất biến cũ (`vN`). */
  rollbackVersion(id, version) {
    return $api(`${BASE}/${id}/versions/${version}/rollback`, {
      method: 'POST',
    })
  },

  /** CHỨC NĂNG: Lấy danh sách phiên chạy (`ai_workflow_runs`) của một quy trình. */
  listRuns(workflowId, params = {}, opts = {}) {
    return $api(`${BASE}/${workflowId}/runs`, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy chi tiết 1 phiên chạy kèm toàn bộ nhật ký bước (`steps`). */
  showRun(workflowId, runId, opts = {}) {
    return $api(`${BASE}/${workflowId}/runs/${runId}`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Gửi tin nhắn chạy thử Sandbox (`is_sandbox = true`) trên Canvas. */
  simulate(workflowId, payload = {}) {
    return $api(`${BASE}/${workflowId}/simulate`, {
      method: 'POST',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Tua nhanh đồng hồ Timeout trên phiên Sandbox để test nhánh nhắc khách. */
  simulateTimeout(workflowId, runId) {
    return $api(`${BASE}/${workflowId}/runs/${runId}/simulate-timeout`, {
      method: 'POST',
    })
  },

  /** CHỨC NĂNG: Duyệt hoặc từ chối phiên chạy đang đứng ở cổng `waiting_approval`. */
  approveRun(workflowId, runId, decision, note = '') {
    return $api(`${BASE}/${workflowId}/runs/${runId}/approve`, {
      method: 'POST',
      body: { decision, note: note || undefined },
    })
  },

  /** CHỨC NĂNG: Hủy thủ công một phiên chạy đang hoạt động. */
  cancelRun(workflowId, runId, reason = '') {
    return $api(`${BASE}/${workflowId}/runs/${runId}/cancel`, {
      method: 'POST',
      body: { reason: reason || undefined },
    })
  },

  /** CHỨC NĂNG: Chuyển thủ công một phiên chạy đang hoạt động sang nhân viên hỗ trợ. */
  escalateRun(workflowId, runId, reason = '') {
    return $api(`${BASE}/${workflowId}/runs/${runId}/escalate`, {
      method: 'POST',
      body: { reason: reason || undefined },
    })
  },

  /** CHỨC NĂNG: Lấy các phòng Điều hành có thể nhận kết quả của quy trình chạy theo lịch. */
  listScheduleRooms(opts = {}) {
    return $api(`${SCHEDULE_BASE}/rooms`, { signal: opts.signal })
  },

  /** CHỨC NĂNG: Kiểm tra lịch đang chọn và lấy các lần chạy tới. */
  previewSchedule(schedule, opts = {}) {
    return $api(`${SCHEDULE_BASE}/preview`, {
      method: 'POST',
      body: { schedule },
      signal: opts.signal,
    })
  },
}
