/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state tập trung cho module CustomerStock.
 * =====================================================================
 *
 * Giữ danh sách lô ký gửi, KPI tổng hợp, cấu hình enum options và lô đang
 * xem chi tiết (`currentStock`), đảm bảo chuẩn Single Source of Truth cho
 * trang danh sách, trang chi tiết và dialog kiểm kê.
 *
 * CÁC HÀM TRONG FILE:
 * - fetchOptions(opts): nạp danh mục trạng thái & loại biến động.
 * - fetchStocks(params, opts): nạp danh sách phân trang kèm chống race-condition.
 * - fetchStock(id, opts): nạp chi tiết lô ký gửi và sổ cái biến động.
 * - adjustStock(id, payload): kiểm kê điều chỉnh số lượng và đồng bộ state.
 * - updateStockNote(id, payload): cập nhật ghi chú lô hàng và đồng bộ state.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Hành động gọi API từ View/Dialog.
 * - OUTPUT: State reactive Pinia `useCustomerStockStore`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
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
    statuses: [
      { value: 'in_stock', label: 'Còn nguyên tại xưởng', color: 'success', icon: 'tabler-packages' },
      { value: 'partially_delivered', label: 'Đang lấy dần', color: 'info', icon: 'tabler-truck-delivery' },
      { value: 'depleted', label: 'Đã lấy hết', color: 'secondary', icon: 'tabler-circle-check' },
      { value: 'cancelled', label: 'Đã thu hồi / Hủy', color: 'error', icon: 'tabler-ban' },
    ],
    movement_types: [
      { value: 'stock_in', label: 'Nhập kho ký gửi', color: 'success', icon: 'tabler-arrow-down-left' },
      { value: 'stock_out', label: 'Xuất giao cho khách', color: 'primary', icon: 'tabler-arrow-up-right' },
      { value: 'return_in', label: 'Hoàn nhập kho', color: 'info', icon: 'tabler-rotate-clockwise' },
      { value: 'adjustment', label: 'Kiểm kê / Điều chỉnh', color: 'warning', icon: 'tabler-adjustments' },
    ],
  })

  const currentStock = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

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
   * CHỨC NĂNG: Nạp danh sách lô hàng ký gửi phân trang và cập nhật KPI tổng hợp.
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

  /**
   * =====================================================================
   * CHỨC NĂNG: Nạp chi tiết một lô ký gửi kèm lịch sử biến động sổ cái.
   * =====================================================================
   *
   * INPUT: id (number|string), opts ({ signal }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `currentStock.value`.
   * =====================================================================
   */
  async function fetchStock(id, opts = {}) {
    const data = await customerStockApi.show(id, opts)

    currentStock.value = data

    return data
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Thực hiện kiểm kê điều chỉnh số lượng và đồng bộ state trong store.
   * =====================================================================
   *
   * INPUT: id (number|string), payload ({ qty_delta, note }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi POST `/adjust`, cập nhật `currentStock` và dòng tương ứng trong `items`.
   * =====================================================================
   */
  async function adjustStock(id, payload) {
    saving.value = true
    try {
      const data = await customerStockApi.adjust(id, payload)

      currentStock.value = data

      const idx = items.value.findIndex(item => item.id === Number(id))
      if (idx !== -1)
        items.value[idx] = data

      return data
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Cập nhật ghi chú bảo quản lô và đồng bộ state trong store.
   * =====================================================================
   *
   * INPUT: id (number|string), payload ({ note }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi PATCH `/note`, cập nhật `currentStock` và dòng trong `items`.
   * =====================================================================
   */
  async function updateStockNote(id, payload) {
    saving.value = true
    try {
      const data = await customerStockApi.updateNote(id, payload)

      currentStock.value = data

      const idx = items.value.findIndex(item => item.id === Number(id))
      if (idx !== -1)
        items.value[idx] = data

      return data
    } finally {
      saving.value = false
    }
  }

  return {
    items,
    total,
    summaryCounts,
    options,
    currentStock,
    loading,
    saving,
    fetchOptions,
    fetchStocks,
    fetchStock,
    adjustStock,
    updateStockNote,
  }
})
