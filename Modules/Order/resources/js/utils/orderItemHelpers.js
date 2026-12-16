/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pure helpers tính toán SKU, tồn kho và thành tiền cho bảng sản phẩm Order.
 * =====================================================================
 *
 * CÁC HÀM TRONG FILE:
 * - rawSkuOptionsForProduct(): chuẩn hóa danh sách SKU + tồn kho của một sản phẩm.
 * - usedSkuMapForProduct(): gom SKU / biến thể đã chọn ở các dòng khác trong đơn.
 * - productHasAvailableSku(): kiểm tra sản phẩm còn ít nhất 1 SKU khả dụng chưa bị chọn.
 * - maxStockForItem(): lấy tồn kho tối đa hiện có của dòng hàng (`null` nếu không quản lý tồn).
 * - lineTotal() / formatAmountNumber(): tính và định dạng thành tiền dòng hàng.
 * =====================================================================
 */
/* eslint-disable camelcase */

export function rawSkuOptionsForProduct(matched, currentRow = null) {
  if (!matched)
    return []

  if (Array.isArray(matched.sku_options) && matched.sku_options.length) {
    return matched.sku_options.map(opt => {
      const stockQty = opt.stock_qty !== null && opt.stock_qty !== undefined ? Number(opt.stock_qty) : null
      const outOfStock = Boolean(opt.is_out_of_stock) || (stockQty !== null && stockQty <= 0)

      return {
        ...opt,
        stock_qty: stockQty,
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
    const outOfStock = productStock !== null && productStock <= 0

    options.push({
      key: `default:${matched.id}`,
      sku: String(matched.sku),
      variant_id: null,
      variant_name: '',
      name: 'Mặc định',
      label: `${matched.sku} (Mặc định)`,
      price: Number(matched.price ?? 0),
      unit,
      stock_qty: productStock,
      is_out_of_stock: outOfStock,
      disabled: outOfStock,
      is_default: variants.length === 0,
    })
  }

  for (const v of variants) {
    if (!v?.sku)
      continue

    const vStock = v.stock_qty !== null && v.stock_qty !== undefined ? Number(v.stock_qty) : null
    const outOfStock = vStock !== null && vStock <= 0

    options.push({
      key: `variant:${v.id}`,
      sku: String(v.sku),
      variant_id: Number(v.id),
      variant_name: String(v.name || ''),
      name: String(v.name || ''),
      label: `${v.sku} — ${v.name}`,
      price: Number(v.price ?? 0),
      unit,
      stock_qty: vStock,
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

export function productHasAvailableSku(product, items, currentIndex) {
  if (!product)
    return false

  const rawOpts = rawSkuOptionsForProduct(product)
  if (!rawOpts.length) {
    const stock = product.stock_qty !== null && product.stock_qty !== undefined ? Number(product.stock_qty) : null

    return stock === null || stock > 0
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

export function maxStockForItem(product, item) {
  if (!product)
    return null

  const rawOpts = rawSkuOptionsForProduct(product, item)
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

  return product.stock_qty !== null && product.stock_qty !== undefined ? Number(product.stock_qty) : null
}

export function lineTotal(item) {
  return Math.max(1, Number(item?.quantity || 1)) * Math.max(0, Number(item?.unit_price || 0))
}

export function formatAmountNumber(value) {
  return new Intl.NumberFormat('vi-VN').format(Math.round(Number(value || 0)))
}
