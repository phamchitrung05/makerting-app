/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hằng số UI, form mặc định và formatter tiền tệ cho module Order.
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

export function createDefaultOrderForm() {
  return {
    order_code: '',
    customer_id: null,
    conversation_id: null,
    customer_name: '',
    customer_phone: '',
    customer_address: '',
    status: 'pending',
    payment_status: 'unpaid',
    payment_method: 'bank_transfer',
    source: 'admin',
    discount_amount: 0,
    shipping_fee: 0,
    paid_amount: 0,
    expected_delivery_at: '',
    cancel_reason: '',
    note: '',
    internal_note: '',
    attachment_media_ids: [],
    items: [createDefaultOrderItem()],
  }
}

export function formatOrderMoney(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0 đ'

  return `${new Intl.NumberFormat('vi-VN').format(num)} đ`
}
