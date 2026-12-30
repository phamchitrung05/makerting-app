/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho toàn bộ endpoint Visual Style V2
 * (đa ảnh tham chiếu, crop, trùng lặp, khóa trường, tổng hợp Diff,
 * phát hành phiên bản bất biến & Rollback).
 * =====================================================================
 */
/* eslint-disable camelcase */
import { $api } from '@/utils/api'

const REF_BASE = '/v1/admin/visual-style/visual-references'
const STYLE_BASE = '/v1/admin/visual-style/styles'
const MATCH_BASE = '/v1/admin/visual-style/visual-matches'
const POLICY_BASE = '/v1/admin/visual-style/agent-policies'
const PROPOSAL_BASE = '/v1/admin/visual-style/variant-proposals'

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

  revokeReference(referenceId, reason = null) {
    return $api(`${REF_BASE}/${referenceId}/revoke`, { method: 'POST', body: { reason } })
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

  matchStyles(payload) {
    return $api(`${STYLE_BASE}/match`, { method: 'POST', body: payload })
  },

  resolveMix(payload) {
    return $api(`${STYLE_BASE}/mix/resolve`, { method: 'POST', body: payload })
  },

  listMixesByCase(caseId) {
    return $api(`${STYLE_BASE}/mixes/${encodeURIComponent(caseId)}`, { method: 'GET' })
  },

  lockMix(mixId) {
    return $api(`${STYLE_BASE}/mixes/${mixId}/lock`, { method: 'POST' })
  },

  listVisualMatches(params = {}) {
    return $api(MATCH_BASE, { method: 'GET', params })
  },

  getVisualMatchMetrics(params = {}) {
    return $api(`${MATCH_BASE}/metrics`, { method: 'GET', params })
  },

  submitMatchFeedback(matchId, payload) {
    return $api(`${MATCH_BASE}/${matchId}/feedback`, { method: 'POST', body: payload })
  },

  listAgentPolicies() {
    return $api(POLICY_BASE, { method: 'GET' })
  },

  upsertAgentPolicy(agentCode, payload) {
    return $api(`${POLICY_BASE}/${encodeURIComponent(agentCode)}`, { method: 'PUT', body: payload })
  },

  listVariantProposals(params = {}) {
    return $api(PROPOSAL_BASE, { method: 'GET', params })
  },

  scanVariantProposals(minDistinctCases = 3) {
    return $api(`${PROPOSAL_BASE}/scan`, {
      method: 'POST',
      body: { min_distinct_cases: minDistinctCases },
    })
  },

  approveVariantProposal(proposalId, payload = {}) {
    return $api(`${PROPOSAL_BASE}/${proposalId}/approve`, { method: 'POST', body: payload })
  },

  rejectVariantProposal(proposalId, reviewNote = null) {
    return $api(`${PROPOSAL_BASE}/${proposalId}/reject`, {
      method: 'POST',
      body: reviewNote ? { review_note: reviewNote } : {},
    })
  },
}
