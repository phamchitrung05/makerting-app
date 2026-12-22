/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý tra cứu sản phẩm, SKU khả dụng
 * và giới hạn số lượng theo tồn kho cho `OrderItemsCard`.
 * =====================================================================
 *
 * CÁC HÀM/COMPUTED TRONG FILE:
 * - useOrderItemsCatalog(options): điều phối state lookup và hành động chọn SP/SKU, kiểm soát tồn kho.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE:
 * - INPUT : { form (Ref/Model), snackbar }.
 * - OUTPUT: Trạng thái lookup và tập handler cho bảng repeater sản phẩm.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { createDefaultOrderItem } from '../data/orderStaticData'
import { orderApi } from '../services/orderApi'
import {
  formatAmountNumber,
  lineTotal,
  maxStockForItem,
  productHasAvailableSku,
  rawSkuOptionsForProduct,
  resolveTierPriceForItem,
  usedSkuMapForProduct,
} from '../utils/orderItemHelpers'

export function useOrderItemsCatalog({ form, snackbar, productServices = computed(() => []) }) {
  const catalogProducts = ref([])
  const cachedProducts = ref([])
  const searchResults = ref(null)
  const activeSearchRow = shallowRef(null)
  const productSearchQuery = shallowRef('')
  const lookupLoading = shallowRef(false)
  let debounceTimer = null

  const allKnownProducts = computed(() => {
    const byId = new Map()
    for (const p of [...catalogProducts.value, ...cachedProducts.value]) {
      if (p?.id)
        byId.set(Number(p.id), p)
    }

    return Array.from(byId.values())
  })

  function rememberProducts(rows = []) {
    if (!Array.isArray(rows) || !rows.length)
      return

    const byId = new Map(cachedProducts.value.map(p => [Number(p.id), p]))
    for (const p of rows) {
      if (p?.id)
        byId.set(Number(p.id), p)
    }

    cachedProducts.value = Array.from(byId.values())
  }

  async function fetchCatalogProducts() {
    lookupLoading.value = true
    try {
      const res = await orderApi.lookupProducts({ search: '', limit: 50 })
      const rows = Array.isArray(res?.items) ? res.items : []

      catalogProducts.value = rows
      rememberProducts(rows)
    } catch {
      // Giữ nguyên danh mục hiện có nếu mất mạng tạm thời.
    } finally {
      lookupLoading.value = false
    }
  }

  async function fetchProducts(keyword = '') {
    const clean = String(keyword || '').trim()
    if (!clean) {
      searchResults.value = null
      if (!catalogProducts.value.length)
        await fetchCatalogProducts()

      return
    }

    lookupLoading.value = true
    try {
      const res = await orderApi.lookupProducts({ search: clean, limit: 30 })
      const rows = Array.isArray(res?.items) ? res.items : []

      rememberProducts(rows)
      searchResults.value = rows
    } catch {
      searchResults.value = []
    } finally {
      lookupLoading.value = false
    }
  }

  async function ensureMissingSelectedProducts(force = false) {
    const knownIds = new Set(allKnownProducts.value.map(p => Number(p.id)))

    const missingIds = Array.from(new Set(
      (form.value?.items || [])
        .map(i => Number(i?.product_id || 0))
        .filter(id => id > 0 && (force || !knownIds.has(id))),
    ))

    if (!missingIds.length)
      return

    try {
      const res = await orderApi.lookupProducts({ ids: missingIds.join(',') })
      const fetched = Array.isArray(res?.items) ? res.items : []
      if (fetched.length)
        rememberProducts(fetched)
    } catch {
      // Bỏ qua nếu sản phẩm gốc đã bị xóa khỏi DB (giữ snapshot lịch sử trên order_item).
    }
  }

  function focusProductSearch() {
    nextTick(() => {
      setTimeout(() => {
        document.querySelector('.product-menu-search input')?.focus()
      }, 60)
    })
  }

  function findProductFor(item) {
    if (!item?.product_id)
      return null

    return allKnownProducts.value.find(p => Number(p.id) === Number(item.product_id)) || null
  }

  function rawSkuOptionsFor(item) {
    return rawSkuOptionsForProduct(findProductFor(item), item, form.value?._reserved_by_key)
  }

  function skuOptionsFor(item, currentIndex = -1) {
    const allOptions = rawSkuOptionsFor(item)
    if (currentIndex < 0)
      return allOptions

    const { usedSkus, usedVariantIds } = usedSkuMapForProduct(form.value?.items, item?.product_id, currentIndex)

    return allOptions.filter(opt => {
      const skuKey = String(opt?.sku || '').trim().toLowerCase()
      const variantId = Number(opt?.variant_id || 0)

      return !(skuKey && usedSkus.has(skuKey)) && !(variantId > 0 && usedVariantIds.has(variantId))
    })
  }

  function itemsForRow(idx) {
    const row = form.value?.items?.[idx]
    const currentProductId = Number(row?.product_id || 0)
    const isSearchingThisRow = activeSearchRow.value === idx && searchResults.value !== null

    const sourceList = isSearchingThisRow
      ? searchResults.value
      : (catalogProducts.value.length ? catalogProducts.value : allKnownProducts.value)

    const byId = new Map()
    for (const p of sourceList) {
      if (!p?.id)
        continue

      const pid = Number(p.id)
      if ((currentProductId <= 0 || pid !== currentProductId) && !productHasAvailableSku(p, form.value?.items, idx, form.value?._reserved_by_key))
        continue

      byId.set(pid, { ...p, _hiddenInList: false })
    }

    if (currentProductId > 0 && !byId.has(currentProductId)) {
      const selected = findProductFor(row)
      if (selected) {
        byId.set(currentProductId, {
          ...selected,
          _hiddenInList: Boolean(isSearchingThisRow && productSearchQuery.value.trim()),
        })
      }
    }

    return Array.from(byId.values())
  }

  function maxStockFor(item) {
    return maxStockForItem(findProductFor(item), item, form.value?._reserved_by_key)
  }

  function tierInfoFor(item) {
    return resolveTierPriceForItem(findProductFor(item), item)
  }

  function applySkuOption(row, opt) {
    if (!row || !opt)
      return

    row.sku = String(opt.sku || '')
    row.product_variant_id = opt.variant_id ? Number(opt.variant_id) : null
    row.variant_name = opt.variant_name || ''
    if (opt.unit)
      row.unit = opt.unit

    if (opt.stock_qty !== null && opt.stock_qty !== undefined) {
      const maxStock = Math.max(0, Number(opt.stock_qty))
      if (Number(row.quantity || 1) > maxStock)
        row.quantity = maxStock
    }

    const tierInfo = resolveTierPriceForItem(findProductFor(row), row, row.quantity || 1)

    row.unit_price = Number(tierInfo.suggestedPrice ?? opt.price ?? row.unit_price ?? 0)
  }

  function onProductMenuToggle(idx, isOpen) {
    if (isOpen) {
      activeSearchRow.value = idx
      productSearchQuery.value = ''
      searchResults.value = null
      if (!catalogProducts.value.length)
        fetchCatalogProducts()

      focusProductSearch()

      return
    }

    if (activeSearchRow.value === idx) {
      activeSearchRow.value = null
      productSearchQuery.value = ''
      searchResults.value = null
    }
  }

  function onProductSearchInput(idx, val) {
    const text = String(val ?? '')

    productSearchQuery.value = text
    activeSearchRow.value = idx
    clearTimeout(debounceTimer)
    debounceTimer = setTimeout(() => fetchProducts(text), 250)
  }

  function onSelectCatalogProduct(index, productId) {
    const row = form.value.items[index]
    if (!row)
      return

    if (!productId) {
      Object.assign(row, {
        product_id: null,
        product_name: '',
        product_variant_id: null,
        variant_name: '',
        sku: '',
        product_service_id: null,
        service_name: '',
        service_unit_price: 0,
        service_total: 0,
      })

      return
    }

    const product = allKnownProducts.value.find(p => Number(p.id) === Number(productId))
    if (!product)
      return

    Object.assign(row, {
      product_id: Number(product.id),
      product_name: product.name,
      unit: product.unit || 'cái',
      product_variant_id: null,
      variant_name: '',
    })

    // Nếu sản phẩm mới đổi sang danh mục khác -> kiểm tra lại dịch vụ đang chọn có còn thuộc danh mục mới không.
    if (row.product_service_id) {
      const catIds = Array.isArray(product.category_ids) ? product.category_ids.map(Number) : []
      const currentSvc = (productServices.value || []).find(s => Number(s.id) === Number(row.product_service_id))
      const svcCatIds = Array.isArray(currentSvc?.category_ids) ? currentSvc.category_ids.map(Number) : []
      const compatible = Boolean(currentSvc && catIds.some(cid => svcCatIds.includes(cid)))
      if (!compatible) {
        Object.assign(row, {
          product_service_id: null,
          service_name: '',
          service_unit_price: 0,
          service_total: 0,
        })
      }
    }

    const availableOpts = skuOptionsFor(row, index)
    const inStockOpts = availableOpts.filter(o => !o.is_out_of_stock)
    const defaultOpt = inStockOpts.find(o => o.is_default) || inStockOpts[0]

    if (defaultOpt) {
      applySkuOption(row, defaultOpt)
    } else {
      row.sku = ''
      if (product.stock_qty !== null && product.stock_qty !== undefined && Number(row.quantity || 1) > Number(product.stock_qty))
        row.quantity = Math.max(0, Number(product.stock_qty))

      const tierInfo = resolveTierPriceForItem(product, row, row.quantity || 1)

      row.unit_price = Number(tierInfo.suggestedPrice ?? product.price ?? 0)

      if (availableOpts.length === 0 && rawSkuOptionsFor(row).length > 0)
        snackbar.warning('Tất cả SKU của sản phẩm này đã được chọn ở các dòng trên.')
      else if (availableOpts.length > 0 && inStockOpts.length === 0)
        snackbar.warning('Các SKU còn lại của sản phẩm này hiện đã hết hàng.')
    }

    searchResults.value = null
    activeSearchRow.value = null
    productSearchQuery.value = ''
  }

  function onSelectSku(index, skuVal) {
    const row = form.value.items[index]
    if (!row)
      return

    if (!skuVal) {
      Object.assign(row, { sku: '', product_variant_id: null, variant_name: '' })

      return
    }

    const targetSku = String(typeof skuVal === 'object' ? skuVal?.sku || '' : skuVal).trim()
    const matchedOpt = skuOptionsFor(row, index).find(o => o.sku === targetSku)
    if (!matchedOpt)
      return

    if (matchedOpt.is_out_of_stock) {
      snackbar.warning(`SKU ${matchedOpt.sku} hiện đã hết hàng.`)

      return
    }

    applySkuOption(row, matchedOpt)
  }

  function serviceOptionsFor(item) {
    const options = [{ title: 'Không chọn dịch vụ', value: null, price: 0, name: '' }]
    const product = findProductFor(item)
    const productCatIds = Array.isArray(product?.category_ids) ? product.category_ids.map(Number) : []

    if (item?.product_id && productCatIds.length) {
      for (const svc of (productServices.value || [])) {
        if (!svc?.id)
          continue

        const svcCatIds = Array.isArray(svc.category_ids) ? svc.category_ids.map(Number) : []
        if (!productCatIds.some(cid => svcCatIds.includes(cid)))
          continue

        options.push({
          value: Number(svc.id),
          name: svc.name,
          price: Number(svc.price || 0),
          title: `${svc.name} (${formatAmountNumber(svc.price || 0)}đ)`,
        })
      }
    }

    // Giữ lại snapshot dịch vụ cũ khi sửa đơn nếu dịch vụ đó đã tạm ẩn hoặc đổi danh mục.
    if (item?.product_service_id && !options.some(opt => Number(opt.value) === Number(item.product_service_id))) {
      options.push({
        value: Number(item.product_service_id),
        name: item.service_name || 'Dịch vụ',
        price: Number(item.service_unit_price || 0),
        title: `${item.service_name || 'Dịch vụ'} (${formatAmountNumber(item.service_unit_price || 0)}đ)`,
      })
    }

    return options
  }

  function onSelectService(index, serviceId) {
    const row = form.value.items[index]
    if (!row)
      return

    if (!serviceId) {
      Object.assign(row, {
        product_service_id: null,
        service_name: '',
        service_unit_price: 0,
        service_total: 0,
      })

      return
    }

    const opt = serviceOptionsFor(row).find(o => Number(o.value) === Number(serviceId))
    if (!opt)
      return

    const qty = Math.max(1, Number(row.quantity || 1))

    Object.assign(row, {
      product_service_id: Number(opt.value),
      service_name: opt.name,
      service_unit_price: Number(opt.price || 0),
      service_total: qty * Number(opt.price || 0),
    })
  }

  function clampQuantityValue(index, rawValue, inputEl = null) {
    const row = form.value.items[index]
    if (!row)
      return

    if (rawValue === '' || rawValue === null || rawValue === undefined) {
      row.quantity = ''

      return
    }

    let parsed = Math.floor(Number(rawValue))
    if (!Number.isFinite(parsed) || parsed < 1)
      parsed = 1

    const maxStock = maxStockFor(row)
    if (maxStock !== null && parsed > maxStock)
      parsed = Math.max(0, maxStock)

    const product = findProductFor(row)
    const prevTierInfo = resolveTierPriceForItem(product, row, row.quantity || 1)

    row.quantity = parsed
    row.service_total = parsed * Math.max(0, Number(row.service_unit_price || 0))

    // Khi số lượng bước qua mốc giá mới, ưu tiên gợi ý lại đơn giá từ bảng mốc giá (nhân viên vẫn sửa tay đè lên được).
    if (prevTierInfo.allTiers.length > 0) {
      const nextTierInfo = resolveTierPriceForItem(product, row, parsed)
      const prevMinQty = prevTierInfo.matchedTier?.min_qty ?? null
      const nextMinQty = nextTierInfo.matchedTier?.min_qty ?? null

      if (prevMinQty !== nextMinQty)
        row.unit_price = Number(nextTierInfo.suggestedPrice ?? row.unit_price ?? 0)
    }

    if (inputEl && String(inputEl.value) !== String(parsed))
      inputEl.value = String(parsed)
  }

  function onQuantityInput(index, event) {
    const inputEl = event?.target || null

    clampQuantityValue(index, inputEl ? inputEl.value : event, inputEl)
  }

  function onQuantityBlur(index, event) {
    const row = form.value.items[index]
    if (!row)
      return

    const inputEl = event?.target || null
    if (row.quantity === '' || row.quantity === null || row.quantity === undefined || Number(row.quantity) < 1) {
      const maxStock = maxStockFor(row)
      const fallback = maxStock !== null && maxStock === 0 ? 0 : 1

      row.quantity = fallback
      if (inputEl)
        inputEl.value = String(fallback)
    } else {
      clampQuantityValue(index, row.quantity, inputEl)
    }
  }

  function addItem() {
    if (!Array.isArray(form.value.items))
      form.value.items = []

    form.value.items.push(createDefaultOrderItem())
  }

  function removeItem(index) {
    if (!Array.isArray(form.value.items) || form.value.items.length <= 1)
      return

    form.value.items.splice(index, 1)
  }

  function skuItemProps(opt) {
    return { disabled: Boolean(opt?.is_out_of_stock || opt?.disabled) }
  }

  onMounted(() => {
    fetchCatalogProducts()
    ensureMissingSelectedProducts()
  })

  watch(
    () => (form.value?.items || []).map(i => i?.product_id || 0).join(','),
    () => { ensureMissingSelectedProducts() },
  )

  watch(
    () => form.value?._reserved_revision,
    rev => {
      if (Number(rev || 0) > 0) {
        fetchCatalogProducts()
        ensureMissingSelectedProducts(true)
      }
    },
  )

  onBeforeUnmount(() => { clearTimeout(debounceTimer) })

  return {
    productSearchQuery,
    activeSearchRow,
    lookupLoading,
    itemsForRow,
    skuOptionsFor,
    rawSkuOptionsFor,
    skuItemProps,
    tierInfoFor,
    maxStockFor,
    clampQuantityValue,
    onQuantityInput,
    onQuantityBlur,
    onProductMenuToggle,
    onProductSearchInput,
    onSelectCatalogProduct,
    onSelectSku,
    serviceOptionsFor,
    onSelectService,
    addItem,
    removeItem,
    lineTotal,
    formatAmountNumber,
  }
}
