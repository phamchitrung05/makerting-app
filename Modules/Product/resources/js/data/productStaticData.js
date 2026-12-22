/*
 * =====================================================================
 * CHỨC NĂNG FILE: Giá trị khởi tạo mặc định và helper hiển thị cho module Product.
 * =====================================================================
 *
 * Cung cấp cấu trúc form khởi tạo (`createDefaultProductForm`), bản đồ
 * nhãn/màu trạng thái (`PRODUCT_STATUS_META`) và hàm định dạng tiền VND.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - PRODUCT_STATUS_META: ánh xạ `active`, `draft`, `inactive` sang label/color/icon.
 * - createDefaultProductForm(): trả object form mặc định cho Create.
 * - formatPriceVnd(value): định dạng tiền tệ VNĐ.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const PRODUCT_STATUS_META = {
  active: { label: 'Đang bán', color: 'success', icon: 'tabler-circle-check' },
  draft: { label: 'Bản nháp', color: 'warning', icon: 'tabler-file-pencil' },
  inactive: { label: 'Ngưng bán', color: 'secondary', icon: 'tabler-circle-minus' },
}

export const PRODUCT_UNIT_SUGGESTIONS = [
  'cái',
  'hộp',
  'túi',
  'bộ',
  'tờ',
  'cuốn',
  'xấp',
  'thùng',
]

export function createDefaultProductPriceTier(minQty = 100, maxQty = null) {
  return {
    id: null,
    min_qty: minQty,
    max_qty: maxQty,
    price: 0,
    note: '',
  }
}

export function createDefaultProductVariant(isDefault = false) {
  return {
    id: null,
    name: '',
    sku: '',
    price: 0,
    compare_at_price: null,
    unit: 'cái',
    min_order_qty: 1,
    stock_qty: 0,
    is_default: isDefault,
    is_active: true,
    price_tiers: [],
  }
}

/**
 * CHỨC NĂNG: Trả về cấu trúc dữ liệu mặc định cho biểu mẫu Tạo mới sản phẩm.
 * INPUT: không. OUTPUT: Object.
 */
export function createDefaultProductForm() {
  return {
    name: '',
    slug: '',
    sku: '',
    short_description: '',
    description: '',
    consultation_notes: '',
    price: 0,
    compare_at_price: null,
    price_tiers: [],
    unit: 'cái',
    min_order_qty: 1,
    stock_qty: 0,
    status: 'active',
    has_variants: false,
    variants: [],
    is_featured: false,
    sort_order: 0,
    categories: [],
    tags: [],
    thumbnail_media_id: null,
    gallery_media_ids: [],
    seo: {
      focus_keyword: '',
      seo_title: '',
      seo_description: '',
      canonical_url: '',
      robots_index: true,
      robots_follow: true,
      og_title: '',
      og_description: '',
      og_image_id: null,
      og_image_url: null,
      schema_org_json: null,
    },
  }
}

/**
 * CHỨC NĂNG: Định dạng giá tiền tệ VNĐ dễ đọc trên bảng & chi tiết.
 * INPUT: value (number|string|null). OUTPUT: string.
 */
export function formatPriceVnd(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0 đ'

  return `${new Intl.NumberFormat('vi-VN').format(num)} đ`
}
