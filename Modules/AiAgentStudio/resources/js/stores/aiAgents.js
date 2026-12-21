/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý danh sách, cấu hình đa Domain
 * và thực thi Sandbox của AI Agent (`useAiAgentsStore`).
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { DEFAULT_KNOWLEDGE_DOMAINS } from '../data/aiKnowledgeStaticData'
import { aiAgentApi } from '../services/aiAgentApi'

export const useAiAgentsStore = defineStore('aiAgents', () => {
  const items = ref([])
  const total = shallowRef(0)
  const currentAgent = ref(null)

  const agentOptions = ref([])
  const moduleScopes = ref([])
  const knowledgeDomains = ref([...DEFAULT_KNOWLEDGE_DOMAINS])
  const queryEntities = ref([])
  const writingProfiles = ref([])
  const tools = ref([])
  const toolTypeCounts = ref({ generic: 0, specific: 0, integration: 0 })
  const skills = ref([])
  const skillConditions = ref([])

  const loading = shallowRef(false)
  const loadingMeta = shallowRef(false)
  const saving = shallowRef(false)
  const running = shallowRef(false)
  const syncing = shallowRef(false)
  const mutatingId = shallowRef(null)

  let listSeq = 0
  let metaPromise = null

  /**
   * CHỨC NĂNG: Nạp đồng thời metadata `agents/options`, `tools` và `skills/options`.
   */
  async function fetchMeta(force = false) {
    if (metaPromise && !force)
      return metaPromise

    loadingMeta.value = true
    metaPromise = Promise.all([
      aiAgentApi.options(),
      aiAgentApi.tools(),
      aiAgentApi.skillOptions(),
      aiAgentApi.queryEntities(),
    ])
      .then(([optRes, toolRes, skillRes, entityRes]) => {
        if (Array.isArray(optRes?.agents))
          agentOptions.value = optRes.agents

        if (Array.isArray(optRes?.module_scopes))
          moduleScopes.value = optRes.module_scopes

        if (Array.isArray(optRes?.knowledge_domains) && optRes.knowledge_domains.length)
          knowledgeDomains.value = optRes.knowledge_domains

        if (Array.isArray(entityRes?.items))
          queryEntities.value = entityRes.items
        else if (Array.isArray(optRes?.query_entities))
          queryEntities.value = optRes.query_entities

        if (Array.isArray(optRes?.writing_profiles))
          writingProfiles.value = optRes.writing_profiles

        if (Array.isArray(toolRes?.items))
          tools.value = toolRes.items

        if (toolRes?.type_counts && typeof toolRes.type_counts === 'object') {
          toolTypeCounts.value = {
            generic: Number(toolRes.type_counts.generic || 0),
            specific: Number(toolRes.type_counts.specific || 0),
            integration: Number(toolRes.type_counts.integration || 0),
          }
        }

        if (Array.isArray(skillRes?.items))
          skills.value = skillRes.items

        if (Array.isArray(skillRes?.allowed_conditions))
          skillConditions.value = skillRes.allowed_conditions

        return optRes
      })
      .finally(() => {
        loadingMeta.value = false
        metaPromise = null
      })

    return metaPromise
  }

  /**
   * CHỨC NĂNG: Tải danh sách Agent phân trang cho bảng quản lý.
   */
  async function fetchList(params = {}, opts = {}) {
    const seq = ++listSeq

    loading.value = true

    try {
      const data = await aiAgentApi.list(params, opts)
      if (seq !== listSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)

      return data
    } finally {
      if (seq === listSeq)
        loading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải chi tiết 1 Agent theo ID.
   */
  async function fetchAgent(id, opts = {}) {
    loading.value = true
    try {
      const data = await aiAgentApi.show(id, opts)

      currentAgent.value = data

      return data
    } finally {
      loading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tạo mới Agent.
   */
  async function createAgent(payload) {
    saving.value = true
    try {
      const created = await aiAgentApi.create(payload)

      currentAgent.value = created
      await fetchMeta(true)

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật Agent theo ID.
   */
  async function updateAgent(id, payload) {
    saving.value = true
    try {
      const updated = await aiAgentApi.update(id, payload)

      currentAgent.value = updated

      const idx = items.value.findIndex(item => item.id === updated?.id)
      if (idx !== -1)
        items.value.splice(idx, 1, updated)
      await fetchMeta(true)

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Nhân bản nhanh Agent.
   */
  async function duplicateAgent(id) {
    saving.value = true
    try {
      const copy = await aiAgentApi.duplicate(id)

      await fetchMeta(true)

      return copy
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Xóa 1 AI Agent tùy chỉnh (`is_system = false`).
   */
  async function deleteAgent(id) {
    mutatingId.value = id
    try {
      await aiAgentApi.remove(id)
      items.value = items.value.filter(item => item.id !== id)
      total.value = Math.max(0, Number(total.value) - 1)
      if (currentAgent.value?.id === id)
        currentAgent.value = null
      await fetchMeta(true)
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Đồng bộ Preset hệ thống vào bảng `ai_agents`.
   */
  async function syncPresets(overwrite = false) {
    syncing.value = true
    try {
      const stats = await aiAgentApi.syncPresets(overwrite)

      await fetchMeta(true)

      return stats
    } finally {
      syncing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Chạy thử Agent trên Sandbox Test & Train.
   */
  async function runSandbox(id, payload) {
    running.value = true
    try {
      return await aiAgentApi.run(id, payload)
    } finally {
      running.value = false
    }
  }

  return {
    items,
    total,
    currentAgent,
    agentOptions,
    moduleScopes,
    knowledgeDomains,
    queryEntities,
    writingProfiles,
    tools,
    toolTypeCounts,
    skills,
    skillConditions,
    loading,
    loadingMeta,
    saving,
    running,
    syncing,
    mutatingId,
    fetchMeta,
    fetchList,
    fetchAgent,
    createAgent,
    updateAgent,
    duplicateAgent,
    deleteAgent,
    syncPresets,
    runSandbox,
  }
})
