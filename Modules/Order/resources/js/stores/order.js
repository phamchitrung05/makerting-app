/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state cho module Order.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { orderApi } from '../services/orderApi'

export const useOrderStore = defineStore('order', () => {
  const items = ref([])
  const total = shallowRef(0)

  const statusCounts = ref({
    all: 0,
    pending: 0,
    confirmed: 0,
    in_production: 0,
    shipping: 0,
    completed: 0,
    cancelled: 0,
    total_revenue: 0,
  })

  const options = ref({
    statuses: [
      { value: 'pending', label: 'Chờ xác nhận', color: 'warning', icon: 'tabler-clock' },
      { value: 'confirmed', label: 'Đã xác nhận', color: 'info', icon: 'tabler-checklist' },
      { value: 'in_production', label: 'Đang sản xuất', color: 'primary', icon: 'tabler-printer' },
      { value: 'shipping', label: 'Đang giao hàng', color: 'info', icon: 'tabler-truck-delivery' },
      { value: 'completed', label: 'Hoàn thành', color: 'success', icon: 'tabler-circle-check' },
      { value: 'cancelled', label: 'Đã hủy', color: 'error', icon: 'tabler-circle-x' },
    ],
    payment_statuses: [
      { value: 'unpaid', label: 'Chưa thanh toán', color: 'warning' },
      { value: 'partial', label: 'Đã đặt cọc', color: 'info' },
      { value: 'paid', label: 'Đã thanh toán', color: 'success' },
      { value: 'refunded', label: 'Hoàn tiền', color: 'secondary' },
    ],
    payment_methods: [
      { value: 'bank_transfer', label: 'Chuyển khoản ngân hàng' },
      { value: 'cod', label: 'Thu hộ khi giao (COD)' },
      { value: 'cash', label: 'Tiền mặt trực tiếp' },
      { value: 'other', label: 'Khác' },
    ],
    sources: [
      { value: 'admin', label: 'Tạo tại Admin', color: 'secondary' },
      { value: 'omni_inbox', label: 'Từ hộp thư OmniInbox', color: 'primary' },
      { value: 'ai_agent', label: 'Trợ lý AI chốt đơn', color: 'info' },
      { value: 'website', label: 'Website đặt hàng', color: 'success' },
    ],
    order_types: [
      { value: 'one_time', label: 'Hàng lấy 1 lần', color: 'secondary', icon: 'tabler-package-export' },
      { value: 'consignment', label: 'Hàng ký gửi', color: 'primary', icon: 'tabler-packages' },
    ],
  })

  const currentOrder = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let listRequestSeq = 0

  async function fetchOptions(opts = {}) {
    const data = await orderApi.options(opts)
    if (data && typeof data === 'object') {
      options.value = {
        statuses: Array.isArray(data.statuses) ? data.statuses : options.value.statuses,
        payment_statuses: Array.isArray(data.payment_statuses) ? data.payment_statuses : options.value.payment_statuses,
        payment_methods: Array.isArray(data.payment_methods) ? data.payment_methods : options.value.payment_methods,
        sources: Array.isArray(data.sources) ? data.sources : options.value.sources,
        order_types: Array.isArray(data.order_types) ? data.order_types : options.value.order_types,
      }
    }

    return data
  }

  async function fetchOrders(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await orderApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)

      if (data?.status_counts && typeof data.status_counts === 'object') {
        statusCounts.value = {
          all: Number(data.status_counts.all ?? 0),
          pending: Number(data.status_counts.pending ?? 0),
          confirmed: Number(data.status_counts.confirmed ?? 0),
          in_production: Number(data.status_counts.in_production ?? 0),
          shipping: Number(data.status_counts.shipping ?? 0),
          completed: Number(data.status_counts.completed ?? 0),
          cancelled: Number(data.status_counts.cancelled ?? 0),
          total_revenue: Number(data.status_counts.total_revenue ?? 0),
        }
      }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  async function fetchOrder(id, opts = {}) {
    const data = await orderApi.show(id, opts)

    currentOrder.value = data

    return data
  }

  async function createOrder(payload) {
    saving.value = true
    try {
      const data = await orderApi.create(payload)

      currentOrder.value = data

      return data
    } finally {
      saving.value = false
    }
  }

  async function updateOrder(id, payload) {
    saving.value = true
    try {
      const data = await orderApi.update(id, payload)

      currentOrder.value = data

      const idx = items.value.findIndex(item => item.id === Number(id))
      if (idx !== -1)
        items.value[idx] = data

      return data
    } finally {
      saving.value = false
    }
  }

  async function updateOrderStatus(id, payload) {
    saving.value = true
    try {
      const data = await orderApi.updateStatus(id, payload)

      const idx = items.value.findIndex(item => item.id === Number(id))
      if (idx !== -1)
        items.value[idx] = data

      if (currentOrder.value?.id === Number(id))
        currentOrder.value = data

      return data
    } finally {
      saving.value = false
    }
  }

  async function deleteOrder(id) {
    await orderApi.remove(id)
    items.value = items.value.filter(item => item.id !== Number(id))
    total.value = Math.max(0, total.value - 1)
  }

  return {
    items,
    total,
    statusCounts,
    options,
    currentOrder,
    loading,
    saving,
    fetchOptions,
    fetchOrders,
    fetchOrder,
    createOrder,
    updateOrder,
    updateOrderStatus,
    deleteOrder,
  }
})
