/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state tập trung cho module CustomerStock.
 * =====================================================================
 *
 * Giữ danh sách hàng ký gửi, KPI tổng hợp và cấu hình enum options
 * phục vụ trang danh sách Kho hàng ký gửi (`CustomerStockList`).
 *
 * CÁC HÀM TRONG FILE:
 * - fetchOptions(opts): nạp danh mục trạng thái & loại biến động.
 * - fetchStocks(params, opts): nạp danh sách phân trang kèm chống race-condition.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Hành động gọi API từ View.
 * - OUTPUT: State reactive Pinia `useCustomerStockStore`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import {
  CUSTOMER_STOCK_MOVEMENT_OPTIONS,
  CUSTOMER_STOCK_STATUS_OPTIONS,
} from '../data/customerStockStaticData'
import { customerStockApi } from '../services/customerStockApi'

export const useCustomerStockStore = defineStore('customerStock', () => {
  const items = ref([])
  const total = shallowRef(0)

  const summaryCounts = ref({
    all: 0,
    in_stock: 0,
    partially_delivered: 0,
    depleted: 0,
    cancelled: 0,
    total_initial_qty: 0,
    total_delivered_qty: 0,
    total_remaining_qty: 0,
  })

  const options = ref({
    statuses: [...CUSTOMER_STOCK_STATUS_OPTIONS],
    movement_types: [...CUSTOMER_STOCK_MOVEMENT_OPTIONS],
  })

  const loading = shallowRef(false)
  let listRequestSeq = 0

  /**
   * =====================================================================
   * CHỨC NĂNG: Nạp danh sách enum options cho bộ lọc kho ký gửi.
   * =====================================================================
   *
   * INPUT: opts ({ signal }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `options.value`.
   * =====================================================================
   */
  async function fetchOptions(opts = {}) {
    const data = await customerStockApi.options(opts)
    if (data && typeof data === 'object') {
      options.value = {
        statuses: Array.isArray(data.statuses) ? data.statuses : options.value.statuses,
        movement_types: Array.isArray(data.movement_types) ? data.movement_types : options.value.movement_types,
      }
    }

    return data
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Nạp danh sách hàng ký gửi phân trang và cập nhật KPI tổng hợp.
   * =====================================================================
   *
   * INPUT: params (Object), opts ({ signal }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `items`, `total`, `summaryCounts` và cờ `loading`.
   * =====================================================================
   */
  async function fetchStocks(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await customerStockApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)

      if (data?.summary_counts && typeof data.summary_counts === 'object') {
        summaryCounts.value = {
          all: Number(data.summary_counts.all ?? 0),
          in_stock: Number(data.summary_counts.in_stock ?? 0),
          partially_delivered: Number(data.summary_counts.partially_delivered ?? 0),
          depleted: Number(data.summary_counts.depleted ?? 0),
          cancelled: Number(data.summary_counts.cancelled ?? 0),
          total_initial_qty: Number(data.summary_counts.total_initial_qty ?? 0),
          total_delivered_qty: Number(data.summary_counts.total_delivered_qty ?? 0),
          total_remaining_qty: Number(data.summary_counts.total_remaining_qty ?? 0),
        }
      }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  return {
    items,
    total,
    summaryCounts,
    options,
    loading,
    fetchOptions,
    fetchStocks,
  }
})
