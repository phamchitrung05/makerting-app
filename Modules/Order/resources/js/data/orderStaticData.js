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
  draft: { label: 'Đơn nháp', color: 'secondary', icon: 'tabler-file-pencil' },
  pending: { label: 'Đơn mới', color: 'warning', icon: 'tabler-clock' },
  processing: { label: 'Đang xử lý', color: 'info', icon: 'tabler-settings' },
  completed: { label: 'Hoàn thành', color: 'success', icon: 'tabler-circle-check' },
  cancelled: { label: 'Đã hủy', color: 'error', icon: 'tabler-circle-x' },
}

export const ORDER_PAYMENT_STATUS_META = {
  unpaid: { label: 'Chưa thanh toán', color: 'warning' },
  partial: { label: 'Đã đặt cọc', color: 'info' },
  paid: { label: 'Đã thanh toán', color: 'success' },
  refunded: { label: 'Hoàn tiền', color: 'secondary' },
}

export const ORDER_DELIVERY_STATUS_META = {
  not_delivered: { label: 'Chưa giao', color: 'warning', icon: 'tabler-clock' },
  partial: { label: 'Giao 1 phần', color: 'info', icon: 'tabler-truck-delivery' },
  delivered: { label: 'Đã giao', color: 'success', icon: 'tabler-circle-check' },
}

export const ORDER_TYPE_META = {
  one_time: { label: 'Hàng lấy 1 lần', color: 'secondary', icon: 'tabler-package-export' },
  consignment: { label: 'Hàng ký gửi', color: 'primary', icon: 'tabler-packages' },
}

export const ORDER_SERVICE_FEE_RATE = 170

export const ORDER_LIST_HEADERS = [
  { title: 'Mã đơn', key: 'order_code' },
  { title: 'Khách hàng', key: 'customer_name', sortable: false },
  { title: 'Ngày dự kiến giao', key: 'expected_delivery_at' },
  { title: 'Trạng thái', key: 'status', sortable: false },
  { title: 'Thanh toán', key: 'payment_status', sortable: false },
  { title: 'Giao hàng', key: 'delivery_status', sortable: false },
  { title: 'Tổng tiền', key: 'total_amount', sortable: false },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

export const ORDER_DEFAULT_OPTIONS = {
  statuses: [
    { value: 'draft', label: 'Đơn nháp', color: 'secondary', icon: 'tabler-file-pencil' },
    { value: 'pending', label: 'Đơn mới', color: 'warning', icon: 'tabler-clock' },
    { value: 'processing', label: 'Đang xử lý', color: 'info', icon: 'tabler-settings' },
    { value: 'completed', label: 'Hoàn thành', color: 'success', icon: 'tabler-circle-check' },
    { value: 'cancelled', label: 'Đã hủy', color: 'error', icon: 'tabler-circle-x' },
  ],
  payment_statuses: [
    { value: 'unpaid', label: 'Chưa thanh toán', color: 'warning' },
    { value: 'partial', label: 'Đã đặt cọc', color: 'info' },
    { value: 'paid', label: 'Đã thanh toán', color: 'success' },
    { value: 'refunded', label: 'Hoàn tiền', color: 'secondary' },
  ],
  delivery_statuses: [
    { value: 'not_delivered', label: 'Chưa giao', color: 'warning', icon: 'tabler-clock' },
    { value: 'partial', label: 'Giao 1 phần', color: 'info', icon: 'tabler-truck-delivery' },
    { value: 'delivered', label: 'Đã giao', color: 'success', icon: 'tabler-circle-check' },
  ],
  payment_methods: [
    { value: 'bank_transfer', label: 'Chuyển khoản' },
    { value: 'cash', label: 'Tiền mặt' },
  ],
  sources: [
    { value: 'admin', label: 'Tạo tại Admin', color: 'secondary' },
    { value: 'omni_inbox', label: 'Từ hộp thư OmniInbox', color: 'primary' },
    { value: 'ai_agent', label: 'Trợ lý AI chốt đơn', color: 'info' },
    { value: 'website', label: 'Website đặt hàng', color: 'success' },
  ],
  order_types: [
    { value: 'one_time', label: 'Hàng lấy 1 lần', color: 'secondary', icon: 'tabler-package-export' },
    { value: 'consignment', label: 'Hàng ký gửi', color: 'primary', icon: 'tabler-packages' },
  ],
  product_services: [],
  shipping_methods: [],
  shipping_drivers: [],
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
    note: '',
    product_service_id: null,
    service_name: '',
    service_unit_price: 0,
    service_total: 0,
    attachment_media_ids: [],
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
    customer_brand_name: '',
    customer_phone: '',
    customer_address: '',
    customer_note: '',
    status: 'pending',
    payment_status: 'unpaid',
    payment_method: 'bank_transfer',
    source: 'admin',
    order_type: 'one_time',
    is_urgent: false,
    delivery_type: 'one_time',
    shipping_method: 'pickup',
    shipping_method_id: null,
    shipping_driver_id: null,
    driver_name: '',
    driver_phone: '',
    driver_vehicle_plate: '',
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
    _reserved_by_key: {},
    _reserved_revision: 0,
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
