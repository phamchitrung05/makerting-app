/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state tập trung cho module Shipping.
 * =====================================================================
 *
 * Lưu danh sách phiếu giao, tổng bản ghi, KPI trạng thái, tùy chọn dropdown
 * và điều phối gọi `shippingApi` kèm `listRequestSeq` chống stale response.
 *
 * CÁC HÀM/ACTION TRONG FILE:
 * - fetchOptions() / fetchShipments() / fetchDetail().
 * - createShipment() / updateShipment() / updateShipmentStatus() / deleteShipment().
 *
 * INPUT/OUTPUT CỦA STORE (tổng thể):
 * - INPUT : Filter bảng và payload form từ các màn hình `Shipping`.
 * - OUTPUT: State reactive (`items`, `total`, `summaryCounts`, `options`, `currentShipment`).
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import {
  SHIPMENT_STATUS_DEFAULT_OPTIONS,
  SHIPMENT_TYPE_DEFAULT_OPTIONS,
  SHIPPING_METHOD_DEFAULT_OPTIONS,
} from '../data/shippingStaticData'
import { shippingApi } from '../services/shippingApi'

export const useShippingStore = defineStore('shipping', () => {
  const items = ref([])
  const total = shallowRef(0)

  const summaryCounts = ref({
    all: 0,
    pending: 0,
    dispatched: 0,
    shipping: 0,
    delivered: 0,
    returned: 0,
    cancelled: 0,
    total_shipping_fee: 0,
  })

  const options = ref({
    shipment_types: SHIPMENT_TYPE_DEFAULT_OPTIONS,
    statuses: SHIPMENT_STATUS_DEFAULT_OPTIONS,
    shipping_methods: SHIPPING_METHOD_DEFAULT_OPTIONS,
    shipping_method_groups: SHIPPING_METHOD_DEFAULT_OPTIONS,
    shipping_drivers: [],
  })

  const methods = ref([])
  const drivers = ref([])

  const currentShipment = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let listRequestSeq = 0

  /**
   * =====================================================================
   * CHỨC NĂNG: Nạp tùy chọn dropdown vận chuyển từ server.
   * =====================================================================
   *
   * INPUT: opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `options.value`.
   * =====================================================================
   */
  async function fetchOptions(opts = {}) {
    const data = await shippingApi.options(opts)
    if (data && typeof data === 'object') {
      options.value = {
        shipment_types: Array.isArray(data.shipment_types) ? data.shipment_types : options.value.shipment_types,
        statuses: Array.isArray(data.statuses) ? data.statuses : options.value.statuses,
        shipping_methods: Array.isArray(data.shipping_methods) ? data.shipping_methods : options.value.shipping_methods,
        shipping_method_groups: Array.isArray(data.shipping_method_groups) ? data.shipping_method_groups : options.value.shipping_method_groups,
        shipping_drivers: Array.isArray(data.shipping_drivers) ? data.shipping_drivers : options.value.shipping_drivers,
      }
    }

    return data
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Tải danh sách phiếu giao hàng theo bộ lọc hiện tại.
   * =====================================================================
   *
   * INPUT: params (Object), opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `items`, `total`, `summaryCounts`.
   * =====================================================================
   */
  async function fetchShipments(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await shippingApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)
      if (data?.summary_counts)
        summaryCounts.value = { ...summaryCounts.value, ...data.summary_counts }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Tải chi tiết 1 phiếu giao hàng theo ID.
   * =====================================================================
   *
   * INPUT: id (number|string), opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `currentShipment`.
   * =====================================================================
   */
  async function fetchDetail(id, opts = {}) {
    const data = await shippingApi.show(id, opts)

    currentShipment.value = data || null

    return data
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Tạo mới phiếu giao hàng và chèn vào đầu danh sách hiện tại.
   * =====================================================================
   *
   * INPUT: payload (Object).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi `shippingApi.create()`, đồng bộ `currentShipment`.
   * =====================================================================
   */
  async function createShipment(payload) {
    saving.value = true
    try {
      const created = await shippingApi.create(payload)

      currentShipment.value = created || null

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Cập nhật phiếu giao hàng và đồng bộ phần tử trên danh sách.
   * =====================================================================
   *
   * INPUT: id (number|string), payload (Object).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `currentShipment` và dòng khớp ID trong `items`.
   * =====================================================================
   */
  async function updateShipment(id, payload) {
    saving.value = true
    try {
      const updated = await shippingApi.update(id, payload)

      currentShipment.value = updated || null
      syncListRow(updated)

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Chuyển nhanh trạng thái phiếu giao và đồng bộ lại dòng danh sách.
   * =====================================================================
   *
   * INPUT: id (number|string), payload ({ status, note?, carrier_name?, tracking_code? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi `shippingApi.updateStatus()`, cập nhật `currentShipment` và `items`.
   * =====================================================================
   */
  async function updateShipmentStatus(id, payload) {
    saving.value = true
    try {
      const updated = await shippingApi.updateStatus(id, payload)

      currentShipment.value = updated || null
      syncListRow(updated)

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Xóa mềm phiếu giao hàng khỏi hệ thống.
   * =====================================================================
   *
   * INPUT: id (number|string).
   * OUTPUT: Promise<void>.
   * SIDE EFFECT: Loại bỏ dòng khỏi `items` và reset `currentShipment` nếu trùng.
   * =====================================================================
   */
  async function deleteShipment(id) {
    saving.value = true
    try {
      await shippingApi.remove(id)
      items.value = items.value.filter(row => Number(row.id) !== Number(id))
      if (Number(currentShipment.value?.id) === Number(id))
        currentShipment.value = null
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Đồng bộ bản ghi vừa cập nhật vào mảng `items` hiện có.
   * =====================================================================
   *
   * INPUT: row (Object|null).
   * OUTPUT: void.
   * SIDE EFFECT: Thay thế dòng có cùng `id` trong `items.value`.
   * =====================================================================
   */
  function syncListRow(row) {
    if (!row?.id)
      return

    const idx = items.value.findIndex(item => Number(item.id) === Number(row.id))
    if (idx !== -1)
      items.value.splice(idx, 1, row)
  }

  /** CHỨC NĂNG: Nạp danh sách phương thức vận chuyển động phục vụ quản trị danh mục. */
  async function fetchMethods(params = {}, opts = {}) {
    const data = await shippingApi.listMethods({ itemsPerPage: 100, ...params }, opts)

    methods.value = Array.isArray(data?.items) ? data.items : []

    return data
  }

  /** CHỨC NĂNG: Nạp danh sách tài xế / nhà xe phục vụ quản trị danh mục. */
  async function fetchDrivers(params = {}, opts = {}) {
    const data = await shippingApi.listDrivers({ itemsPerPage: 100, ...params }, opts)

    drivers.value = Array.isArray(data?.items) ? data.items : []

    return data
  }

  async function updateMethod(id, payload) {
    const updated = await shippingApi.updateMethod(id, payload)

    await Promise.allSettled([fetchMethods(), fetchOptions()])

    return updated
  }

  async function createDriver(payload) {
    const created = await shippingApi.createDriver(payload)

    await Promise.allSettled([fetchDrivers(), fetchOptions()])

    return created
  }

  async function updateDriver(id, payload) {
    const updated = await shippingApi.updateDriver(id, payload)

    await Promise.allSettled([fetchDrivers(), fetchOptions()])

    return updated
  }

  async function deleteDriver(id) {
    await shippingApi.removeDriver(id)
    await Promise.allSettled([fetchDrivers(), fetchOptions()])
  }

  return {
    items,
    total,
    summaryCounts,
    options,
    methods,
    drivers,
    currentShipment,
    loading,
    saving,
    fetchOptions,
    fetchShipments,
    fetchDetail,
    createShipment,
    updateShipment,
    updateShipmentStatus,
    deleteShipment,
    fetchMethods,
    fetchDrivers,
    updateMethod,
    createDriver,
    updateDriver,
    deleteDriver,
  }
})
