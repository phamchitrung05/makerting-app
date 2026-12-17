/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API cho module Kho hàng ký gửi (`CustomerStock`).
 * =====================================================================
 *
 * Bao bọc `$api` tới prefix `/v1/admin/customer-stock/stocks`, phục vụ
 * danh sách tùy chọn, phân trang danh sách và ngữ cảnh xuất hàng.
 *
 * CÁC HÀM TRONG FILE:
 * - options(opts): lấy danh sách enum trạng thái & loại biến động.
 * - list(params, opts): lấy danh sách phân trang + KPI tồn kho.
 * - dispatchContext(id, opts): lấy ngữ cảnh xuất hàng cho khách.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Tham số truy vấn kho hàng ký gửi.
 * - OUTPUT: Promise dữ liệu đã giải nén từ `BaseResponse`.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/customer-stock/stocks'

export const customerStockApi = {
  /**
   * CHỨC NĂNG: Lấy tùy chọn trạng thái và loại biến động kho ký gửi.
   * INPUT: opts ({ signal }). OUTPUT: Promise<Object>.
   */
  options(opts = {}) {
    return $api(`${BASE}/options`, {
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy danh sách hàng ký gửi phân trang kèm KPI tồn kho.
   * INPUT: params (Object), opts ({ signal }). OUTPUT: Promise<Object>.
   */
  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  /**
   * CHỨC NĂNG: Lấy đầy đủ ngữ cảnh Xuất hàng cho khách (khách, đơn nguồn, tồn kho & phí DV).
   * INPUT: id (number|string), opts ({ signal }). OUTPUT: Promise<Object>.
   */
  dispatchContext(id, opts = {}) {
    return $api(`${BASE}/${id}/dispatch-context`, {
      signal: opts.signal,
    })
  },
}
