/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho tính năng Phối đa phương án & chốt gu
 * (`visualExplorationApi`).
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - list(params, opts): Lấy danh sách các bộ phương án gần đây.
 * - plan(payload): Lập công thức nhiều phương án (không tạo ảnh).
 * - show(id, opts): Lấy chi tiết một bộ phương án theo ID.
 * - generate(id, payload): Gửi yêu cầu tạo ảnh cho các phương án đã chọn.
 * - select(id, payload): Chốt phương án và ghi nhận góp ý / phần mượn.
 * - tasteProfile(customerId, opts): Lấy hồ sơ gu đã nhớ của khách hàng.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/visual-style'

export const visualExplorationApi = {
  /**
   * CHỨC NĂNG: Lấy danh sách các bộ phương án gần đây theo bộ lọc.
   * INPUT : params ({ case_id?, customer_id?, per_page? }), opts ({ signal? }).
   * OUTPUT: Promise<{ items: Array, total: number }>.
   */
  list(params = {}, opts = {}) {
    return $api(`${BASE}/explorations`, {
      method: 'GET',
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lập công thức bộ phương án mới từ yêu cầu của khách (chưa tạo ảnh).
   * INPUT : payload (Object).
   * OUTPUT: Promise<{ pack: Object }>.
   */
  plan(payload) {
    return $api(`${BASE}/explorations/plan`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Lấy chi tiết một bộ phương án và danh sách mẫu con.
   * INPUT : id (number|string), opts ({ signal? }).
   * OUTPUT: Promise<{ pack: Object }>.
   */
  show(id, opts = {}) {
    return $api(`${BASE}/explorations/${id}`, {
      method: 'GET',
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Gửi yêu cầu tạo ảnh cho danh sách mẫu đã chọn trong bộ.
   * INPUT : id (number|string), payload ({ variant_ids: Array<number> }).
   * OUTPUT: Promise<{ pack: Object, task_run_id: number|string|null }>.
   */
  generate(id, payload) {
    return $api(`${BASE}/explorations/${id}/generate`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Chốt một phương án trong bộ kèm góp ý và phần mượn từ mẫu khác.
   * INPUT : id (number|string), payload ({ variant_id, feedback?, hybrid_sections? }).
   * OUTPUT: Promise<{ pack: Object }>.
   */
  select(id, payload) {
    return $api(`${BASE}/explorations/${id}/select`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Lấy hồ sơ gu thiết kế đã nhớ của khách hàng.
   * INPUT : customerId (number|string), opts ({ signal? }).
   * OUTPUT: Promise<{ profile: Object|null }>.
   */
  tasteProfile(customerId, opts = {}) {
    return $api(`${BASE}/customers/${customerId}/taste-profile`, {
      method: 'GET',
      signal: opts.signal,
    })
  },
}
