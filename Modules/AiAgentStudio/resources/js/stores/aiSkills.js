/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý danh sách, CRUD và đồng bộ
 * AI Agent Skills (`useAiSkillsStore`).
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { aiSkillApi } from '../services/aiSkillApi'
import { useAiAgentsStore } from './aiAgents'

export const useAiSkillsStore = defineStore('aiSkills', () => {
  const items = ref([])
  const total = shallowRef(0)
  const currentSkill = ref(null)

  const loading = shallowRef(false)
  const saving = shallowRef(false)
  const syncing = shallowRef(false)
  const mutatingId = shallowRef(null)

  let listSeq = 0

  /**
   * CHỨC NĂNG: Tải danh sách Skill phân trang kèm bộ lọc.
   */
  async function fetchList(params = {}, opts = {}) {
    const seq = ++listSeq

    loading.value = true

    try {
      const data = await aiSkillApi.list(params, opts)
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
   * CHỨC NĂNG: Tải chi tiết một Skill theo ID.
   */
  async function fetchSkill(id, opts = {}) {
    loading.value = true
    try {
      const data = await aiSkillApi.show(id, opts)

      currentSkill.value = data

      return data
    } finally {
      loading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tạo mới Skill và làm mới metadata Agent Studio.
   */
  async function createSkill(payload) {
    saving.value = true
    try {
      const created = await aiSkillApi.create(payload)

      currentSkill.value = created
      await useAiAgentsStore().fetchMeta(true)

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật Skill theo ID và cập nhật ngay trong danh sách hiện tại.
   */
  async function updateSkill(id, payload) {
    saving.value = true
    mutatingId.value = id
    try {
      const updated = await aiSkillApi.update(id, payload)
      const idx = items.value.findIndex(item => item.id === Number(id))
      if (idx !== -1 && updated)
        items.value.splice(idx, 1, updated)

      if (updated)
        currentSkill.value = updated

      await useAiAgentsStore().fetchMeta(true)

      return updated
    } finally {
      saving.value = false
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Bật/tắt nhanh trạng thái kích hoạt của Skill.
   */
  async function toggleActive(item) {
    if (!item?.id)
      return null

    mutatingId.value = item.id
    try {
      const updated = await aiSkillApi.update(item.id, {
        is_active: !item.is_active, // eslint-disable-line camelcase
      })

      const idx = items.value.findIndex(entry => entry.id === item.id)
      if (idx !== -1 && updated)
        items.value.splice(idx, 1, updated)

      await useAiAgentsStore().fetchMeta(true)

      return updated
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Xóa Skill tùy chỉnh theo ID.
   */
  async function deleteSkill(id) {
    mutatingId.value = id
    try {
      await aiSkillApi.remove(id)
      items.value = items.value.filter(entry => entry.id !== id)
      total.value = Math.max(0, total.value - 1)
      await useAiAgentsStore().fetchMeta(true)
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Đồng bộ Skill hệ thống từ Registry vào DB.
   */
  async function syncSkills(overwrite = false) {
    syncing.value = true
    try {
      const stats = await aiSkillApi.sync(overwrite)

      await useAiAgentsStore().fetchMeta(true)

      return stats
    } finally {
      syncing.value = false
    }
  }

  return {
    items,
    total,
    currentSkill,
    loading,
    saving,
    syncing,
    mutatingId,
    fetchList,
    fetchSkill,
    createSkill,
    updateSkill,
    toggleActive,
    deleteSkill,
    syncSkills,
  }
})
