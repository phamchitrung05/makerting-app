/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API Admin cho module Payment.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / lookupOrders() / lookupShipments().
 * - list() / show() / create() / update() / updateStatus() / remove().
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Tham số lọc và payload giao dịch thu/hoàn tiền.
 * - OUTPUT: Promise dữ liệu từ `/api/v1/admin/payment/payments`.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/payment/payments'

export const paymentApi = {
  /**
   * CHỨC NĂNG: Lấy tùy chọn loại giao dịch, phương thức và trạng thái.
   * INPUT: opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  options(opts = {}) {
    return $api(`${BASE}/options`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tìm đơn hàng kèm số tiền còn phải thu cho form ghi nhận thanh toán.
   * INPUT: params ({ q?, customer_id? }), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  lookupOrders(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-orders`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách đợt giao hàng theo đơn / khách hàng để gắn thu COD.
   * INPUT: params ({ order_id?, customer_id? }), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  lookupShipments(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-shipments`, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách giao dịch thanh toán phân trang & KPI.
   * INPUT: params (bộ lọc), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy chi tiết một giao dịch thanh toán.
   * INPUT: id (number|string), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Tạo mới giao dịch thanh toán / hoàn tiền.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
   */
  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Cập nhật giao dịch thanh toán.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
   */
  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Chuyển nhanh trạng thái đối soát giao dịch (`pending`/`confirmed`/`cancelled`).
   * INPUT: id (number|string), payload ({ status, note? }). OUTPUT: Promise<Object>.
   */
  updateStatus(id, payload) {
    return $api(`${BASE}/${id}/status`, {
      method: 'PATCH',
      body: payload,
    })
  },

  /**
   * CHỨC NĂNG: Xóa mềm giao dịch thanh toán & đồng bộ lại công nợ đơn hàng.
   * INPUT: id (number|string). OUTPUT: Promise<null>.
   */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },
}
