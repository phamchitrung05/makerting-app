/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API cho module Order.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/order/orders'

export const orderApi = {
  options(opts = {}) {
    return $api(`${BASE}/options`, {
      signal: opts.signal,
    })
  },

  lookupCustomers(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-customers`, {
      params,
      signal: opts.signal,
    })
  },

  lookupProducts(params = {}, opts = {}) {
    return $api(`${BASE}/lookup-products`, {
      params,
      signal: opts.signal,
    })
  },

  list(params = {}, opts = {}) {
    return $api(BASE, {
      params,
      signal: opts.signal,
    })
  },

  show(id, opts = {}) {
    return $api(`${BASE}/${id}`, {
      signal: opts.signal,
    })
  },

  create(payload) {
    return $api(BASE, {
      method: 'POST',
      body: payload,
    })
  },

  update(id, payload) {
    return $api(`${BASE}/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  updateStatus(id, payload) {
    return $api(`${BASE}/${id}/status`, {
      method: 'PATCH',
      body: payload,
    })
  },

  remove(id) {
    return $api(`${BASE}/${id}`, {
      method: 'DELETE',
    })
  },
}
