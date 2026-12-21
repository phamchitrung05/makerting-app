/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API quản lý & đồng bộ Skill AI Agent
 * trong `Modules/AiAgentStudio` (`aiSkillApi.js`).
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/ai-agent-studio/skills'

export const aiSkillApi = {
  /** Danh sách Skills phân trang + bộ lọc (`search`, `module_scope`, `is_active`). */
  list(params = {}, opts = {}) {
    return $api(BASE, { params, ...opts })
  },

  /** Danh sách Skills active gom nhóm để gắn cho Agent. */
  options(params = {}, opts = {}) {
    return $api(`${BASE}/options`, { params, ...opts })
  },

  /** Chi tiết 1 Skill theo ID. */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, opts)
  },

  /** Tạo mới Skill tùy chỉnh. */
  create(payload) {
    return $api(BASE, { method: 'POST', body: payload })
  },

  /** Cập nhật thông tin & instructions của Skill. */
  update(id, payload) {
    return $api(`${BASE}/${id}`, { method: 'PUT', body: payload })
  },

  /** Xóa Skill tùy chỉnh (không xóa Skill hệ thống). */
  remove(id) {
    return $api(`${BASE}/${id}`, { method: 'DELETE' })
  },

  /** Đồng bộ Skill hệ thống từ AgentSkillRegistry vào DB. */
  sync(overwrite = false) {
    return $api(`${BASE}/sync`, {
      method: 'POST',
      body: { overwrite },
    })
  },

  /** Kiểm tra hợp lệ ngữ nghĩa của `dependencies_json` (Tool/Resource/Condition/Cycle). */
  validateDependencies(payload) {
    return $api(`${BASE}/validate`, {
      method: 'POST',
      body: payload,
    })
  },

  /** Phân tích tác động trước khi gỡ Tool/Resource hoặc tắt Skill dùng chung. */
  previewImpact(payload) {
    return $api(`${BASE}/impact`, {
      method: 'POST',
      body: payload,
    })
  },

  /** Tính trạng thái sẵn sàng (Readiness) toàn bộ Skill đang gắn trên 1 Agent. */
  agentSkillReadiness(agentId, checkUserPermissions = false) {
    return $api(`/v1/admin/ai-agent-studio/agents/${agentId}/skills/readiness`, {
      params: checkUserPermissions ? { check_user_permissions: 1 } : undefined, // eslint-disable-line camelcase
    })
  },

  /** Danh sách các bản snapshot phiên bản của 1 Skill. */
  listVersions(skillId, limit = 50) {
    return $api(`${BASE}/${skillId}/versions`, {
      params: { limit },
    })
  },

  /** Khôi phục Skill về phiên bản đã chọn (không đổi quyền Tool của Agent). */
  rollback(skillId, version) {
    return $api(`${BASE}/${skillId}/rollback/${version}`, {
      method: 'POST',
    })
  },
}
