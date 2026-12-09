/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state & API cho module Customer.
 * =====================================================================
 *
 * Quản lý tập trung:
 * - Cache `options` (loại khách hàng, trạng thái, nguồn, loại ghi chú,
 *   nhân sự, nhóm kênh) kèm dedupe request đồng thời.
 * - Danh sách `items`, tổng số `total`, thống kê KPI `statusCounts`.
 * - Hồ sơ đang xem/sửa `currentCustomer` và nhật ký `notes`.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : action calls từ các views/components của module Customer.
 * - OUTPUT: reactive state và Promise kết quả API.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { customerApi } from '../services/customerApi'

export const useCustomerStore = defineStore('customer', () => {
  const options = ref(null)
  const optionsLoaded = shallowRef(false)
  const optionsLoading = shallowRef(false)

  const items = ref([])
  const total = shallowRef(0)

  const statusCounts = ref({
    all: 0,
    lead: 0,
    active: 0,
    vip: 0,
    inactive: 0,
    trashed: 0,
  })

  const currentCustomer = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let optionsInFlight = null
  let listRequestSeq = 0

  /**
   * =====================================================================
   * CHỨC NĂNG: Nạp và cache cấu hình options từ GET /customers/options.
   * =====================================================================
   *
   * INPUT: force (boolean — true để bỏ qua cache và tải lại).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: cập nhật `options`, `optionsLoaded`, `optionsLoading`.
   * =====================================================================
   */
  async function fetchOptions(force = false) {
    if (optionsLoaded.value && !force && options.value)
      return options.value

    if (optionsInFlight && !force)
      return optionsInFlight

    optionsLoading.value = true
    optionsInFlight = customerApi.options()
      .then(data => {
        options.value = data
        optionsLoaded.value = true

        return data
      })
      .finally(() => {
        optionsLoading.value = false
        optionsInFlight = null
      })

    return optionsInFlight
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Lấy danh sách khách hàng phân trang và thống kê KPI theo trạng thái.
   * =====================================================================
   *
   * INPUT: params (Object), opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: cập nhật `items`, `total`, `statusCounts`, `loading`.
   * =====================================================================
   */
  async function fetchCustomers(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await customerApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)

      if (data?.status_counts && typeof data.status_counts === 'object') {
        statusCounts.value = {
          all: Number(data.status_counts.all ?? 0),
          lead: Number(data.status_counts.lead ?? 0),
          active: Number(data.status_counts.active ?? 0),
          vip: Number(data.status_counts.vip ?? 0),
          inactive: Number(data.status_counts.inactive ?? 0),
          trashed: Number(data.status_counts.trashed ?? 0),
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
   * CHỨC NĂNG: Lấy chi tiết một khách hàng và lưu vào `currentCustomer`.
   * =====================================================================
   *
   * INPUT: id (number|string), opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: cập nhật `currentCustomer`.
   * =====================================================================
   */
  async function fetchCustomer(id, opts = {}) {
    const data = await customerApi.show(id, opts)

    currentCustomer.value = data

    return data
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Tạo mới khách hàng và chèn vào đầu danh sách cache.
   * =====================================================================
   *
   * INPUT: payload (Object).
   * OUTPUT: Promise<Object> bản ghi khách hàng vừa tạo.
   * SIDE EFFECT: gọi `customerApi.create`, cập nhật `items` & `total`.
   * =====================================================================
   */
  async function createCustomer(payload) {
    saving.value = true
    try {
      const created = await customerApi.create(payload)
      if (created?.id) {
        items.value = [created, ...items.value.filter(i => i.id !== created.id)]
        total.value += 1
        currentCustomer.value = created
      }

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Cập nhật hồ sơ khách hàng và đồng bộ cache cục bộ.
   * =====================================================================
   *
   * INPUT: id (number|string), payload (Object).
   * OUTPUT: Promise<Object> bản ghi khách hàng sau cập nhật.
   * SIDE EFFECT: cập nhật `items` và `currentCustomer`.
   * =====================================================================
   */
  async function updateCustomer(id, payload) {
    saving.value = true
    try {
      const updated = await customerApi.update(id, payload)
      if (updated?.id) {
        const idx = items.value.findIndex(i => i.id === updated.id)
        if (idx !== -1)
          items.value.splice(idx, 1, updated)

        if (currentCustomer.value?.id === updated.id)
          currentCustomer.value = { ...currentCustomer.value, ...updated }
      }

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Xóa mềm khách hàng và loại khỏi danh sách hiện tại.
   * =====================================================================
   *
   * INPUT: id (number|string).
   * OUTPUT: Promise<void>.
   * SIDE EFFECT: cập nhật `items`, `total`.
   * =====================================================================
   */
  async function deleteCustomer(id) {
    await customerApi.remove(id)

    const numId = Number(id)

    items.value = items.value.filter(i => i.id !== numId)
    total.value = Math.max(0, total.value - 1)
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Khôi phục khách hàng đã xóa mềm.
   * =====================================================================
   *
   * INPUT: id (number|string).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: gọi `customerApi.restore`.
   * =====================================================================
   */
  async function restoreCustomer(id) {
    const restored = await customerApi.restore(id)
    const numId = Number(id)

    items.value = items.value.filter(i => i.id !== numId)
    total.value = Math.max(0, total.value - 1)

    return restored
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Thêm ghi chú chăm sóc mới cho khách hàng đang mở.
   * =====================================================================
   *
   * INPUT: customerId (number|string), payload ({ type, content, is_pinned }).
   * OUTPUT: Promise<Object> ghi chú vừa tạo.
   * =====================================================================
   */
  async function addCustomerNote(customerId, payload) {
    return customerApi.createNote(customerId, payload)
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Đảo trạng thái ghim của một ghi chú chăm sóc.
   * =====================================================================
   *
   * INPUT: customerId (number|string), noteId (number|string).
   * OUTPUT: Promise<Object> ghi chú sau cập nhật.
   * =====================================================================
   */
  async function togglePinCustomerNote(customerId, noteId) {
    return customerApi.togglePinNote(customerId, noteId)
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Xóa một ghi chú chăm sóc.
   * =====================================================================
   *
   * INPUT: customerId (number|string), noteId (number|string).
   * OUTPUT: Promise<void>.
   * =====================================================================
   */
  async function deleteCustomerNote(customerId, noteId) {
    return customerApi.deleteNote(customerId, noteId)
  }

  return {
    options,
    optionsLoaded,
    optionsLoading,
    items,
    total,
    statusCounts,
    currentCustomer,
    loading,
    saving,
    fetchOptions,
    fetchCustomers,
    fetchCustomer,
    createCustomer,
    updateCustomer,
    deleteCustomer,
    restoreCustomer,
    addCustomerNote,
    togglePinCustomerNote,
    deleteCustomerNote,
  }
})
