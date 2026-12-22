/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi HTTP API Admin cho module Tồn kho (`Inventory`).
 * =====================================================================
 */
import { $api } from '@/utils/api'

const ITEMS_BASE = '/v1/admin/inventory/items'
const PRODUCTS_BASE = '/v1/admin/inventory/products'

export const inventoryApi = {
  options(opts = {}) {
    return $api(`${ITEMS_BASE}/options`, {
      signal: opts.signal,
    })
  },

  listProducts(params = {}, opts = {}) {
    return $api(PRODUCTS_BASE, {
      params,
      signal: opts.signal,
    })
  },

  getProductDetail(productId, params = {}, opts = {}) {
    return $api(`${PRODUCTS_BASE}/${productId}`, {
      params,
      signal: opts.signal,
    })
  },

  list(params = {}, opts = {}) {
    return $api(ITEMS_BASE, {
      params,
      signal: opts.signal,
    })
  },

  movements(itemId, params = {}, opts = {}) {
    return $api(`${ITEMS_BASE}/${itemId}/movements`, {
      params,
      signal: opts.signal,
    })
  },

  reservations(itemId, params = {}, opts = {}) {
    return $api(`${ITEMS_BASE}/${itemId}/reservations`, {
      params,
      signal: opts.signal,
    })
  },

  importStock(itemId, payload) {
    return $api(`${ITEMS_BASE}/${itemId}/import`, {
      method: 'POST',
      body: payload,
    })
  },

  bulkImportStock(payload) {
    return $api(`${ITEMS_BASE}/bulk-import`, {
      method: 'POST',
      body: payload,
    })
  },

  exportStock(itemId, payload) {
    return $api(`${ITEMS_BASE}/${itemId}/export`, {
      method: 'POST',
      body: payload,
    })
  },

  adjustStock(itemId, payload) {
    return $api(`${ITEMS_BASE}/${itemId}/adjust`, {
      method: 'POST',
      body: payload,
    })
  },

  updateThreshold(itemId, payload) {
    return $api(`${ITEMS_BASE}/${itemId}/threshold`, {
      method: 'PATCH',
      body: payload,
    })
  },
}
