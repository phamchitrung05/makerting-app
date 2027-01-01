/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho Kho Chất liệu Thiết kế, bảng màu &
 * Tích hợp Pinterest API v5 OAuth2 (`visualIngredientApi`).
 * CÁC HÀM/METHOD TRONG FILE:
 * - list, storeBatch, update, ingestApprovedOrder, createDraftStyle, batchAnalyze: quản lý kho.
 * - previewPalette, paletteHarmonies, createPalette, updatePalette: đọc, phối và lưu bảng màu.
 * - searchTopic, searchSimilar, importSelected: tìm và nhập chất liệu.
 * - pinterestStatus, pinterestTest, pinterestAuthorizeUrl, pinterestDisconnect: kết nối.
 * - listBoards, refreshBoards, updateBoard, listBoardPins, syncBoard: quản lý bảng Pinterest.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và nội dung gửi lên → Promise từ $api.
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

  /** CHỨC NĂNG: Xem thử màu. INPUT: Một nguồn duy nhất. OUTPUT: Màu, vai trò và tên gợi ý. */
  previewPalette(payload) {
    return $api(`${ING_BASE}/palettes/preview`, { method: 'POST', body: payload })
  },

  /** CHỨC NĂNG: Xem các kiểu phối. INPUT: Màu gốc, cặp màu tùy chọn và tín hiệu hủy. OUTPUT: Gợi ý phối màu. */
  paletteHarmonies(payload, signal) {
    return $api(`${ING_BASE}/palettes/harmonies`, { method: 'POST', body: payload, signal })
  },

  /** CHỨC NĂNG: Tạo bảng màu. INPUT: Màu đã chọn và nguồn ảnh nếu có. OUTPUT: Cờ tạo mới và chất liệu. */
  createPalette(payload) {
    return $api(`${ING_BASE}/palettes`, { method: 'POST', body: payload })
  },

  /** CHỨC NĂNG: Lưu thay đổi. INPUT: Mã bảng, màu và thông tin sửa. OUTPUT: Chất liệu đã cập nhật. */
  updatePalette(referenceId, payload) {
    return $api(`${ING_BASE}/${referenceId}/palette`, { method: 'PUT', body: payload })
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
