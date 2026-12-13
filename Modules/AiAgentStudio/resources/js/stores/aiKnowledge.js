/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý Kho Tri thức chung `AiAgentStudio`
 * (`useAiKnowledgeStore`).
 * =====================================================================
 *
 * Nguồn chân lý dùng chung giữa màn hình Quản lý Kho Tri thức, Form cấu
 * hình đa Domain cho Agent và Sandbox Test & Train:
 * - `items`, `total` : danh sách phân trang cho `VDataTableServer`.
 * - `domains`, `types`, `sourceTypes`, `summary` : metadata & KPI từ `/knowledge/options`.
 * - Actions CRUD + duyệt/bỏ duyệt đồng bộ state và thống kê tức thì.
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import {
  DEFAULT_KNOWLEDGE_DOMAINS,
  KNOWLEDGE_SOURCE_TYPES,
  KNOWLEDGE_TYPES,
} from '../data/aiKnowledgeStaticData'
import { aiKnowledgeApi } from '../services/aiKnowledgeApi'

export const useAiKnowledgeStore = defineStore('aiKnowledge', () => {
  const items = ref([])
  const total = shallowRef(0)

  const domains = ref([...DEFAULT_KNOWLEDGE_DOMAINS])
  const types = ref([...KNOWLEDGE_TYPES])
  const sourceTypes = ref([...KNOWLEDGE_SOURCE_TYPES])

  const summary = ref({
    total: 0,
    approved: 0,
    pending: 0,
    by_type: { qa: 0, guideline: 0, rule: 0 }, // eslint-disable-line camelcase
  })

  const loading = shallowRef(false)
  const loadingOptions = shallowRef(false)
  const saving = shallowRef(false)
  const mutatingId = shallowRef(null)

  let listSeq = 0
  let optionsPromise = null

  /**
   * CHỨC NĂNG: Nạp metadata domains/types/sources & thống kê KPI.
   * INPUT: force (Boolean). OUTPUT: Promise<Object>.
   */
  async function fetchOptions(force = false) {
    if (optionsPromise && !force)
      return optionsPromise

    loadingOptions.value = true
    optionsPromise = aiKnowledgeApi.options()
      .then(data => {
        if (Array.isArray(data?.domains) && data.domains.length)
          domains.value = data.domains

        if (Array.isArray(data?.types) && data.types.length)
          types.value = data.types

        if (Array.isArray(data?.source_types) && data.source_types.length)
          sourceTypes.value = data.source_types

        if (data?.summary && typeof data.summary === 'object')
          summary.value = data.summary

        return data
      })
      .finally(() => {
        loadingOptions.value = false
        optionsPromise = null
      })

    return optionsPromise
  }

  /**
   * CHỨC NĂNG: Nạp danh sách tri thức phân trang kèm bộ lọc đa chiều.
   * INPUT: params (Object), opts (Object). OUTPUT: Promise<Object>.
   */
  async function fetchItems(params = {}, opts = {}) {
    const seq = ++listSeq

    loading.value = true
    try {
      const data = await aiKnowledgeApi.list(params, opts)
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
   * CHỨC NĂNG: Tạo mới 1 mục tri thức và đồng bộ lại thống kê KPI.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
   */
  async function createItem(payload) {
    saving.value = true
    try {
      const created = await aiKnowledgeApi.create(payload)
      if (created?.id) {
        items.value = [created, ...items.value]
        total.value += 1
      }
      await fetchOptions(true)

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật 1 mục tri thức và đồng bộ trong danh sách hiện tại.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
   */
  async function updateItem(id, payload) {
    saving.value = true
    try {
      const updated = await aiKnowledgeApi.update(id, payload)

      replaceLocalItem(updated)
      await fetchOptions(true)

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Chuyển đổi nhanh trạng thái duyệt / bỏ duyệt 1 chạm.
   * INPUT: item (Object). OUTPUT: Promise<Object>.
   */
  async function toggleApprove(item) {
    if (!item?.id)
      return null

    mutatingId.value = item.id
    try {
      const updated = item.is_approved
        ? await aiKnowledgeApi.unapprove(item.id)
        : await aiKnowledgeApi.approve(item.id)

      replaceLocalItem(updated)
      await fetchOptions(true)

      return updated
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Xóa cứng hoặc tắt mềm 1 mục tri thức.
   * INPUT: id (number|string), opts ({ soft?: boolean }). OUTPUT: Promise<Object>.
   */
  async function deleteItem(id, { soft = false } = {}) {
    mutatingId.value = id
    try {
      const res = await aiKnowledgeApi.remove(id, { soft })
      if (soft) {
        const idx = items.value.findIndex(entry => entry.id === id)
        if (idx !== -1) {
          items.value[idx] = {
            ...items.value[idx],
            is_approved: false, // eslint-disable-line camelcase
            approved_by: null, // eslint-disable-line camelcase
            approved_at: null, // eslint-disable-line camelcase
          }
        }
      } else {
        items.value = items.value.filter(entry => entry.id !== id)
        total.value = Math.max(0, total.value - 1)
      }
      await fetchOptions(true)

      return res
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Thay thế phần tử trong `items` sau khi cập nhật/duyệt.
   */
  function replaceLocalItem(updated) {
    if (!updated?.id)
      return

    const idx = items.value.findIndex(entry => entry.id === updated.id)
    if (idx !== -1)
      items.value.splice(idx, 1, updated)
  }

  return {
    items,
    total,
    domains,
    types,
    sourceTypes,
    summary,
    loading,
    loadingOptions,
    saving,
    mutatingId,
    fetchOptions,
    fetchItems,
    createItem,
    updateItem,
    toggleApprove,
    deleteItem,
  }
})
