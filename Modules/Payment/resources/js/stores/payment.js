/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state tập trung cho module Payment.
 * =====================================================================
 *
 * Lưu danh sách giao dịch thanh toán, tổng bản ghi, KPI thực thu/hoàn tiền,
 * tùy chọn dropdown và điều phối `paymentApi` kèm `listRequestSeq`.
 *
 * CÁC HÀM/ACTION TRONG FILE:
 * - fetchOptions() / fetchPayments() / fetchDetail().
 * - createPayment() / updatePayment() / updatePaymentStatus() / deletePayment().
 *
 * INPUT/OUTPUT CỦA STORE (tổng thể):
 * - INPUT : Filter danh sách và payload từ các dialog/màn hình `Payment`.
 * - OUTPUT: State reactive (`items`, `total`, `summaryCounts`, `options`, `currentPayment`).
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { paymentApi } from '../services/paymentApi'

export const usePaymentStore = defineStore('payment', () => {
  const items = ref([])
  const total = shallowRef(0)

  const summaryCounts = ref({
    all: 0,
    pending: 0,
    confirmed: 0,
    cancelled: 0,
    total_confirmed_payment: 0,
    total_confirmed_refund: 0,
    net_collected: 0,
    pending_amount: 0,
  })

  const options = ref({
    transaction_types: [
      { value: 'payment', label: 'Thu tiền', color: 'success', icon: 'tabler-arrow-down-left' },
      { value: 'refund', label: 'Hoàn tiền', color: 'warning', icon: 'tabler-arrow-up-right' },
    ],
    methods: [
      { value: 'bank_transfer', label: 'Chuyển khoản ngân hàng', color: 'primary', icon: 'tabler-building-bank' },
      { value: 'cod', label: 'Thu hộ khi giao (COD)', color: 'info', icon: 'tabler-truck-delivery' },
      { value: 'cash', label: 'Tiền mặt trực tiếp', color: 'success', icon: 'tabler-cash' },
      { value: 'other', label: 'Khác', color: 'secondary', icon: 'tabler-wallet' },
    ],
    statuses: [
      { value: 'pending', label: 'Chờ xác nhận', color: 'warning', icon: 'tabler-clock' },
      { value: 'confirmed', label: 'Đã xác nhận', color: 'success', icon: 'tabler-circle-check' },
      { value: 'cancelled', label: 'Đã hủy', color: 'error', icon: 'tabler-circle-x' },
    ],
  })

  const currentPayment = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let listRequestSeq = 0

  /**
   * =====================================================================
   * CHỨC NĂNG: Nạp tùy chọn loại giao dịch, phương thức và trạng thái từ server.
   * =====================================================================
   *
   * INPUT: opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `options.value`.
   * =====================================================================
   */
  async function fetchOptions(opts = {}) {
    const data = await paymentApi.options(opts)
    if (data && typeof data === 'object') {
      options.value = {
        transaction_types: Array.isArray(data.transaction_types) ? data.transaction_types : options.value.transaction_types,
        methods: Array.isArray(data.methods) ? data.methods : options.value.methods,
        statuses: Array.isArray(data.statuses) ? data.statuses : options.value.statuses,
      }
    }

    return data
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Tải danh sách giao dịch thanh toán theo bộ lọc hiện tại.
   * =====================================================================
   *
   * INPUT: params (Object), opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `items`, `total`, `summaryCounts`.
   * =====================================================================
   */
  async function fetchPayments(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await paymentApi.list(params, opts)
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
   * CHỨC NĂNG: Tải chi tiết một giao dịch thanh toán (gồm ảnh bill).
   * =====================================================================
   *
   * INPUT: id (number|string), opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `currentPayment`.
   * =====================================================================
   */
  async function fetchDetail(id, opts = {}) {
    const data = await paymentApi.show(id, opts)

    currentPayment.value = data || null

    return data
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Ghi nhận mới một giao dịch thanh toán / hoàn tiền.
   * =====================================================================
   *
   * INPUT: payload (Object).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi `paymentApi.create()`, cập nhật `currentPayment`.
   * =====================================================================
   */
  async function createPayment(payload) {
    saving.value = true
    try {
      const created = await paymentApi.create(payload)

      currentPayment.value = created || null

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Cập nhật giao dịch thanh toán và đồng bộ dòng trong bảng.
   * =====================================================================
   *
   * INPUT: id (number|string), payload (Object).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Cập nhật `currentPayment` và dòng khớp ID trong `items`.
   * =====================================================================
   */
  async function updatePayment(id, payload) {
    saving.value = true
    try {
      const updated = await paymentApi.update(id, payload)

      currentPayment.value = updated || null
      syncListRow(updated)

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Chuyển nhanh trạng thái đối soát giao dịch (`confirmed` / `cancelled`).
   * =====================================================================
   *
   * INPUT: id (number|string), payload ({ status, note? }).
   * OUTPUT: Promise<Object>.
   * SIDE EFFECT: Gọi `paymentApi.updateStatus()` và đồng bộ dòng trong `items`.
   * =====================================================================
   */
  async function updatePaymentStatus(id, payload) {
    saving.value = true
    try {
      const updated = await paymentApi.updateStatus(id, payload)

      currentPayment.value = updated || null
      syncListRow(updated)

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Xóa mềm giao dịch thanh toán khỏi hệ thống.
   * =====================================================================
   *
   * INPUT: id (number|string).
   * OUTPUT: Promise<void>.
   * SIDE EFFECT: Loại khỏi `items` và reset `currentPayment` nếu trùng.
   * =====================================================================
   */
  async function deletePayment(id) {
    saving.value = true
    try {
      await paymentApi.remove(id)
      items.value = items.value.filter(row => Number(row.id) !== Number(id))
      if (Number(currentPayment.value?.id) === Number(id))
        currentPayment.value = null
    } finally {
      saving.value = false
    }
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Đồng bộ lại bản ghi vừa sửa vào danh sách `items` đang hiển thị.
   * =====================================================================
   *
   * INPUT: row (Object|null).
   * OUTPUT: void.
   * SIDE EFFECT: Thay thế dòng khớp `id` trong `items.value`.
   * =====================================================================
   */
  function syncListRow(row) {
    if (!row?.id)
      return

    const idx = items.value.findIndex(item => Number(item.id) === Number(row.id))
    if (idx !== -1)
      items.value.splice(idx, 1, row)
  }

  return {
    items,
    total,
    summaryCounts,
    options,
    currentPayment,
    loading,
    saving,
    fetchOptions,
    fetchPayments,
    fetchDetail,
    createPayment,
    updatePayment,
    updatePaymentStatus,
    deletePayment,
  }
})
