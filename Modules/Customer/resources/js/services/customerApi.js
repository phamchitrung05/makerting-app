/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API cho module Customer.
 * =====================================================================
 *
 * Bọc `$api` (tự gắn Bearer token và unwrap `BaseResponse.data`) cho toàn
 * bộ endpoint quản trị khách hàng và nhật ký chăm sóc:
 * - GET    /v1/admin/customer/customers/options              -> options()
 * - GET    /v1/admin/customer/customers                      -> list()
 * - GET    /v1/admin/customer/customers/{id}                 -> show()
 * - POST   /v1/admin/customer/customers                      -> create()
 * - PUT    /v1/admin/customer/customers/{id}                 -> update()
 * - DELETE /v1/admin/customer/customers/{id}                 -> remove()
 * - POST   /v1/admin/customer/customers/{id}/restore         -> restore()
 * - GET    /v1/admin/customer/customers/{id}/notes           -> notes()
 * - POST   /v1/admin/customer/customers/{id}/notes           -> createNote()
 * - PATCH  /v1/admin/customer/customers/{id}/notes/{note}/pin -> togglePinNote()
 * - DELETE /v1/admin/customer/customers/{id}/notes/{note}    -> deleteNote()
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : params / payload / customerId / noteId / AbortSignal.
 * - OUTPUT: Promise trả dữ liệu đã unwrap từ `BaseResponse`.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/customer/customers'

export const customerApi = {
  /**
   * CHỨC NĂNG: Lấy danh mục enum, nhân sự và nhóm kênh phục vụ bộ lọc & form.
   * INPUT: không. OUTPUT: Promise<Object>.
   */
  options() {
    return $api(`${BASE}/options`)
  },

  /**
   * CHỨC NĂNG: Lấy danh sách khách hàng phân trang kèm bộ lọc và status_counts.
   * INPUT: params (Object), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy chi tiết một khách hàng kèm danh sách nhật ký chăm sóc.
   * INPUT: id (number|string), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tạo mới hồ sơ khách hàng.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
   */
  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Cập nhật hồ sơ khách hàng.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
   */
  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Xóa mềm hồ sơ khách hàng.
   * INPUT: id (number|string). OUTPUT: Promise<void>.
   */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },

  /**
   * CHỨC NĂNG: Khôi phục hồ sơ khách hàng đã xóa mềm.
   * INPUT: id (number|string). OUTPUT: Promise<Object>.
   */
  restore(id) {
    return $api(`${BASE}/${id}/restore`, {
      method: 'POST',
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách nhật ký chăm sóc của khách hàng.
   * INPUT: customerId (number|string). OUTPUT: Promise<Array>.
   */
  notes(customerId) {
    return $api(`${BASE}/${customerId}/notes`)
  },

  /**
   * CHỨC NĂNG: Thêm một ghi chú chăm sóc mới cho khách hàng.
   * INPUT: customerId (number|string), payload ({ type, content, is_pinned }). OUTPUT: Promise<Object>.
   */
  createNote(customerId, payload) {
    return $api(`${BASE}/${customerId}/notes`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Ghim hoặc bỏ ghim một ghi chú chăm sóc.
   * INPUT: customerId (number|string), noteId (number|string). OUTPUT: Promise<Object>.
   */
  togglePinNote(customerId, noteId) {
    return $api(`${BASE}/${customerId}/notes/${noteId}/pin`, {
      method: 'PATCH',
    })
  },

  /**
   * CHỨC NĂNG: Xóa một ghi chú chăm sóc.
   * INPUT: customerId (number|string), noteId (number|string). OUTPUT: Promise<void>.
   */
  deleteNote(customerId, noteId) {
    return $api(`${BASE}/${customerId}/notes/${noteId}`, {
      method: 'DELETE',
    })
  },
}
