/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API thuần cho module Order.
 * =====================================================================
 *
 * Bọc `$api` (đã tự động gắn token và unwrap envelope `data`) cho toàn bộ
 * endpoint dưới `/v1/admin/order/orders`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options / lookupCustomers / lookupProducts / list / show / create / update / updateStatus / remove.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Tham số query, ID bản ghi, payload đơn hàng và optional `AbortSignal`.
 * - OUTPUT: Promise trả dữ liệu đã unwrap từ `BaseResponse`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/order/orders'

export const orderApi = {
  /** CHỨC NĂNG: Lấy danh mục options enum. INPUT: opts. OUTPUT: Promise<Object>. */
  options(opts = {}) {
    return $api(`${BASE}/options`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Tra cứu danh mục phương thức vận chuyển & tài xế cho form Order. INPUT: params, opts. OUTPUT: Promise<Object>. */
  lookupShipping(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-shipping`, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Tra cứu khách hàng CRM cho selector. INPUT: params, opts. OUTPUT: Promise<Object>. */
  lookupCustomers(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-customers`, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Tra cứu sản phẩm + SKU cho bảng items. INPUT: params, opts. OUTPUT: Promise<Object>. */
  lookupProducts(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-products`, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy danh sách đơn hàng phân trang & lọc. INPUT: params, opts. OUTPUT: Promise<Object>. */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy chi tiết một đơn hàng theo ID. INPUT: id, opts. OUTPUT: Promise<Object>. */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy HTML trang in A4 của đơn hàng. INPUT: id, opts. OUTPUT: Promise<Object>. */
  printOrder(id, opts = {}) {
    return $api(`${BASE}/${id}/print`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Cấp Signed URL trang in A4 gộp cho nhiều đơn hàng. INPUT: ids, opts. OUTPUT: Promise<Object>. */
  printBatch(ids = [], opts = {}) {
    return $api(`${BASE}/print-batch`, {
      method: 'POST',
      body: { ids },
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Tạo đơn hàng mới. INPUT: payload. OUTPUT: Promise<Object>. */
  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Cập nhật toàn bộ đơn hàng. INPUT: id, payload. OUTPUT: Promise<Object>. */
  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Chuyển nhanh trạng thái đơn/thanh toán. INPUT: id, payload. OUTPUT: Promise<Object>. */
  updateStatus(id, payload) {
    return $api(`${BASE}/${id}/status`, {
      method: 'PATCH',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Cập nhật riêng danh sách tệp đính kèm đơn hàng. INPUT: id, attachmentMediaIds. OUTPUT: Promise<Object>. */
  updateAttachments(id, attachmentMediaIds = []) {
    return $api(`${BASE}/${id}/attachments`, {
      method: 'PATCH',
      body: { attachment_media_ids: attachmentMediaIds },
    })
  },

  /** CHỨC NĂNG: Xác nhận thu toàn bộ phần tiền còn lại của đơn đã hoàn thành. INPUT: id, payload. OUTPUT: Promise<Object>. */
  collectWorkflowPayment(id, payload = {}) {
    return $api(`${BASE}/${id}/workflow/collect-payment`, {
      method: 'POST',
      body: payload,
    })
  },

  /** CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần đã hoàn thành. INPUT: id. OUTPUT: Promise<Object>. */
  confirmWorkflowDelivery(id) {
    return $api(`${BASE}/${id}/workflow/confirm-delivery`, {
      method: 'POST',
    })
  },

  /** CHỨC NĂNG: Lấy danh sách giao dịch thanh toán gắn với đơn hàng (cross-module đọc an toàn). INPUT: orderId, opts. OUTPUT: Promise<Object>. */
  listOrderPayments(orderId, opts = {}) {
    return $api('/v1/admin/payment/payments', {
      params: { order_id: orderId, itemsPerPage: 50 },
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Lấy danh sách phiếu giao hàng gắn với đơn hàng (cross-module đọc an toàn). INPUT: orderId, opts. OUTPUT: Promise<Object>. */
  listOrderShipments(orderId, opts = {}) {
    return $api('/v1/admin/shipping/shipments', {
      params: { order_id: orderId, itemsPerPage: 50 },
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Xóa mềm đơn hàng. INPUT: id. OUTPUT: Promise<void>. */
  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },
}
