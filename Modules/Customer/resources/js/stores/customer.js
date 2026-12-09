/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state cho module Customer.
 * =====================================================================
 *
 * Quản lý danh sách khách hàng phân trang (`items`, `total`), thống kê KPI
 * (`statusCounts`: all, active, inactive), bản ghi đang mở (`currentCustomer`)
 * và cờ loading/saving đồng bộ giữa CustomerList, CustomerCreate, CustomerEdit.
 *
 * CÁC STATE/ACTION TRONG FILE:
 * - fetchCustomers(params, opts): tải danh sách phân trang + statusCounts.
 * - fetchCustomer(id, opts): tải chi tiết khách hàng theo ID.
 * - createCustomer(payload): tạo mới khách hàng.
 * - updateCustomer(id, payload): cập nhật khách hàng.
 * - deleteCustomer(id): xóa khách hàng và đồng bộ cache cục bộ.
 *
 * INPUT/OUTPUT CỦA STORE (tổng thể):
 * - INPUT : tham số lọc/phân trang, payload khách hàng và `id`.
 * - OUTPUT: reactive state & async actions thao tác API Customer.
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { customerApi } from '../services/customerApi'

export const useCustomerStore = defineStore('customer', () => {
  const items = ref([])
  const total = shallowRef(0)

  const statusCounts = ref({
    all: 0,
    active: 0,
    inactive: 0,
  })

  const currentCustomer = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let listRequestSeq = 0

  /**
   * CHỨC NĂNG: Lấy danh sách khách hàng phân trang và thống kê KPI `is_active`.
   * INPUT: params (Object), opts ({ signal? }). OUTPUT: Promise<Object>.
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
          active: Number(data.status_counts.active ?? 0),
          inactive: Number(data.status_counts.inactive ?? 0),
        }
      }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Lấy chi tiết một khách hàng và lưu vào `currentCustomer`.
   * INPUT: id (number|string), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  async function fetchCustomer(id, opts = {}) {
    const data = await customerApi.show(id, opts)

    currentCustomer.value = data

    return data
  }

  /**
   * CHỨC NĂNG: Tạo mới khách hàng và chèn vào đầu danh sách cache.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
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
   * CHỨC NĂNG: Cập nhật thông tin khách hàng và đồng bộ cache cục bộ.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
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
   * CHỨC NĂNG: Xóa khách hàng và loại khỏi danh sách hiện tại.
   * INPUT: id (number|string). OUTPUT: Promise<void>.
   */
  async function deleteCustomer(id) {
    await customerApi.remove(id)

    const numId = Number(id)

    items.value = items.value.filter(i => i.id !== numId)
    total.value = Math.max(0, total.value - 1)
  }

  return {
    items,
    total,
    statusCounts,
    currentCustomer,
    loading,
    saving,
    fetchCustomers,
    fetchCustomer,
    createCustomer,
    updateCustomer,
    deleteCustomer,
  }
})
