/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API quản lý & chạy thử AI Agent
 * trong `Modules/AiAgentStudio` (`aiAgentApi.js`).
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/ai-agent-studio'

export const aiAgentApi = {
  /** Danh sách AI Agent phân trang + bộ lọc. */
  list(params = {}, opts = {}) {
    return $api(`${BASE}/agents`, { params, ...opts })
  },

  /** Options Agents active, module_scopes, knowledge_domains & KPI summary. */
  options(params = {}, opts = {}) {
    return $api(`${BASE}/agents/options`, { params, ...opts })
  },

  /** Danh sách Tools đã đăng ký trong AgentToolRegistry. */
  tools(opts = {}) {
    return $api(`${BASE}/tools`, opts)
  },

  /** Danh sách nguồn dữ liệu (Queryable Entities) dùng cho `studio.query_data`. */
  queryEntities(opts = {}) {
    return $api(`${BASE}/query-entities`, opts)
  },

  /** Chi tiết schema 1 nguồn dữ liệu theo khóa `key`. */
  queryEntityDetail(key, opts = {}) {
    return $api(`${BASE}/query-entities/${encodeURIComponent(key)}`, opts)
  },

  /** Chạy thử chỉ đọc (`query` hoặc `aggregate`) trên 1 nguồn dữ liệu. */
  previewQueryEntity(key, payload = {}) {
    return $api(`${BASE}/query-entities/${encodeURIComponent(key)}/preview`, {
      method: 'POST',
      body: payload,
    })
  },

  /** Danh sách Skills active để gắn cho Agent. */
  skillOptions(params = {}, opts = {}) {
    return $api(`${BASE}/skills/options`, { params, ...opts })
  },

  /** Chi tiết 1 Agent theo ID. */
  show(id, opts = {}) {
    return $api(`${BASE}/agents/${id}`, opts)
  },

  /** Tạo mới AI Agent. */
  create(payload) {
    return $api(`${BASE}/agents`, { method: 'POST', body: payload })
  },

  /** Cập nhật cấu hình AI Agent. */
  update(id, payload) {
    return $api(`${BASE}/agents/${id}`, { method: 'PUT', body: payload })
  },

  /** Xóa Agent custom. */
  remove(id) {
    return $api(`${BASE}/agents/${id}`, { method: 'DELETE' })
  },

  /** Nhân bản nhanh 1 Agent. */
  duplicate(id) {
    return $api(`${BASE}/agents/${id}/duplicate`, { method: 'POST' })
  },

  /** Đồng bộ Agent & Skill preset hệ thống. */
  syncPresets(overwrite = false) {
    return $api(`${BASE}/agents/sync-presets`, {
      method: 'POST',
      body: { overwrite },
    })
  },

  /** Chạy thử AI Agent (`mode: 'sync' | 'async'`). */
  run(id, payload) {
    return $api(`${BASE}/agents/${id}/run`, { method: 'POST', body: payload })
  },

  /** Lịch sử các lượt chạy của 1 Agent. */
  executions(id, params = {}, opts = {}) {
    return $api(`${BASE}/agents/${id}/executions`, { params, ...opts })
  },

  /** Chi tiết 1 lượt chạy kèm `compiled_prompt_json` đầy đủ. */
  executionDetail(identifier, opts = {}) {
    return $api(`${BASE}/executions/${encodeURIComponent(identifier)}`, opts)
  },
}
