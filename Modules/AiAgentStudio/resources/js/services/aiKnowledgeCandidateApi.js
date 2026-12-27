/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho Phòng chờ duyệt Q&A & Quét rà soát kho
 * cũ (`aiKnowledgeCandidateApi.js`).
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/ai-agent-studio/knowledge-candidates'

export function listKnowledgeCandidates(params = {}, { signal } = {}) {
  return $api(BASE, { method: 'GET', query: params, signal })
}

export function ingestKnowledgeCandidate(payload) {
  return $api(`${BASE}/ingest`, { method: 'POST', body: payload })
}

export function reviewKnowledgeCandidate(candidateId, payload) {
  return $api(`${BASE}/${candidateId}/review`, { method: 'POST', body: payload })
}

export function auditLegacyKnowledge(params = {}) {
  return $api(`${BASE}/audit-legacy`, { method: 'POST', query: params })
}

export function bulkUnapproveLegacyKnowledge(ids) {
  return $api(`${BASE}/bulk-unapprove-legacy`, { method: 'POST', body: { ids } })
}
