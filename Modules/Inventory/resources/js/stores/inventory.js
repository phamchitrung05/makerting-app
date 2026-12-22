/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state tập trung cho module `Inventory`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import {
  INVENTORY_MOVEMENT_OPTIONS,
  INVENTORY_STATUS_OPTIONS,
} from '../data/inventoryStaticData'
import { inventoryApi } from '../services/inventoryApi'

export const useInventoryStore = defineStore('inventory', () => {
  const products = ref([])
  const productTotal = shallowRef(0)

  const summaryCounts = ref({
    all: 0,
    in_stock: 0,
    low_stock: 0,
    out_of_stock: 0,
    total_on_hand: 0,
    total_reserved: 0,
    total_available: 0,
  })

  const options = ref({
    statuses: [...INVENTORY_STATUS_OPTIONS],
    movement_types: [...INVENTORY_MOVEMENT_OPTIONS],
  })

  const loading = shallowRef(false)
  const saving = shallowRef(false)
  let listRequestSeq = 0

  async function fetchOptions(opts = {}) {
    const data = await inventoryApi.options(opts)
    if (data && typeof data === 'object') {
      options.value = {
        statuses: Array.isArray(data.statuses) ? data.statuses : options.value.statuses,
        movement_types: Array.isArray(data.movement_types) ? data.movement_types : options.value.movement_types,
      }
    }

    return data
  }

  async function fetchProducts(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await inventoryApi.listProducts(params, opts)
      if (seq !== listRequestSeq)
        return data

      products.value = Array.isArray(data?.items) ? data.items : []
      productTotal.value = Number(data?.itemsLength ?? products.value.length)

      if (data?.summary_counts && typeof data.summary_counts === 'object') {
        summaryCounts.value = {
          all: Number(data.summary_counts.all ?? 0),
          in_stock: Number(data.summary_counts.in_stock ?? 0),
          low_stock: Number(data.summary_counts.low_stock ?? 0),
          out_of_stock: Number(data.summary_counts.out_of_stock ?? 0),
          total_on_hand: Number(data.summary_counts.total_on_hand ?? 0),
          total_reserved: Number(data.summary_counts.total_reserved ?? 0),
          total_available: Number(data.summary_counts.total_available ?? 0),
        }
      }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  async function fetchProductDetail(productId, params = {}, opts = {}) {
    return await inventoryApi.getProductDetail(productId, params, opts)
  }

  async function fetchMovements(itemId, params = {}, opts = {}) {
    return await inventoryApi.movements(itemId, params, opts)
  }

  async function searchItems(params = {}, opts = {}) {
    return await inventoryApi.list(params, opts)
  }

  async function fetchReservations(itemId, params = {}, opts = {}) {
    return await inventoryApi.reservations(itemId, params, opts)
  }

  async function applyAction(mode, itemId, payload) {
    saving.value = true
    try {
      if (mode === 'import')
        return await inventoryApi.importStock(itemId, payload)
      if (mode === 'export')
        return await inventoryApi.exportStock(itemId, payload)
      if (mode === 'adjust')
        return await inventoryApi.adjustStock(itemId, payload)

      return await inventoryApi.updateThreshold(itemId, payload)
    } finally {
      saving.value = false
    }
  }

  async function bulkImport(payload) {
    saving.value = true
    try {
      return await inventoryApi.bulkImportStock(payload)
    } finally {
      saving.value = false
    }
  }

  return {
    products,
    productTotal,
    summaryCounts,
    options,
    loading,
    saving,
    fetchOptions,
    fetchProducts,
    fetchProductDetail,
    searchItems,
    fetchMovements,
    fetchReservations,
    applyAction,
    bulkImport,
  }
})
