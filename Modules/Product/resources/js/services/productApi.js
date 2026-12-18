/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API cho module Product.
 * =====================================================================
 *
 * Bọc `$api` (tự gắn Bearer token và unwrap `BaseResponse.data`) cho các
 * endpoint quản trị bảng `products`:
 * - GET    /v1/admin/product/products/options -> options()
 * - GET    /v1/admin/product/products         -> list()
 * - GET    /v1/admin/product/products/{id}    -> show()
 * - POST   /v1/admin/product/products         -> create()
 * - PUT    /v1/admin/product/products/{id}    -> update()
 * - DELETE /v1/admin/product/products/{id}    -> remove()
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : params / payload / id / AbortSignal.
 * - OUTPUT: Promise trả dữ liệu đã unwrap từ `BaseResponse`.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/product/products'
const SERVICE_BASE = '/v1/admin/product/services'

export const productApi = {
  /**
   * CHỨC NĂNG: Lấy tùy chọn trạng thái và danh mục thuộc scope `product`.
   * INPUT: opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  options(opts = {}) {
    return $api(`${BASE}/options`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách sản phẩm phân trang kèm bộ lọc và `status_counts`.
   * INPUT: params (Object), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy chi tiết một sản phẩm theo `id`.
   * INPUT: id (number|string), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tạo mới sản phẩm.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
   */
  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Cập nhật thông tin sản phẩm.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
   */
  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Xóa mềm sản phẩm khỏi hệ thống.
   * INPUT: id (number|string). OUTPUT: Promise<void>.
   */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },
}

export const productServiceApi = {
  /** CHỨC NĂNG: Lấy danh sách danh mục sản phẩm áp dụng cho dịch vụ. */
  options(opts = {}) {
    return $api(`${SERVICE_BASE}/options`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy danh sách dịch vụ phân trang kèm bộ lọc & KPI stats. */
  list(params = {}, opts = {}) {
    return $api(SERVICE_BASE, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Tạo mới loại hình dịch vụ. */
  create(payload) {
    return $api(SERVICE_BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Cập nhật loại hình dịch vụ. */
  update(id, payload) {
    return $api(`${SERVICE_BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Xóa mềm loại hình dịch vụ. */
  remove(id) {
    return $api(`${SERVICE_BASE}/${id}`, {
      method: 'DELETE',
    })
  },
}
