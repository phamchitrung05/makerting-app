/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API cho module Customer.
 * =====================================================================
 *
 * Bọc `$api` (tự gắn Bearer token và unwrap `BaseResponse.data`) cho các
 * endpoint quản trị bảng `customers` (8 cột chuẩn hóa):
 * - GET    /v1/admin/customer/customers      -> list()
 * - GET    /v1/admin/customer/customers/{id} -> show()
 * - POST   /v1/admin/customer/customers      -> create()
 * - PUT    /v1/admin/customer/customers/{id} -> update()
 * - DELETE /v1/admin/customer/customers/{id} -> remove()
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : params / payload / id / AbortSignal.
 * - OUTPUT: Promise trả dữ liệu đã unwrap từ `BaseResponse`.
 * =====================================================================
 */
import { $api } from '@/utils/api'
import { mediaApi } from '@modules/Media/resources/js/services/mediaApi'

const BASE = '/v1/admin/customer/customers'

export const customerApi = {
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
   * CHỨC NĂNG: Lấy chi tiết một khách hàng theo `id`.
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
   * CHỨC NĂNG: Tải tệp ảnh đại diện khách hàng lên thư viện Media (`folder = 'customers'`, `visibility = 'public'`).
   * INPUT: file (File), title (string). OUTPUT: Promise<Object> (MediaAsset vừa tạo).
   */
  uploadAvatar(file, title = '') {
    return mediaApi.upload(file, {
      folder: 'customers',
      visibility: 'public',
      'allowed_kinds': ['image'], // eslint-disable-line camelcase
      title: String(title || file?.name || 'Ảnh đại diện khách hàng').slice(0, 191),
    })
  },

  /**
   * CHỨC NĂNG: Xóa hồ sơ khách hàng khỏi bảng `customers`.
   * INPUT: id (number|string). OUTPUT: Promise<void>.
   */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },
}
