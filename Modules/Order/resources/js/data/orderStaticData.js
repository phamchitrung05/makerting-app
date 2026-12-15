/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số UI, form mặc định và formatter tiền tệ cho module Order.
 * =====================================================================
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - ORDER_STATUS_META / ORDER_PAYMENT_STATUS_META / ORDER_TYPE_META: metadata badge & icon.
 * - ORDER_TYPE_ITEMS / DELIVERY_TYPE_ITEMS / SHIPPING_METHOD_ITEMS: danh sách options dropdown.
 * - createDefaultOrderItem() / createDefaultOrderForm() / formatOrderMoney().
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Giá trị enum hoặc số tiền từ API/form đơn hàng.
 * - OUTPUT: Cấu hình UI và cấu trúc form mặc định.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const ORDER_STATUS_META = {
  pending: { label: 'Chờ xác nhận', color: 'warning', icon: 'tabler-clock' },
  confirmed: { label: 'Đã xác nhận', color: 'info', icon: 'tabler-checklist' },
  in_production: { label: 'Đang sản xuất', color: 'primary', icon: 'tabler-printer' },
  shipping: { label: 'Đang giao hàng', color: 'info', icon: 'tabler-truck-delivery' },
  completed: { label: 'Hoàn thành', color: 'success', icon: 'tabler-circle-check' },
  cancelled: { label: 'Đã hủy', color: 'error', icon: 'tabler-circle-x' },
}

export const ORDER_PAYMENT_STATUS_META = {
  unpaid: { label: 'Chưa thanh toán', color: 'warning' },
  partial: { label: 'Đã đặt cọc', color: 'info' },
  paid: { label: 'Đã thanh toán', color: 'success' },
  refunded: { label: 'Hoàn tiền', color: 'secondary' },
}

export const ORDER_TYPE_META = {
  one_time: { label: 'Hàng lấy 1 lần', color: 'secondary', icon: 'tabler-package-export' },
  consignment: { label: 'Hàng ký gửi', color: 'primary', icon: 'tabler-packages' },
}

export const ORDER_TYPE_ITEMS = [
  { label: 'Hàng lấy 1 lần', value: 'one_time' },
  { label: 'Hàng ký gửi', value: 'consignment' },
]

export const DELIVERY_TYPE_ITEMS = [
  { label: 'Giao hàng một lần', value: 'one_time' },
  { label: 'Giao hàng nhiều lần', value: 'multiple' },
  { label: 'Nhận hàng tại xưởng', value: 'pickup' },
]

export const SHIPPING_METHOD_ITEMS = [
  { label: 'Gửi chuyển phát nhanh', value: 'express' },
  { label: 'Giao nội thành (Xe máy / Grab)', value: 'local_courier' },
  { label: 'Gửi chành xe / Xe tải', value: 'freight' },
  { label: 'Khách tự đến lấy', value: 'pickup' },
]

function todayIsoDate() {
  const now = new Date()
  const y = now.getFullYear()
  const m = String(now.getMonth() + 1).padStart(2, '0')
  const d = String(now.getDate()).padStart(2, '0')

  return `${y}-${m}-${d}`
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tạo một dòng sản phẩm mặc định rỗng cho repeater `OrderItemsCard`.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Object dòng sản phẩm mặc định.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function createDefaultOrderItem() {
  return {
    product_id: null,
    product_variant_id: null,
    product_name: '',
    variant_name: '',
    sku: '',
    unit: 'cái',
    quantity: 1,
    unit_price: 0,
    specifications_note: '',
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tạo dữ liệu khởi tạo mặc định cho `OrderForm` khi tạo đơn mới.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Object dữ liệu form mặc định.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function createDefaultOrderForm() {
  return {
    order_code: '',
    customer_id: null,
    create_customer: false,
    conversation_id: null,
    customer_name: '',
    customer_phone: '',
    customer_address: '',
    customer_note: '',
    status: 'pending',
    payment_status: 'unpaid',
    payment_method: 'bank_transfer',
    source: 'admin',
    order_type: 'one_time',
    delivery_type: 'one_time',
    shipping_method: 'express',
    shipping_tracking_code: '',
    discount_amount: 0,
    shipping_fee: 0,
    paid_amount: 0,
    expected_delivery_at: todayIsoDate(),
    cancel_reason: '',
    note: '',
    internal_note: '',
    attachment_media_ids: [],
    items: [createDefaultOrderItem()],
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng số tiền VNĐ theo chuẩn phân cách hàng nghìn Việt Nam.
 * =====================================================================
 *
 * INPUT: value (number|string|null).
 * OUTPUT: string (ví dụ `'150.000 đ'`).
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
export function formatOrderMoney(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0 đ'

  return `${new Intl.NumberFormat('vi-VN').format(num)} đ`
}
