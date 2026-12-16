/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API cho module Kho hàng ký gửi (`CustomerStock`).
 * =====================================================================
 *
 * Bao bọc `$api` tới prefix `/v1/admin/customer-stock/stocks`, phục vụ
 * danh sách, chi tiết sổ cái, kiểm kê điều chỉnh và cập nhật ghi chú.
 *
 * CÁC HÀM TRONG FILE:
 * - options(opts): lấy danh sách enum trạng thái & loại biến động.
 * - list(params, opts): lấy danh sách phân trang + KPI tồn kho.
 * - show(id, opts): lấy chi tiết 1 lô ký gửi kèm lịch sử biến động.
 * - adjust(id, payload): gửi yêu cầu kiểm kê điều chỉnh số lượng.
 * - updateNote(id, payload): cập nhật ghi chú bảo quản lô.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Tham số truy vấn hoặc payload điều chỉnh kho.
 * - OUTPUT: Promise dữ liệu đã giải nén từ `BaseResponse`.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/customer-stock/stocks'

export const customerStockApi = {
  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy tùy chọn trạng thái và loại biến động kho ký gửi.
   * =====================================================================
   *
   * INPUT: opts ({ signal }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi GET `/v1/admin/customer-stock/stocks/options`.
   * =====================================================================
   */
  options(opts = {}) {
    return $api(`${BASE}/options`, {
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy danh sách lô hàng ký gửi phân trang kèm KPI tồn kho.
   * =====================================================================
   *
   * INPUT: params (Object), opts ({ signal }).
   * OUTPUT: Promise<{ items: Array, itemsLength: number, summary_counts: Object }>.
   * SIDE EFFECT: Gọi GET `/v1/admin/customer-stock/stocks`.
   * =====================================================================
   */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy chi tiết một lô ký gửi kèm toàn bộ lịch sử sổ cái biến động.
   * =====================================================================
   *
   * INPUT: id (number|string), opts ({ signal }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi GET `/v1/admin/customer-stock/stocks/{id}`.
   * =====================================================================
   */
  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy đầy đủ ngữ cảnh Xuất hàng cho khách (khách, đơn nguồn, tồn kho & phí DV).
   * =====================================================================
   *
   * INPUT: id (number|string), opts ({ signal }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi GET `/v1/admin/customer-stock/stocks/{id}/dispatch-context`.
   * =====================================================================
   */
  dispatchContext(id, opts = {}) {
    return $api(`${BASE}/${id}/dispatch-context`, {
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Gửi yêu cầu kiểm kê điều chỉnh tăng/giảm tồn kho của lô.
   * =====================================================================
   *
   * INPUT: id (number|string), payload ({ qty_delta, note }).
   * OUTPUT: Promise<Object> (lô ký gửi sau điều chỉnh kèm sổ cái mới).
   * SIDE EFFECT: Gọi POST `/v1/admin/customer-stock/stocks/{id}/adjust`.
   * =====================================================================
   */
  adjust(id, payload) {
    return $api(`${BASE}/${id}/adjust`, {
      method: 'POST',
      body: payload,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Cập nhật ghi chú bảo quản / kệ chứa cho lô ký gửi.
   * =====================================================================
   *
   * INPUT: id (number|string), payload ({ note }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi PATCH `/v1/admin/customer-stock/stocks/{id}/note`.
   * =====================================================================
   */
  updateNote(id, payload) {
    return $api(`${BASE}/${id}/note`, {
      method: 'PATCH',
      body: payload,
    })
  },
}
