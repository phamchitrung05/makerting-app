/*
 * =====================================================================
 * CHỨC NĂNG FILE: API Client cho Kiểm chứng Replay A/B, Chấm điểm Mù,
 * Rollback 1 chạm & Chẩn đoán ngưỡng `pgvector` (Pha 3).
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/ai-agent-studio/learning-eval'

export function getLearningHealth() {
  return $api(`${BASE}/health`, { method: 'GET' })
}

export function listEvalCases(params = {}) {
  return $api(`${BASE}/cases`, { method: 'GET', query: params })
}

export function createEvalCase(payload) {
  return $api(`${BASE}/cases`, { method: 'POST', body: payload })
}

export function deleteEvalCase(id) {
  return $api(`${BASE}/cases/${id}`, { method: 'DELETE' })
}

export function seedEvalCases(payload = {}) {
  return $api(`${BASE}/cases/seed-from-episodes`, { method: 'POST', body: payload })
}

export function listEvalRuns(params = {}) {
  return $api(`${BASE}/runs`, { method: 'GET', query: params })
}

export function startEvalRun(payload = {}) {
  return $api(`${BASE}/runs`, { method: 'POST', body: payload })
}

export function showEvalRun(id) {
  return $api(`${BASE}/runs/${id}`, { method: 'GET' })
}

export function submitEvalVerdict(resultId, payload) {
  return $api(`${BASE}/results/${resultId}/verdict`, { method: 'POST', body: payload })
}

export function quickRollbackScenario(scenarioId, payload = {}) {
  return $api(`${BASE}/scenarios/${scenarioId}/quick-rollback`, { method: 'POST', body: payload })
}
