/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pure helpers tính toán SKU, tồn kho và thành tiền cho bảng sản phẩm Order.
 * =====================================================================
 *
 * CÁC HÀM TRONG FILE:
 * - buildOrderReservedByKey(): gom SL giữ chỗ theo biến thể/SKU/SP của đơn đang sửa.
 * - reservedQtyForSku(): lấy số lượng SKU mà chính đơn đang sửa hiện giữ chỗ.
 * - rawSkuOptionsForProduct(): chuẩn hóa danh sách SKU + tồn kho khả dụng (cộng phần đơn này đang giữ).
 * - usedSkuMapForProduct(): gom SKU / biến thể đã chọn ở các dòng khác trong đơn.
 * - productHasAvailableSku(): kiểm tra sản phẩm còn ít nhất 1 SKU khả dụng chưa bị chọn.
 * - maxStockForItem(): lấy tồn kho tối đa hiện có của dòng hàng (`null` nếu không quản lý tồn).
 * - lineTotal() / formatAmountNumber(): tính và định dạng thành tiền dòng hàng.
 * =====================================================================
 */
/* eslint-disable camelcase */

export function buildOrderReservedByKey(order) {
  const reservedByKey = {}
  if (!order || !['pending', 'processing'].includes(order.status) || !Array.isArray(order.items))
    return reservedByKey

  for (const item of order.items) {
    const qty = Math.max(0, Number(item?.quantity || 0))
    if (qty <= 0)
      continue

    if (item?.product_variant_id) {
      const key = `v:${Number(item.product_variant_id)}`

      reservedByKey[key] = (reservedByKey[key] || 0) + qty
    } else if (item?.sku) {
      const key = `s:${String(item.sku).trim().toLowerCase()}`

      reservedByKey[key] = (reservedByKey[key] || 0) + qty
    } else if (item?.product_id) {
      const key = `p:${Number(item.product_id)}`

      reservedByKey[key] = (reservedByKey[key] || 0) + qty
    }
  }

  return reservedByKey
}

export function reservedQtyForSku(reservedByKey, { variantId = null, sku = '', productId = null } = {}) {
  if (!reservedByKey || typeof reservedByKey !== 'object')
    return 0

  const vId = Number(variantId || 0)
  if (vId > 0 && reservedByKey[`v:${vId}`] !== undefined)
    return Math.max(0, Number(reservedByKey[`v:${vId}`] || 0))

  const skuKey = String(sku || '').trim().toLowerCase()
  if (skuKey && reservedByKey[`s:${skuKey}`] !== undefined)
    return Math.max(0, Number(reservedByKey[`s:${skuKey}`] || 0))

  const pId = Number(productId || 0)
  if (pId > 0 && reservedByKey[`p:${pId}`] !== undefined)
    return Math.max(0, Number(reservedByKey[`p:${pId}`] || 0))

  return 0
}

export function rawSkuOptionsForProduct(matched, currentRow = null, reservedByKey = null) {
  if (!matched)
    return []

  if (Array.isArray(matched.sku_options) && matched.sku_options.length) {
    return matched.sku_options.map(opt => {
      const baseStock = opt.stock_qty !== null && opt.stock_qty !== undefined ? Number(opt.stock_qty) : null

      const ownReserved = reservedQtyForSku(reservedByKey, {
        variantId: opt.variant_id,
        sku: opt.sku,
        productId: matched.id,
      })

      const effectiveStock = baseStock !== null ? baseStock + ownReserved : null

      const outOfStock = effectiveStock !== null ? effectiveStock <= 0 : Boolean(opt.is_out_of_stock)

      return {
        ...opt,
        stock_qty: effectiveStock,
        own_reserved_qty: ownReserved,
        is_out_of_stock: outOfStock,
        disabled: outOfStock,
      }
    })
  }

  const options = []
  const unit = matched.unit || currentRow?.unit || 'cái'
  const variants = Array.isArray(matched.variants) ? matched.variants : []
  const productStock = matched.stock_qty !== null && matched.stock_qty !== undefined ? Number(matched.stock_qty) : null

  if (matched.sku) {
    const ownReserved = reservedQtyForSku(reservedByKey, {
      sku: matched.sku,
      productId: matched.id,
    })

    const effectiveStock = productStock !== null ? productStock + ownReserved : null
    const outOfStock = effectiveStock !== null && effectiveStock <= 0

    options.push({
      key: `default:${matched.id}`,
      sku: String(matched.sku),
      variant_id: null,
      variant_name: '',
      name: 'Mặc định',
      label: `${matched.sku} (Mặc định)`,
      price: Number(matched.price ?? 0),
      price_tiers: Array.isArray(matched.price_tiers) ? matched.price_tiers : [],
      unit,
      stock_qty: effectiveStock,
      own_reserved_qty: ownReserved,
      is_out_of_stock: outOfStock,
      disabled: outOfStock,
      is_default: variants.length === 0,
    })
  }

  for (const v of variants) {
    if (!v?.sku)
      continue

    const vStock = v.stock_qty !== null && v.stock_qty !== undefined ? Number(v.stock_qty) : null

    const ownReserved = reservedQtyForSku(reservedByKey, {
      variantId: v.id,
      sku: v.sku,
      productId: matched.id,
    })

    const effectiveStock = vStock !== null ? vStock + ownReserved : null
    const outOfStock = effectiveStock !== null && effectiveStock <= 0

    options.push({
      key: `variant:${v.id}`,
      sku: String(v.sku),
      variant_id: Number(v.id),
      variant_name: String(v.name || ''),
      name: String(v.name || ''),
      label: `${v.sku} — ${v.name}`,
      price: Number(v.price ?? 0),
      price_tiers: Array.isArray(v.price_tiers) ? v.price_tiers : [],
      unit,
      stock_qty: effectiveStock,
      own_reserved_qty: ownReserved,
      is_out_of_stock: outOfStock,
      disabled: outOfStock,
      is_default: Boolean(v.is_default),
    })
  }

  return options
}

export function usedSkuMapForProduct(items, productId, currentIndex) {
  const usedSkus = new Set()
  const usedVariantIds = new Set()
  const rows = Array.isArray(items) ? items : []
  const targetProductId = Number(productId || 0)

  rows.forEach((other, otherIdx) => {
    if (otherIdx === currentIndex || !other)
      return

    const otherProductId = Number(other.product_id || 0)
    if (targetProductId > 0 && otherProductId > 0 && otherProductId !== targetProductId)
      return

    const otherSku = String(other.sku || '').trim().toLowerCase()
    if (otherSku)
      usedSkus.add(otherSku)

    const otherVariantId = Number(other.product_variant_id || 0)
    if (otherVariantId > 0)
      usedVariantIds.add(otherVariantId)
  })

  return { usedSkus, usedVariantIds }
}

export function productHasAvailableSku(product, items, currentIndex, reservedByKey = null) {
  if (!product)
    return false

  const rawOpts = rawSkuOptionsForProduct(product, null, reservedByKey)
  if (!rawOpts.length) {
    const baseStock = product.stock_qty !== null && product.stock_qty !== undefined ? Number(product.stock_qty) : null
    if (baseStock === null)
      return true

    const ownReserved = reservedQtyForSku(reservedByKey, { productId: product.id })

    return baseStock + ownReserved > 0
  }

  const { usedSkus, usedVariantIds } = usedSkuMapForProduct(items, product.id, currentIndex)

  return rawOpts.some(opt => {
    if (opt.is_out_of_stock)
      return false

    const skuKey = String(opt?.sku || '').trim().toLowerCase()
    const variantId = Number(opt?.variant_id || 0)

    return !(skuKey && usedSkus.has(skuKey)) && !(variantId > 0 && usedVariantIds.has(variantId))
  })
}

export function maxStockForItem(product, item, reservedByKey = null) {
  if (!product)
    return null

  const rawOpts = rawSkuOptionsForProduct(product, item, reservedByKey)
  if (item?.product_variant_id) {
    const matchedByVariant = rawOpts.find(opt => Number(opt?.variant_id || 0) === Number(item.product_variant_id))
    if (matchedByVariant)
      return matchedByVariant.stock_qty !== null && matchedByVariant.stock_qty !== undefined ? Number(matchedByVariant.stock_qty) : null
  }

  const skuKey = String(item?.sku || '').trim().toLowerCase()
  if (skuKey) {
    const matchedBySku = rawOpts.find(opt => String(opt?.sku || '').trim().toLowerCase() === skuKey)
    if (matchedBySku)
      return matchedBySku.stock_qty !== null && matchedBySku.stock_qty !== undefined ? Number(matchedBySku.stock_qty) : null
  }

  if (product.stock_qty === null || product.stock_qty === undefined)
    return null

  const ownReserved = reservedQtyForSku(reservedByKey, {
    variantId: item?.product_variant_id,
    sku: item?.sku,
    productId: product.id,
  })

  return Number(product.stock_qty) + ownReserved
}

/**
 * CHỨC NĂNG: Định dạng nhãn khoảng số lượng ngắn gọn cho 1 mốc giá (`10–20` hoặc `≥ 100`).
 */
export function formatTierRangeLabel(tier) {
  if (!tier)
    return ''

  const minQty = Number(tier.min_qty || 0)
  const hasMax = tier.max_qty !== null && tier.max_qty !== undefined && tier.max_qty !== ''

  return hasMax ? `${minQty}–${Number(tier.max_qty)}` : `≥ ${minQty}`
}

/**
 * CHỨC NĂNG: Trả bảng giá theo khoảng số lượng và khoảng khớp (`min_qty <= qty <= max_qty`,
 * `max_qty === null` nghĩa là từ `min_qty` trở lên) cho 1 dòng đơn hàng.
 */
export function resolveTierPriceForItem(product, item, quantityOverride = null) {
  const qty = Math.max(1, Number(quantityOverride ?? item?.quantity ?? 1))
  let basePrice = Number(product?.price ?? item?.unit_price ?? 0)
  let rawTiers = Array.isArray(product?.price_tiers) ? product.price_tiers : []

  if (product) {
    const rawOpts = rawSkuOptionsForProduct(product, item)
    let matchedOpt = null

    if (item?.product_variant_id)
      matchedOpt = rawOpts.find(opt => Number(opt?.variant_id || 0) === Number(item.product_variant_id)) || null

    if (!matchedOpt && item?.sku) {
      const skuKey = String(item.sku).trim().toLowerCase()

      matchedOpt = rawOpts.find(opt => String(opt?.sku || '').trim().toLowerCase() === skuKey) || null
    }

    if (matchedOpt) {
      basePrice = Number(matchedOpt.price ?? basePrice)
      rawTiers = Array.isArray(matchedOpt.price_tiers) ? matchedOpt.price_tiers : rawTiers
    }
  }

  const allTiers = rawTiers
    .filter(t => t && Number(t.min_qty) >= 1)
    .map(t => ({
      min_qty: Number(t.min_qty),
      max_qty: t.max_qty !== null && t.max_qty !== undefined && t.max_qty !== '' ? Number(t.max_qty) : null,
      price: Math.max(0, Number(t.price ?? 0)),
      note: t.note ? String(t.note) : '',
    }))
    .sort((a, b) => a.min_qty - b.min_qty)

  let matchedTier = null
  for (const tier of allTiers) {
    if (tier.min_qty <= qty && (tier.max_qty === null || qty <= tier.max_qty))
      matchedTier = tier
  }

  return {
    basePrice,
    allTiers,
    matchedTier,
    suggestedPrice: matchedTier ? matchedTier.price : basePrice,
  }
}

export function lineTotal(item) {
  return Math.max(1, Number(item?.quantity || 1)) * Math.max(0, Number(item?.unit_price || 0))
}

export function formatAmountNumber(value) {
  return new Intl.NumberFormat('vi-VN').format(Math.round(Number(value || 0)))
}
