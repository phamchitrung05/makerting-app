/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state cho module Product.
 * =====================================================================
 *
 * Quản lý danh sách sản phẩm phân trang (`items`, `total`), thống kê KPI
 * (`statusCounts`: all, active, draft, inactive), tùy chọn cấu hình (`options`),
 * bản ghi đang mở (`currentProduct`) và cờ loading/saving đồng bộ giữa
 * `ProductList`, `ProductCreate` và `ProductEdit`.
 *
 * CÁC STATE/ACTION TRONG FILE:
 * - fetchOptions(opts): tải danh sách trạng thái & danh mục sản phẩm.
 * - fetchProducts(params, opts): tải danh sách phân trang + statusCounts.
 * - fetchProduct(id, opts): tải chi tiết sản phẩm theo ID.
 * - createProduct(payload): tạo mới sản phẩm.
 * - updateProduct(id, payload): cập nhật sản phẩm và đồng bộ cache cục bộ.
 * - deleteProduct(id): xóa sản phẩm khỏi danh sách hiện tại.
 *
 * INPUT/OUTPUT CỦA STORE (tổng thể):
 * - INPUT : tham số lọc/phân trang, payload sản phẩm và `id`.
 * - OUTPUT: reactive state & async actions thao tác API Product.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { productApi } from '../services/productApi'

export const useProductStore = defineStore('product', () => {
  const items = ref([])
  const total = shallowRef(0)

  const statusCounts = ref({
    all: 0,
    active: 0,
    draft: 0,
    inactive: 0,
  })

  const options = ref({
    statuses: [
      { value: 'active', label: 'Đang bán', color: 'success' },
      { value: 'draft', label: 'Bản nháp', color: 'warning' },
      { value: 'inactive', label: 'Ngưng bán', color: 'secondary' },
    ],
    categories: [],
    seo_context: {
      site_name: '',
      canonical_base_url: null,
      title_template: '%title% | %site_name%',
      canonical_prefix: 'product',
    },
  })

  const currentProduct = ref(null)
  const loading = shallowRef(false)
  const saving = shallowRef(false)

  let listRequestSeq = 0

  /**
   * CHỨC NĂNG: Tải cấu hình tùy chọn trạng thái và danh mục sản phẩm.
   * INPUT: opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  async function fetchOptions(opts = {}) {
    const data = await productApi.options(opts)
    if (data && typeof data === 'object') {
      options.value = {
        statuses: Array.isArray(data.statuses) ? data.statuses : options.value.statuses,
        categories: Array.isArray(data.categories) ? data.categories : [],
        seo_context: data.seo_context && typeof data.seo_context === 'object'
          ? { ...options.value.seo_context, ...data.seo_context }
          : options.value.seo_context,
      }
    }

    return data
  }

  /**
   * CHỨC NĂNG: Lấy danh sách sản phẩm phân trang và thống kê KPI trạng thái.
   * INPUT: params (Object), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  async function fetchProducts(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await productApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)

      if (data?.status_counts && typeof data.status_counts === 'object') {
        statusCounts.value = {
          all: Number(data.status_counts.all ?? 0),
          active: Number(data.status_counts.active ?? 0),
          draft: Number(data.status_counts.draft ?? 0),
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
   * CHỨC NĂNG: Lấy chi tiết một sản phẩm và lưu vào `currentProduct`.
   * INPUT: id (number|string), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  async function fetchProduct(id, opts = {}) {
    const data = await productApi.show(id, opts)

    currentProduct.value = data

    return data
  }

  /**
   * CHỨC NĂNG: Tạo mới sản phẩm và chèn vào đầu danh sách cache.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
   */
  async function createProduct(payload) {
    saving.value = true
    try {
      const created = await productApi.create(payload)
      if (created?.id) {
        items.value = [created, ...items.value.filter(i => i.id !== created.id)]
        total.value += 1
        currentProduct.value = created
      }

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật thông tin sản phẩm và đồng bộ cache cục bộ.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
   */
  async function updateProduct(id, payload) {
    saving.value = true
    try {
      const updated = await productApi.update(id, payload)
      if (updated?.id) {
        const idx = items.value.findIndex(i => i.id === updated.id)
        if (idx !== -1)
          items.value.splice(idx, 1, updated)

        if (currentProduct.value?.id === updated.id)
          currentProduct.value = { ...currentProduct.value, ...updated }
      }

      return updated
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Xóa mềm sản phẩm và loại khỏi danh sách hiện tại.
   * INPUT: id (number|string). OUTPUT: Promise<void>.
   */
  async function deleteProduct(id) {
    await productApi.remove(id)

    const numId = Number(id)

    items.value = items.value.filter(i => i.id !== numId)
    total.value = Math.max(0, total.value - 1)
  }

  return {
    items,
    total,
    statusCounts,
    options,
    currentProduct,
    loading,
    saving,
    fetchOptions,
    fetchProducts,
    fetchProduct,
    createProduct,
    updateProduct,
    deleteProduct,
  }
})
