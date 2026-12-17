/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API Admin cho module Shipping.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / lookupCustomers() / lookupOrders() / lookupContext().
 * - list() / show() / create() / update() / updateStatus() / remove().
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Tham số lọc và payload tạo/cập nhật phiếu giao hàng.
 * - OUTPUT: Promise dữ liệu từ `/api/v1/admin/shipping/shipments`.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/shipping/shipments'

export const shippingApi = {
  /**
   * CHỨC NĂNG: Lấy tùy chọn loại phiếu, trạng thái và hình thức vận chuyển.
   * INPUT: opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  options(opts = {}) {
    return $api(`${BASE}/options`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tìm kiếm khách hàng cho dropdown tạo phiếu.
   * INPUT: params ({ q? }), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  lookupCustomers(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-customers`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tìm kiếm đơn hàng (ưu tiên theo khách hàng đang chọn).
   * INPUT: params ({ q?, customer_id? }), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  lookupOrders(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-orders`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Nạp dữ liệu ngữ cảnh tạo phiếu từ `customer_id`, `order_id`, hoặc `stock_id`.
   * INPUT: params ({ customer_id?, order_id?, stock_id? }), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  lookupContext(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-context`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách phiếu giao hàng phân trang và KPI.
   * INPUT: params (bộ lọc), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy chi tiết một phiếu giao hàng.
   * INPUT: id (number|string), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tạo mới phiếu giao hàng.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
   */
  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Cập nhật thông tin phiếu giao hàng.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
   */
  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Chuyển nhanh trạng thái phiếu giao (kích hoạt trừ/hoàn kho ký gửi).
   * INPUT: id (number|string), payload ({ status, note?, carrier_name?, tracking_code? }). OUTPUT: Promise<Object>.
   */
  updateStatus(id, payload) {
    return $api(`${BASE}/${id}/status`, {
      method: 'PATCH',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Xóa mềm phiếu giao hàng (tự hoàn kho nếu phiếu đã xuất).
   * INPUT: id (number|string). OUTPUT: Promise<null>.
   */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },

  /** CHỨC NĂNG: Lấy danh sách phương thức vận chuyển động. INPUT: params, opts. OUTPUT: Promise<Object>. */
  listMethods(params = {}, opts = {}) {
    return $api('/v1/admin/shipping/methods', { params, signal: opts.signal })
  },

  /** CHỨC NĂNG: Cập nhật phương thức vận chuyển cố định. INPUT: id, payload. OUTPUT: Promise<Object>. */
  updateMethod(id, payload) {
    return $api(`/v1/admin/shipping/methods/${id}`, { method: 'PUT', body: payload })
  },

  /** CHỨC NĂNG: Lấy danh sách tài xế / nhà xe. INPUT: params, opts. OUTPUT: Promise<Object>. */
  listDrivers(params = {}, opts = {}) {
    return $api('/v1/admin/shipping/drivers', { params, signal: opts.signal })
  },

  /** CHỨC NĂNG: Tạo mới tài xế / nhà xe. INPUT: payload. OUTPUT: Promise<Object>. */
  createDriver(payload) {
    return $api('/v1/admin/shipping/drivers', { method: 'POST', body: payload })
  },

  /** CHỨC NĂNG: Cập nhật hồ sơ tài xế / nhà xe. INPUT: id, payload. OUTPUT: Promise<Object>. */
  updateDriver(id, payload) {
    return $api(`/v1/admin/shipping/drivers/${id}`, { method: 'PUT', body: payload })
  },

  /** CHỨC NĂNG: Xóa mềm tài xế / nhà xe. INPUT: id. OUTPUT: Promise<null>. */
  removeDriver(id) {
    return $api(`/v1/admin/shipping/drivers/${id}`, { method: 'DELETE' })
  },
}
