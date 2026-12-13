/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API Kho Tri thức chung `AiAgentStudio`.
 * =====================================================================
 * Bọc `$api` (tự unwrap `BaseResponse.data`) cho các endpoint:
 * - GET    /v1/admin/ai-agent-studio/knowledge                -> list()
 * - GET    /v1/admin/ai-agent-studio/knowledge/options        -> options()
 * - GET    /v1/admin/ai-agent-studio/knowledge/{id}           -> show()
 * - POST   /v1/admin/ai-agent-studio/knowledge                -> create()
 * - PATCH  /v1/admin/ai-agent-studio/knowledge/{id}           -> update()
 * - POST   /v1/admin/ai-agent-studio/knowledge/{id}/approve   -> approve()
 * - POST   /v1/admin/ai-agent-studio/knowledge/{id}/unapprove -> unapprove()
 * - DELETE /v1/admin/ai-agent-studio/knowledge/{id}           -> remove()
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/ai-agent-studio/knowledge'

export const aiKnowledgeApi = {
  /**
   * CHỨC NĂNG: Lấy danh sách tri thức phân trang kèm bộ lọc đa chiều.
   */
  list(params = {}, opts = {}) {
    return $api(BASE, { params, ...opts })
  },

  /**
   * CHỨC NĂNG: Lấy options domains, types, source_types & summary KPI.
   */
  options(opts = {}) {
    return $api(`${BASE}/options`, opts)
  },

  /**
   * CHỨC NĂNG: Lấy chi tiết 1 mục tri thức theo ID.
   */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, opts)
  },

  /**
   * CHỨC NĂNG: Tạo mới mục tri thức (từ form Quản trị hoặc Sandbox Lưu nhanh).
   */
  create(payload) {
    return $api(BASE, { method: 'POST', body: payload })
  },

  /**
   * CHỨC NĂNG: Cập nhật một mục tri thức theo ID.
   */
  update(id, payload) {
    return $api(`${BASE}/${id}`, { method: 'PATCH', body: payload })
  },

  /**
   * CHỨC NĂNG: Duyệt mục tri thức 1 chạm.
   */
  approve(id) {
    return $api(`${BASE}/${id}/approve`, { method: 'POST' })
  },

  /**
   * CHỨC NĂNG: Bỏ duyệt mục tri thức (tạm ngưng áp dụng).
   */
  unapprove(id) {
    return $api(`${BASE}/${id}/unapprove`, { method: 'POST' })
  },

  /**
   * CHỨC NĂNG: Xóa cứng hoặc tắt mềm (`soft: true`) mục tri thức.
   */
  remove(id, { soft = false } = {}) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
      params: soft ? { soft: 1 } : undefined,
    })
  },
}
