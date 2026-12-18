/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state Danh mục Dịch vụ sản phẩm.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { productServiceApi } from '../services/productApi'

export const useProductServiceStore = defineStore('productServiceCatalog', () => {
  const items = ref([])
  const total = shallowRef(0)
  const categories = ref([])

  const stats = ref({
    all: 0,
    active: 0,
    inactive: 0,
  })

  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let listRequestSeq = 0

  async function fetchOptions(opts = {}) {
    const data = await productServiceApi.options(opts)

    categories.value = Array.isArray(data?.categories) ? data.categories : []

    return data
  }

  async function fetchServices(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await productServiceApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)

      if (data?.stats && typeof data.stats === 'object') {
        stats.value = {
          all: Number(data.stats.all ?? 0),
          active: Number(data.stats.active ?? 0),
          inactive: Number(data.stats.inactive ?? 0),
        }
      }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  async function createService(payload) {
    saving.value = true
    try {
      return await productServiceApi.create(payload)
    } finally {
      saving.value = false
    }
  }

  async function updateService(id, payload) {
    saving.value = true
    try {
      return await productServiceApi.update(id, payload)
    } finally {
      saving.value = false
    }
  }

  async function deleteService(id) {
    saving.value = true
    try {
      await productServiceApi.remove(id)
    } finally {
      saving.value = false
    }
  }

  return {
    items,
    total,
    categories,
    stats,
    loading,
    saving,
    fetchOptions,
    fetchServices,
    createService,
    updateService,
    deleteService,
  }
})
