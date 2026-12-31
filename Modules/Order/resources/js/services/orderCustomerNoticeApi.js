/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API cho tin báo khách của đơn hàng.
 * =====================================================================
 *
 * Bọc `$api` (đã tự động gắn token và bóc lớp `data` của `BaseResponse`)
 * cho các endpoint quản lý tin báo khách và tra cứu đoạn chat của khách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - listByOrder(orderId, opts): lấy danh sách tin báo khách theo đơn hàng.
 * - listByConversation(conversationId, opts): lấy danh sách tin báo theo hội thoại.
 * - send(id, opts): gửi (hoặc gửi lại) một tin báo khách.
 * - cancel(id, opts): hủy một tin báo khách đang chờ gửi.
 * - listCustomerConversations(params, opts): lấy danh sách đoạn chat của khách hàng.
 * - getDebtAlertStatus(opts): lấy trạng thái nơi nhận tin báo nợ cho chủ shop.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : ID đơn hàng, ID hội thoại, ID tin báo, tham số tra cứu và `AbortSignal`.
 * - OUTPUT: Promise trả dữ liệu đã bóc lớp `data` từ API.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { $api } from '@/utils/api'

const NOTICES_BASE = '/v1/admin/order/customer-notices'
const CONVERSATIONS_BASE = '/v1/admin/order/customer-conversations'
const DEBT_ALERTS_BASE = '/v1/admin/order/debt-alerts'

export const orderCustomerNoticeApi = {
  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy danh sách tin báo khách gắn với một đơn hàng.
   * =====================================================================
   * INPUT : orderId (number|string), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array<Object> }>.
   * SIDE EFFECT: Gửi request GET tới API.
   * =====================================================================
   */
  listByOrder(orderId, opts = {}) {
    return $api(NOTICES_BASE, {
      params: { order_id: orderId },
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy danh sách tin báo đơn hàng gắn với một đoạn chat.
   * =====================================================================
   * INPUT : conversationId (number|string), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array<Object> }>.
   * SIDE EFFECT: Gửi request GET tới API.
   * =====================================================================
   */
  listByConversation(conversationId, opts = {}) {
    return $api(NOTICES_BASE, {
      params: { conversation_id: conversationId },
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Gửi hoặc gửi lại một tin báo khách tới đoạn chat đã liên kết.
   * =====================================================================
   * INPUT : id (number|string), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<Object> (bản ghi notice sau khi cập nhật).
   * SIDE EFFECT: Gửi request POST kích hoạt gửi tin thật cho khách.
   * =====================================================================
   */
  send(id, opts = {}) {
    return $api(`${NOTICES_BASE}/${id}/send`, {
      method: 'POST',
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Hủy một tin báo khách đang chờ gửi hoặc đang lên lịch.
   * =====================================================================
   * INPUT : id (number|string), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<Object> (bản ghi notice sau khi cập nhật).
   * SIDE EFFECT: Gửi request POST hủy tin báo.
   * =====================================================================
   */
  cancel(id, opts = {}) {
    return $api(`${NOTICES_BASE}/${id}/cancel`, {
      method: 'POST',
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy danh sách đoạn chat của khách hàng để gắn vào đơn hàng.
   * =====================================================================
   * INPUT : params ({ customer_id, conversation_id? }), opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array<Object>, current: Object|null }>.
   * SIDE EFFECT: Gửi request GET tới API.
   * =====================================================================
   */
  listCustomerConversations(params = {}, opts = {}) {
    const query = {}

    if (params.customer_id !== undefined && params.customer_id !== null && params.customer_id !== '')
      query.customer_id = params.customer_id

    if (params.conversation_id !== undefined && params.conversation_id !== null && params.conversation_id !== '')
      query.conversation_id = params.conversation_id

    return $api(CONVERSATIONS_BASE, {
      params: query,
      signal: opts.signal,
    })
  },

  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy trạng thái phòng nhận tin báo nợ cho chủ shop.
   * =====================================================================
   * INPUT : opts ({ signal?: AbortSignal }).
   * OUTPUT: Promise<{ room_available: boolean, room_label: string|null, due_count: number }>.
   * SIDE EFFECT: Gửi request GET tới API.
   * =====================================================================
   */
  getDebtAlertStatus(opts = {}) {
    return $api(`${DEBT_ALERTS_BASE}/status`, {
      signal: opts.signal,
    })
  },
}
