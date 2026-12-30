/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho Kho Chất liệu Thiết kế 5 Ngăn &
 * Tích hợp Pinterest API v5 OAuth2 (`visualIngredientApi`).
 * =====================================================================
 */
/* eslint-disable camelcase */
import { $api } from '@/utils/api'

const ING_BASE = '/v1/admin/visual-style/ingredients'
const PIN_BASE = '/v1/admin/visual-style/pinterest'

export const visualIngredientApi = {
  list(params = {}) {
    return $api(ING_BASE, { method: 'GET', params })
  },

  storeBatch(payload) {
    return $api(`${ING_BASE}/batch`, { method: 'POST', body: payload })
  },

  update(referenceId, payload) {
    return $api(`${ING_BASE}/${referenceId}`, { method: 'PATCH', body: payload })
  },

  ingestApprovedOrder(payload) {
    return $api(`${ING_BASE}/approved-order`, { method: 'POST', body: payload })
  },

  createDraftStyle(referenceId, payload = {}) {
    return $api(`${ING_BASE}/${referenceId}/draft-style`, { method: 'POST', body: payload })
  },

  batchAnalyze(payload) {
    return $api(`${ING_BASE}/batch-analyze`, { method: 'POST', body: payload })
  },

  searchTopic(payload) {
    return $api(`${ING_BASE}/discover/search`, { method: 'POST', body: payload })
  },

  searchSimilar(payload) {
    return $api(`${ING_BASE}/discover/similar`, { method: 'POST', body: payload })
  },

  importSelected(payload) {
    return $api(`${ING_BASE}/discover/import`, { method: 'POST', body: payload })
  },

  pinterestStatus() {
    return $api(`${PIN_BASE}/status`, { method: 'GET' })
  },

  pinterestTest(payload) {
    return $api(`${PIN_BASE}/test`, { method: 'POST', body: payload })
  },

  pinterestAuthorizeUrl(returnPath = '/admin/visual-style/ingredients?tab=pinterest') {
    return $api(`${PIN_BASE}/authorize-url`, {
      method: 'GET',
      params: { return_path: returnPath },
    })
  },

  pinterestDisconnect() {
    return $api(`${PIN_BASE}/disconnect`, { method: 'POST' })
  },

  listBoards(refresh = false) {
    return $api(`${PIN_BASE}/boards`, {
      method: 'GET',
      params: refresh ? { refresh: 1 } : {},
    })
  },

  refreshBoards() {
    return $api(`${PIN_BASE}/boards/refresh`, { method: 'POST' })
  },

  updateBoard(boardId, payload) {
    return $api(`${PIN_BASE}/boards/${boardId}`, { method: 'PATCH', body: payload })
  },

  listBoardPins(boardId, params = {}) {
    return $api(`${PIN_BASE}/boards/${boardId}/pins`, { method: 'GET', params })
  },

  syncBoard(boardId, maxPins = null) {
    return $api(`${PIN_BASE}/boards/${boardId}/sync`, {
      method: 'POST',
      body: maxPins ? { max_pins: maxPins } : {},
    })
  },
}
