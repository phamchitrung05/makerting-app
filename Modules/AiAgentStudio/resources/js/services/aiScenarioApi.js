/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho Thẻ Kinh nghiệm Tình huống (Pha 2)
 * (`aiScenarioApi.js`).
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/ai-agent-studio/scenarios'

export function listScenarios(params = {}, { signal } = {}) {
  return $api(BASE, { method: 'GET', query: params, signal })
}

export function createScenario(payload) {
  return $api(BASE, { method: 'POST', body: payload })
}

export function updateScenario(id, payload) {
  return $api(`${BASE}/${id}`, { method: 'PATCH', body: payload })
}

export function approveScenario(id, agentIds = null) {
  return $api(`${BASE}/${id}/approve`, {
    method: 'POST',
    body: agentIds !== null ? { agent_ids: agentIds } : {},
  })
}

export function disableScenario(id) {
  return $api(`${BASE}/${id}/disable`, { method: 'POST' })
}

export function rollbackScenario(id, versionNumber) {
  return $api(`${BASE}/${id}/rollback/${versionNumber}`, { method: 'POST' })
}

export function deleteScenario(id) {
  return $api(`${BASE}/${id}`, { method: 'DELETE' })
}

export function discoverScenarios(payload = {}) {
  return $api(`${BASE}/discover`, { method: 'POST', body: payload })
}
