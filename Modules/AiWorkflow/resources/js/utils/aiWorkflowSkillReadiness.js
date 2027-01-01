/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra phụ thuộc Skill của bước AI Agent.
 * CÁC HÀM/METHOD TRONG FILE: evaluateAiWorkflowSkillReadiness: đối chiếu tool và nguồn dữ liệu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Skill/Agent/Tool → trạng thái và phụ thuộc thiếu.
 * =====================================================================
 */
/* eslint-disable camelcase */
/**
 * CHỨC NĂNG: Tính nhanh trạng thái Readiness của 1 Skill đối với cấu hình `agent_step`
 * INPUT: Skill, Agent và Tool của bước. OUTPUT: trạng thái và phụ thuộc thiếu, không side effect.
 */
export function evaluateAiWorkflowSkillReadiness(skillItem, agentItem, stepToolKeys = []) {
  const deps = skillItem?.dependencies
  if (!deps || typeof deps !== 'object') {
    return {
      status: 'ready',
      label: 'Sẵn sàng',
      color: 'success',
      missing: [],
    }
  }

  const effectiveTools = new Set(
    Array.isArray(stepToolKeys) && stepToolKeys.length > 0
      ? stepToolKeys
      : (Array.isArray(agentItem?.tools) ? agentItem.tools : []),
  )

  const agentEntities = new Set(Array.isArray(agentItem?.query_entities) ? agentItem.query_entities : [])
  const missing = []

  const reqTools = Array.isArray(deps.required_tools) ? deps.required_tools : []
  for (const toolEntry of reqTools) {
    const key = typeof toolEntry === 'string' ? toolEntry : toolEntry?.key
    if (key && !effectiveTools.has(key))
      missing.push(`Thiếu Tool: ${key}`)
  }

  const reqResources = Array.isArray(deps.required_resources) ? deps.required_resources : []
  for (const resEntry of reqResources) {
    const entity = typeof resEntry === 'string' ? resEntry : (resEntry?.entity || resEntry?.key)
    if (entity && agentItem && !agentEntities.has(entity))
      missing.push(`Agent chưa mở nguồn: ${entity}`)
  }

  if (missing.length > 0) {
    return {
      status: 'warning',
      label: `Thiếu ${missing.length} phụ thuộc`,
      color: 'warning',
      missing,
    }
  }

  return {
    status: 'ready',
    label: 'Sẵn sàng',
    color: 'success',
    missing: [],
  }
}

