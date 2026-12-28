/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho toàn bộ endpoint Visual Style V2
 * (đa ảnh tham chiếu, crop, trùng lặp, khóa trường, tổng hợp Diff,
 * phát hành phiên bản bất biến & Rollback).
 * =====================================================================
 */
import { $api } from '@/utils/api'

const REF_BASE = '/v1/admin/visual-style/visual-references'
const STYLE_BASE = '/v1/admin/visual-style/styles'

export const visualStyleV2Api = {
  listReferences(params = {}) {
    return $api(REF_BASE, { method: 'GET', params })
  },

  createReference(payload) {
    return $api(REF_BASE, { method: 'POST', body: payload })
  },

  updateCrop(referenceId, payload) {
    return $api(`${REF_BASE}/${referenceId}/crop`, { method: 'PATCH', body: payload })
  },

  checkDuplicates(referenceId, maxHammingDistance = 8) {
    return $api(`${REF_BASE}/${referenceId}/duplicates`, {
      method: 'GET',
      params: { max_hamming_distance: maxHammingDistance },
    })
  },

  analyzeReference(referenceId, designType = null) {
    return $api(`${REF_BASE}/${referenceId}/analyze`, {
      method: 'POST',
      body: designType ? { design_type: designType } : {},
    })
  },

  listStyleReferences(styleId) {
    return $api(`${STYLE_BASE}/${styleId}/references`, { method: 'GET' })
  },

  attachReference(styleId, payload) {
    return $api(`${STYLE_BASE}/${styleId}/references`, { method: 'POST', body: payload })
  },

  detachReference(styleId, referenceId) {
    return $api(`${STYLE_BASE}/${styleId}/references/${referenceId}`, { method: 'DELETE' })
  },

  updateLocksAndPreset(styleId, payload) {
    return $api(`${STYLE_BASE}/${styleId}/locks`, { method: 'PATCH', body: payload })
  },

  aggregateDraft(styleId) {
    return $api(`${STYLE_BASE}/${styleId}/aggregate`, { method: 'POST' })
  },

  publish(styleId, payload = {}) {
    return $api(`${STYLE_BASE}/${styleId}/publish`, { method: 'POST', body: payload })
  },

  listVersions(styleId) {
    return $api(`${STYLE_BASE}/${styleId}/versions`, { method: 'GET' })
  },

  rollback(styleId, versionNumber, changeNote = null) {
    return $api(`${STYLE_BASE}/${styleId}/rollback/${versionNumber}`, {
      method: 'POST',
      body: changeNote ? { change_note: changeNote } : {},
    })
  },
}
