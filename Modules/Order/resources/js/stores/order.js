/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state dùng chung cho module Order.
 * =====================================================================
 *
 * Lưu trữ danh sách đơn hàng phân trang, KPI đếm theo trạng thái, options
 * danh mục từ `ORDER_DEFAULT_OPTIONS` / API và chi tiết đơn đang chọn.
 *
 * CÁC HÀM/ACTION TRONG FILE:
 * - fetchOptions() / fetchOrders() / fetchOrder(): nạp dữ liệu đọc từ `orderApi`.
 * - createOrder() / updateOrder() / updateOrderStatus() / deleteOrder(): thao tác ghi và đồng bộ state cục bộ.
 *
 * INPUT/OUTPUT CỦA STORE:
 * - INPUT : Tham số truy vấn hoặc payload tạo/sửa đơn từ các Smart View (`OrderList`, `OrderCreate`, `OrderEdit`).
 * - OUTPUT: Reactive state (`items`, `total`, `statusCounts`, `options`, `currentOrder`, `loading`, `saving`).
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { ORDER_DEFAULT_OPTIONS } from '../data/orderStaticData'
import { orderApi } from '../services/orderApi'

export const useOrderStore = defineStore('order', () => {
  const items = ref([])
  const total = shallowRef(0)

  const statusCounts = ref({
    all: 0,
    pending: 0,
    processing: 0,
    completed: 0,
    cancelled: 0,
    total_revenue: 0,
  })

  const options = ref({ ...ORDER_DEFAULT_OPTIONS })

  const currentOrder = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let listRequestSeq = 0

  /**
   * CHỨC NĂNG: Nạp danh sách options enum từ API (giữ fallback tĩnh nếu chưa tải).
   * INPUT: opts (Object). OUTPUT: Promise<Object>. SIDE EFFECT: Cập nhật `options`.
   */
  async function fetchOptions(opts = {}) {
    const data = await orderApi.options(opts)
    if (data && typeof data === 'object') {
      options.value = {
        statuses: Array.isArray(data.statuses) ? data.statuses : options.value.statuses,
        payment_statuses: Array.isArray(data.payment_statuses) ? data.payment_statuses : options.value.payment_statuses,
        payment_methods: Array.isArray(data.payment_methods) ? data.payment_methods : options.value.payment_methods,
        sources: Array.isArray(data.sources) ? data.sources : options.value.sources,
        order_types: Array.isArray(data.order_types) ? data.order_types : options.value.order_types,
        shipping_methods: Array.isArray(data.shipping_methods) ? data.shipping_methods : options.value.shipping_methods,
        shipping_drivers: Array.isArray(data.shipping_drivers) ? data.shipping_drivers : options.value.shipping_drivers,
      }
    }

    return data
  }

  /**
   * CHỨC NĂNG: Thêm mới 1 tài xế vào cache `options.shipping_drivers` sau khi thêm nhanh.
   * INPUT: driver (Object). OUTPUT: void.
   */
  function prependOrUpdateShippingDriverOption(driver) {
    if (!driver?.id)
      return

    const normalized = {
      id: Number(driver.id),
      shipping_method_id: driver.shipping_method_id ? Number(driver.shipping_method_id) : null,
      name: driver.name,
      phone: driver.phone,
      vehicle_plate: driver.vehicle_plate || null,
      vehicle_type: driver.vehicle_type || null,
      note: driver.note || null,
      is_active: driver.is_active !== false,
    }

    const idx = (options.value.shipping_drivers || []).findIndex(item => Number(item.id) === normalized.id)
    if (idx === -1)
      options.value.shipping_drivers = [normalized, ...(options.value.shipping_drivers || [])]
    else
      options.value.shipping_drivers.splice(idx, 1, normalized)
  }

  /**
   * CHỨC NĂNG: Tải danh sách đơn hàng phân trang & KPI theo bộ lọc (chống race-condition bằng request sequence).
   * INPUT: params (Object), opts (Object). OUTPUT: Promise<Object>. SIDE EFFECT: Cập nhật `items`, `total`, `statusCounts`.
   */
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
          processing: Number(data.status_counts.processing ?? 0),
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

  /**
   * CHỨC NĂNG: Tải chi tiết một đơn hàng theo ID.
   * INPUT: id (number|string), opts (Object). OUTPUT: Promise<Object>. SIDE EFFECT: Gán `currentOrder`.
   */
  async function fetchOrder(id, opts = {}) {
    const data = await orderApi.show(id, opts)

    currentOrder.value = data

    return data
  }

  /**
   * CHỨC NĂNG: Gửi yêu cầu tạo mới đơn hàng.
   * INPUT: payload (Object). OUTPUT: Promise<Object>. SIDE EFFECT: Gọi POST API, cập nhật `currentOrder`.
   */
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

  /**
   * CHỨC NĂNG: Gửi yêu cầu cập nhật đơn hàng và đồng bộ lại dòng tương ứng trong `items`.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>. SIDE EFFECT: Cập nhật `currentOrder` & `items`.
   */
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

  /**
   * CHỨC NĂNG: Cập nhật nhanh trạng thái đơn / trạng thái thanh toán qua PATCH API.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>. SIDE EFFECT: Đồng bộ `items` & `currentOrder`.
   */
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

  /**
   * CHỨC NĂNG: Xác nhận thu toàn bộ tiền còn lại cho đơn hàng đã hoàn thành.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>. SIDE EFFECT: Đồng bộ `items` & `currentOrder`.
   */
  async function collectWorkflowPayment(id, payload = {}) {
    saving.value = true
    try {
      const data = await orderApi.collectWorkflowPayment(id, payload)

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

  /**
   * CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần đã hoàn thành.
   * INPUT: id (number|string). OUTPUT: Promise<Object>. SIDE EFFECT: Đồng bộ `items` & `currentOrder`.
   */
  async function confirmWorkflowDelivery(id) {
    saving.value = true
    try {
      const data = await orderApi.confirmWorkflowDelivery(id)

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

  /**
   * CHỨC NĂNG: Xóa mềm đơn hàng khỏi hệ thống và loại khỏi danh sách hiện tại.
   * INPUT: id (number|string). OUTPUT: Promise<void>. SIDE EFFECT: Gọi DELETE API, cập nhật `items` & `total`.
   */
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
    prependOrUpdateShippingDriverOption,
    fetchOrders,
    fetchOrder,
    createOrder,
    updateOrder,
    updateOrderStatus,
    collectWorkflowPayment,
    confirmWorkflowDelivery,
    deleteOrder,
  }
})
