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
}
