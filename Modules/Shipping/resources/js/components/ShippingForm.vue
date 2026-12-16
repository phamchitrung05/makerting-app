<!--
  =====================================================================
  CHỨC NĂNG FILE: Form tạo và chỉnh sửa phiếu xuất kho / giao hàng (`ShippingForm`).
  =====================================================================

  Dùng chung cho cả `ShippingCreate` và `ShippingEdit`:
  - Hỗ trợ 2 chế độ: `Xuất từ kho ký gửi` (chọn nhiều lô `CustomerStock`
    của cùng 1 khách hàng, giới hạn số lượng <= `remaining_qty`) và `Giao đơn
    lấy 1 lần` (gắn `Order` hoặc nhập dòng hàng thủ công).
  - Tự động gợi ý tên, SĐT, địa chỉ người nhận từ hồ sơ `Customer` nhưng cho
    phép sửa riêng cho từng chuyến giao tới chi nhánh/đại lý khác.
  - Quản lý `shipping_fee` độc lập cho từng đợt, không sửa `orders.shipping_fee`.
  - Khi `is_stock_deducted = true`, khóa chỉnh sửa `shipment_type`, `customer_id`
    và danh sách dòng hàng để đảm bảo sổ cái `CustomerStock` luôn khớp tuyệt đối.

  CÁC HÀM/COMPUTED TRONG FILE:
  - loadCustomerSuggestions() / loadOrderSuggestions() / refreshAvailableStocks().
  - addStockRow() / addAllAvailableStocks() / addManualItem() / removeItem().
  - applyPrefillContext() / applyOrderItems(): nạp ngữ cảnh tạo nhanh.
  - submit(): validate form và emit `'submit'` với payload chuẩn.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mode`, `initialData`, `prefillContext`, `shipmentTypeOptions`,
            `statusOptions`, `methodOptions`, `saving`, `errors`.
  - OUTPUT: Emit `'submit'` payload JSON và expose `{ submit }`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import MediaAttachmentListField from '@modules/Media/resources/js/components/MediaAttachmentListField.vue'
import { formatShippingMoney, formatShippingQty } from '../data/shippingStaticData'
import { shippingApi } from '../services/shippingApi'

defineOptions({ name: 'ShippingForm' })

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  prefillContext: { type: Object, default: null },
  shipmentTypeOptions: { type: Array, default: () => [] },
  statusOptions: { type: Array, default: () => [] },
  methodOptions: { type: Array, default: () => [] },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit'])

const formRef = ref(null)

const form = ref({
  shipment_code: '',
  shipment_type: 'consignment_dispatch',
  customer_id: null,
  order_id: null,
  shipping_method: 'local_courier',
  carrier_name: '',
  tracking_code: '',
  recipient_name: '',
  recipient_phone: '',
  shipping_address: '',
  shipping_fee: 0,
  status: 'dispatched',
  expected_at: '',
  note: '',
  proof_media_ids: [],
  items: [],
})

const customerOptions = ref([])
const customerSearch = shallowRef('')
const loadingCustomers = shallowRef(false)
const selectedCustomer = ref(null)

const orderOptions = ref([])
const orderSearch = shallowRef('')
const loadingOrders = shallowRef(false)

const availableStocks = ref([])
const loadingStocks = shallowRef(false)
const pickStockId = shallowRef(null)

let customerDebounce = null
let orderDebounce = null
let hydrating = false

const isEdit = computed(() => props.mode === 'edit')
const isStockLocked = computed(() => Boolean(props.initialData?.is_stock_deducted))
const isConsignment = computed(() => form.value.shipment_type === 'consignment_dispatch')

const totalQty = computed(() =>
  form.value.items.reduce((sum, row) => sum + Math.max(0, Number(row.quantity) || 0), 0),
)

const createStatuses = computed(() =>
  (props.statusOptions || []).filter(opt => !['returned', 'cancelled'].includes(opt.value)),
)

const selectableStatuses = computed(() => {
  if (!isEdit.value)
    return createStatuses.value

  if (isStockLocked.value)
    return (props.statusOptions || []).filter(opt => opt.value !== 'pending')

  return props.statusOptions || []
})

const unusedStocks = computed(() => {
  const usedIds = new Set(form.value.items.map(r => Number(r.customer_stock_id)).filter(Boolean))

  return availableStocks.value.filter(s => !usedIds.has(Number(s.id)))
})

/**
 * =====================================================================
 * CHỨC NĂNG: Chuyển ISO datetime từ API về giá trị `YYYY-MM-DDTHH:mm` cho input.
 * =====================================================================
 *
 * INPUT: iso (string|null).
 * OUTPUT: string.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function toDateTimeLocal(iso) {
  if (!iso)
    return ''

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return ''

  const pad = n => String(n).padStart(2, '0')

  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp danh sách khách hàng theo từ khóa tìm kiếm cho Autocomplete.
 * =====================================================================
 *
 * INPUT: q (string).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `customerOptions`.
 * =====================================================================
 */
async function loadCustomerSuggestions(q = '') {
  loadingCustomers.value = true
  try {
    const res = await shippingApi.lookupCustomers({ q })
    const rows = Array.isArray(res?.items) ? res.items : []

    if (selectedCustomer.value && !rows.some(c => Number(c.id) === Number(selectedCustomer.value.id)))
      rows.unshift(selectedCustomer.value)

    customerOptions.value = rows
  } catch {
    // Giữ nguyên danh sách hiện tại nếu mạng chập chờn.
  } finally {
    loadingCustomers.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp danh sách đơn hàng gợi ý (lọc theo khách hàng đang chọn nếu có).
 * =====================================================================
 *
 * INPUT: q (string).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `orderOptions`.
 * =====================================================================
 */
async function loadOrderSuggestions(q = '') {
  loadingOrders.value = true
  try {
    const res = await shippingApi.lookupOrders({
      q,
      customer_id: form.value.customer_id || undefined,
    })

    orderOptions.value = Array.isArray(res?.items) ? res.items : []
  } catch {
    // Giữ nguyên danh sách đơn hiện có.
  } finally {
    loadingOrders.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tải các lô `CustomerStock` còn tồn khả dụng của khách hàng hiện tại.
 * =====================================================================
 *
 * INPUT: Không có (đọc `form.customer_id`).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `availableStocks`.
 * =====================================================================
 */
async function refreshAvailableStocks() {
  if (!form.value.customer_id) {
    availableStocks.value = []

    return
  }

  loadingStocks.value = true
  try {
    const res = await shippingApi.lookupContext({
      customer_id: form.value.customer_id,
    })

    availableStocks.value = Array.isArray(res?.available_stocks) ? res.available_stocks : []
  } catch {
    availableStocks.value = []
  } finally {
    loadingStocks.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Khi chọn khách hàng mới, tự gợi ý người nhận và tải lô ký gửi của khách.
 * =====================================================================
 *
 * INPUT: customerId (number|null).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Điền `recipient_name/phone/shipping_address` nếu trống, tải `availableStocks`.
 * =====================================================================
 */
async function handleCustomerChange(customerId) {
  if (hydrating)
    return

  const found = customerOptions.value.find(c => Number(c.id) === Number(customerId)) || null

  selectedCustomer.value = found
  if (found) {
    if (!form.value.recipient_name)
      form.value.recipient_name = found.name || ''
    if (!form.value.recipient_phone)
      form.value.recipient_phone = found.phone || ''
    if (!form.value.shipping_address)
      form.value.shipping_address = found.address || ''
  }

  if (isConsignment.value && !isStockLocked.value)
    form.value.items = []

  await Promise.all([refreshAvailableStocks(), loadOrderSuggestions()])
}

/**
 * =====================================================================
 * CHỨC NĂNG: Điền sẵn thông tin từ `Customer` mới chọn sang ô Người nhận chuyến này.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Ghi đè `recipient_name`, `recipient_phone`, `shipping_address`.
 * =====================================================================
 */
function copyCustomerToRecipient() {
  if (!selectedCustomer.value)
    return

  form.value.recipient_name = selectedCustomer.value.name || ''
  form.value.recipient_phone = selectedCustomer.value.phone || ''
  form.value.shipping_address = selectedCustomer.value.address || ''
}

/**
 * =====================================================================
 * CHỨC NĂNG: Thêm một lô `CustomerStock` cụ thể vào danh sách dòng xuất của phiếu.
 * =====================================================================
 *
 * INPUT: stock (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Đẩy 1 dòng vào `form.value.items` và xóa `pickStockId`.
 * =====================================================================
 */
function addStockRow(stock) {
  if (!stock?.id)
    return

  const exists = form.value.items.some(row => Number(row.customer_stock_id) === Number(stock.id))
  if (exists)
    return

  form.value.items.push({
    customer_stock_id: stock.id,
    stock_code: stock.stock_code,
    stock_remaining_qty: Number(stock.remaining_qty || 0),
    order_id: stock.order_id,
    order_code: stock.order_code,
    order_item_id: stock.order_item_id,
    product_name: stock.product_name,
    variant_name: stock.variant_name || '',
    sku: stock.sku || '',
    unit: stock.unit || 'cái',
    quantity: Math.min(Number(stock.remaining_qty || 1), Math.max(1, Number(stock.remaining_qty || 1))),
    note: '',
  })

  pickStockId.value = null
}

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp toàn bộ các lô còn tồn của khách hàng vào bảng xuất hàng.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Thêm hết `unusedStocks` vào `form.value.items`.
 * =====================================================================
 */
function addAllAvailableStocks() {
  unusedStocks.value.forEach(stock => addStockRow(stock))
}

/**
 * =====================================================================
 * CHỨC NĂNG: Thêm dòng hàng thủ công cho chế độ `Giao đơn lấy 1 lần`.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Đẩy 1 dòng trống vào `form.value.items`.
 * =====================================================================
 */
function addManualItem() {
  form.value.items.push({
    customer_stock_id: null,
    order_id: form.value.order_id || null,
    order_item_id: null,
    product_name: '',
    variant_name: '',
    sku: '',
    unit: 'cái',
    quantity: 1,
    note: '',
  })
}

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp danh sách sản phẩm từ `Order` được chọn (ở chế độ `direct_order`).
 * =====================================================================
 *
 * INPUT: orderId (number|null).
 * OUTPUT: void.
 * SIDE EFFECT: Đổ `order.items` vào `form.value.items` và tự điền khách hàng nếu chưa chọn.
 * =====================================================================
 */
function handleOrderSelect(orderId) {
  if (hydrating || !orderId)
    return

  const order = orderOptions.value.find(o => Number(o.id) === Number(orderId))
  if (!order)
    return

  if (!form.value.customer_id && order.customer) {
    selectedCustomer.value = order.customer
    if (!customerOptions.value.some(c => Number(c.id) === Number(order.customer.id)))
      customerOptions.value.unshift(order.customer)

    form.value.customer_id = order.customer.id
    copyCustomerToRecipient()
  }

  if (!isConsignment.value && !isStockLocked.value && Array.isArray(order.items) && order.items.length) {
    form.value.items = order.items.map(item => ({
      customer_stock_id: null,
      order_id: order.id,
      order_item_id: item.order_item_id,
      product_name: item.product_name,
      variant_name: item.variant_name || '',
      sku: item.sku || '',
      unit: item.unit || 'cái',
      quantity: Math.max(1, Number(item.quantity || 1)),
      note: '',
    }))
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Xóa 1 dòng sản phẩm khỏi phiếu giao (chỉ khi chưa trừ kho).
 * =====================================================================
 *
 * INPUT: idx (number).
 * OUTPUT: void.
 * SIDE EFFECT: Xóa phần tử tại vị trí `idx` của `form.value.items`.
 * =====================================================================
 */
function removeItem(idx) {
  if (isStockLocked.value)
    return

  form.value.items.splice(idx, 1)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đổ dữ liệu từ `initialData` (Edit) hoặc `prefillContext` (Create nhanh) vào form.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Đồng bộ toàn bộ `form.value`, `selectedCustomer`, `availableStocks`.
 * =====================================================================
 */
function syncFormState() {
  hydrating = true

  try {
    if (isEdit.value && props.initialData) {
      const d = props.initialData

      if (d.customer_id) {
        selectedCustomer.value = {
          id: d.customer_id,
          name: d.customer_name || `Khách #${d.customer_id}`,
          phone: d.customer_phone || '',
          address: d.shipping_address || '',
        }
        if (!customerOptions.value.some(c => Number(c.id) === Number(d.customer_id)))
          customerOptions.value.unshift(selectedCustomer.value)
      }

      form.value = {
        shipment_code: d.shipment_code || '',
        shipment_type: d.shipment_type || 'consignment_dispatch',
        customer_id: d.customer_id || null,
        order_id: d.order_id || null,
        shipping_method: d.shipping_method || 'local_courier',
        carrier_name: d.carrier_name || '',
        tracking_code: d.tracking_code || '',
        recipient_name: d.recipient_name || '',
        recipient_phone: d.recipient_phone || '',
        shipping_address: d.shipping_address || '',
        shipping_fee: Number(d.shipping_fee || 0),
        status: d.status || 'pending',
        expected_at: toDateTimeLocal(d.expected_at),
        note: d.note || '',
        proof_media_ids: Array.isArray(d.proof_media_ids) ? [...d.proof_media_ids] : [],
        items: Array.isArray(d.items)
          ? d.items.map(row => ({ ...row }))
          : [],
      }

      return
    }

    // Chế độ Tạo mới kèm Prefill Context (`?customer_id=...&order_id=...&stock_id=...`)
    const ctx = props.prefillContext
    if (!ctx)
      return

    if (ctx.customer) {
      selectedCustomer.value = ctx.customer
      if (!customerOptions.value.some(c => Number(c.id) === Number(ctx.customer.id)))
        customerOptions.value.unshift(ctx.customer)

      form.value.customer_id = ctx.customer.id
      form.value.recipient_name = ctx.customer.name || ''
      form.value.recipient_phone = ctx.customer.phone || ''
      form.value.shipping_address = ctx.customer.address || ''
    }

    if (ctx.order) {
      form.value.order_id = ctx.order.id
      if (!orderOptions.value.some(o => Number(o.id) === Number(ctx.order.id)))
        orderOptions.value.unshift(ctx.order)
    }

    const stocks = Array.isArray(ctx.available_stocks) ? ctx.available_stocks : []

    availableStocks.value = stocks

    if (ctx.selected_stock) {
      form.value.shipment_type = 'consignment_dispatch'
      form.value.items = []
      addStockRow(ctx.selected_stock)
    } else if (stocks.length > 0) {
      form.value.shipment_type = 'consignment_dispatch'
      form.value.items = []
      stocks.forEach(s => addStockRow(s))
    } else if (ctx.order && ctx.order.order_type === 'one_time') {
      form.value.shipment_type = 'direct_order'
      form.value.items = (ctx.order.items || []).map(item => ({
        customer_stock_id: null,
        order_id: ctx.order.id,
        order_item_id: item.order_item_id,
        product_name: item.product_name,
        variant_name: item.variant_name || '',
        sku: item.sku || '',
        unit: item.unit || 'cái',
        quantity: Math.max(1, Number(item.quantity || 1)),
        note: '',
      }))
    }
  } finally {
    hydrating = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Validate dữ liệu form và emit sự kiện `'submit'` cho parent.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Emit `'submit'` với payload đã làm sạch.
 * =====================================================================
 */
async function submit() {
  const result = await formRef.value?.validate()
  if (result && !result.valid)
    return

  const payload = {
    shipment_type: form.value.shipment_type,
    customer_id: form.value.customer_id || null,
    order_id: form.value.order_id || null,
    shipping_method: form.value.shipping_method,
    carrier_name: form.value.carrier_name || null,
    tracking_code: form.value.tracking_code || null,
    recipient_name: form.value.recipient_name || null,
    recipient_phone: form.value.recipient_phone || null,
    shipping_address: form.value.shipping_address || null,
    shipping_fee: Number(form.value.shipping_fee || 0),
    status: form.value.status,
    expected_at: form.value.expected_at || null,
    note: form.value.note || null,
    proof_media_ids: form.value.proof_media_ids,
    items: form.value.items.map(row => ({
      customer_stock_id: form.value.shipment_type === 'consignment_dispatch' ? row.customer_stock_id : null,
      order_id: row.order_id || form.value.order_id || null,
      order_item_id: row.order_item_id || null,
      product_name: row.product_name || null,
      variant_name: row.variant_name || null,
      sku: row.sku || null,
      unit: row.unit || 'cái',
      quantity: Math.max(1, Number(row.quantity) || 1),
      note: row.note || null,
    })),
  }

  if (!isEdit.value && form.value.shipment_code)
    payload.shipment_code = form.value.shipment_code

  emit('submit', payload)
}

watch(customerSearch, val => {
  clearTimeout(customerDebounce)
  customerDebounce = setTimeout(() => {
    loadCustomerSuggestions(val || '')
  }, 250)
})

watch(orderSearch, val => {
  clearTimeout(orderDebounce)
  orderDebounce = setTimeout(() => {
    loadOrderSuggestions(val || '')
  }, 250)
})

watch(
  () => [props.initialData, props.prefillContext],
  () => {
    syncFormState()
    if (form.value.customer_id)
      refreshAvailableStocks()
  },
  { immediate: true },
)

onMounted(() => {
  loadCustomerSuggestions('')
  loadOrderSuggestions('')
})

defineExpose({ submit })
</script>

<template>
  <VForm
    ref="formRef"
    @submit.prevent="submit"
  >
    <VAlert
      v-if="isStockLocked"
      color="info"
      variant="tonal"
      icon="tabler-lock"
      class="mb-6"
    >
      Phiếu này đã trừ tồn kho ký gửi (<strong>is_stock_deducted</strong>). Danh sách hàng hóa và khách hàng đã được khóa để giữ khớp sổ cái; bạn vẫn có thể cập nhật vận đơn, cước phí, người nhận, ảnh ký nhận hoặc chuyển trạng thái Hoàn/Hủy để hoàn kho.
    </VAlert>

    <VRow>
      <!-- Cột trái: Khách hàng, Người nhận, Sản phẩm xuất/giao & Ảnh bằng chứng -->
      <VCol
        cols="12"
        md="8"
      >
        <!-- Khối 1: Khách hàng & Loại phiếu -->
        <VCard class="mb-6">
          <VCardItem>
            <VCardTitle>Khách hàng & Nguồn xuất hàng</VCardTitle>
            <VCardSubtitle>
              Chọn xuất từ Kho hàng ký gửi (nhiều lô cùng khách) hoặc giao thẳng đơn lấy 1 lần
            </VCardSubtitle>
          </VCardItem>

          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppSelect
                  v-model="form.shipment_type"
                  label="Loại phiếu giao"
                  :items="shipmentTypeOptions"
                  item-title="label"
                  item-value="value"
                  :disabled="saving || isStockLocked"
                  :error-messages="errors.shipment_type"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppAutocomplete
                  v-model="form.customer_id"
                  v-model:search="customerSearch"
                  label="Khách hàng"
                  placeholder="Tìm tên hoặc SĐT khách..."
                  :items="customerOptions"
                  item-title="name"
                  item-value="id"
                  :loading="loadingCustomers"
                  :disabled="saving || isStockLocked"
                  :error-messages="errors.customer_id"
                  clearable
                  @update:model-value="handleCustomerChange"
                >
                  <template #item="{ props: itemProps, item }">
                    <VListItem
                      v-bind="itemProps"
                      :subtitle="item.raw.phone || item.raw.address || ''"
                    />
                  </template>
                </AppAutocomplete>
              </VCol>

              <VCol
                v-if="!isConsignment"
                cols="12"
              >
                <AppAutocomplete
                  v-model="form.order_id"
                  v-model:search="orderSearch"
                  label="Đơn hàng giao thẳng (tùy chọn)"
                  placeholder="Chọn mã đơn ORD-... để nạp sẵn sản phẩm"
                  :items="orderOptions"
                  item-title="order_code"
                  item-value="id"
                  :loading="loadingOrders"
                  :disabled="saving || isStockLocked"
                  :error-messages="errors.order_id"
                  clearable
                  @update:model-value="handleOrderSelect"
                >
                  <template #item="{ props: itemProps, item }">
                    <VListItem
                      v-bind="itemProps"
                      :subtitle="item.raw.customer?.name ? `${item.raw.customer.name} • ${item.raw.items?.length || 0} dòng` : ''"
                    />
                  </template>
                </AppAutocomplete>
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <!-- Khối 2: Danh sách sản phẩm xuất kho / giao hàng -->
        <VCard class="mb-6">
          <VCardItem>
            <VCardTitle>
              {{ isConsignment ? 'Các lô ký gửi xuất trong đợt này' : 'Danh sách hàng hóa giao đợt này' }}
            </VCardTitle>
            <VCardSubtitle>
              Tổng cộng: <strong>{{ form.items.length }}</strong> dòng •
              <strong>{{ formatShippingQty(totalQty) }}</strong> đơn vị sản phẩm
            </VCardSubtitle>

            <template #append>
              <VBtn
                v-if="isConsignment && unusedStocks.length > 0 && !isStockLocked"
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-playlist-add"
                @click="addAllAvailableStocks"
              >
                Nạp tất cả lô còn tồn ({{ unusedStocks.length }})
              </VBtn>

              <VBtn
                v-else-if="!isConsignment && !isStockLocked"
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-plus"
                @click="addManualItem"
              >
                Thêm dòng hàng
              </VBtn>
            </template>
          </VCardItem>

          <VDivider />

          <VCardText>
            <!-- Bộ chọn thêm lô ký gửi còn tồn -->
            <VRow
              v-if="isConsignment && !isStockLocked"
              class="mb-4"
            >
              <VCol cols="12">
                <AppSelect
                  v-model="pickStockId"
                  label="Thêm lô từ Kho ký gửi của khách"
                  :placeholder="form.customer_id ? (loadingStocks ? 'Đang tải danh sách lô...' : (unusedStocks.length ? 'Chọn lô hàng còn tồn để thêm vào phiếu xuất' : 'Khách chưa có hoặc đã chọn hết lô còn tồn')) : 'Vui lòng chọn Khách hàng trước'"
                  :items="unusedStocks"
                  :item-title="s => `${s.stock_code} • ${s.product_name} (Còn: ${formatShippingQty(s.remaining_qty)} ${s.unit})`"
                  item-value="id"
                  :loading="loadingStocks"
                  :disabled="saving || !form.customer_id || !unusedStocks.length"
                  clearable
                  @update:model-value="id => addStockRow(unusedStocks.find(s => Number(s.id) === Number(id)))"
                />
              </VCol>
            </VRow>

            <VAlert
              v-if="errors.items"
              type="error"
              variant="tonal"
              class="mb-4"
            >
              {{ Array.isArray(errors.items) ? errors.items[0] : errors.items }}
            </VAlert>

            <div
              v-if="!form.items.length"
              class="text-center py-8 text-medium-emphasis border rounded border-dashed"
            >
              {{ isConsignment ? 'Chưa chọn lô hàng ký gửi nào cho đợt xuất này.' : 'Chưa có sản phẩm nào. Hãy chọn đơn hàng hoặc bấm "Thêm dòng hàng".' }}
            </div>

            <VTable
              v-else
              class="text-no-wrap"
            >
              <thead>
                <tr>
                  <th>Sản phẩm / Lô nguồn</th>
                  <th
                    v-if="isConsignment"
                    class="text-end"
                  >
                    Tồn khả dụng
                  </th>
                  <th style="width: 145px;">
                    Số lượng xuất
                  </th>
                  <th style="width: 180px;">
                    Ghi chú dòng
                  </th>
                  <th
                    v-if="!isStockLocked"
                    class="text-end"
                  >
                    Xóa
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="(row, idx) in form.items"
                  :key="row.customer_stock_id ? `stk-${row.customer_stock_id}` : `row-${idx}`"
                >
                  <td>
                    <template v-if="isConsignment">
                      <div class="font-weight-medium">
                        {{ row.product_name }}
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        <span class="text-primary font-weight-medium">{{ row.stock_code }}</span>
                        <span v-if="row.variant_name"> • {{ row.variant_name }}</span>
                        <span v-if="row.order_code"> • Đơn {{ row.order_code }}</span>
                      </div>
                    </template>
                    <template v-else>
                      <div class="d-flex flex-column gap-2 py-2">
                        <AppTextField
                          v-model="row.product_name"
                          density="compact"
                          placeholder="Tên sản phẩm *"
                          :disabled="saving || isStockLocked"
                          :error-messages="errors[`items.${idx}.product_name`]"
                        />
                        <div class="d-flex gap-2">
                          <AppTextField
                            v-model="row.variant_name"
                            density="compact"
                            placeholder="Biến thể / Quy cách"
                            :disabled="saving || isStockLocked"
                          />
                          <AppTextField
                            v-model="row.unit"
                            density="compact"
                            placeholder="Đơn vị"
                            style="max-width: 90px;"
                            :disabled="saving || isStockLocked"
                          />
                        </div>
                      </div>
                    </template>
                  </td>

                  <td
                    v-if="isConsignment"
                    class="text-end"
                  >
                    <span class="font-weight-medium text-success">
                      {{ formatShippingQty(row.stock_remaining_qty ?? 0) }} {{ row.unit }}
                    </span>
                  </td>

                  <td>
                    <AppTextField
                      v-model.number="row.quantity"
                      type="number"
                      density="compact"
                      min="1"
                      :max="isConsignment && !isStockLocked && row.stock_remaining_qty ? row.stock_remaining_qty : undefined"
                      :suffix="row.unit || 'cái'"
                      :disabled="saving || isStockLocked"
                      :error-messages="errors[`items.${idx}.quantity`]"
                    />
                  </td>

                  <td>
                    <AppTextField
                      v-model="row.note"
                      density="compact"
                      placeholder="Ghi chú..."
                      :disabled="saving || isStockLocked"
                    />
                  </td>

                  <td
                    v-if="!isStockLocked"
                    class="text-end"
                  >
                    <IconBtn
                      size="small"
                      color="error"
                      :disabled="saving"
                      @click="removeItem(idx)"
                    >
                      <VIcon icon="tabler-trash" />
                    </IconBtn>
                  </td>
                </tr>
              </tbody>
            </VTable>
          </VCardText>
        </VCard>

        <!-- Khối 3: Thông tin người nhận riêng cho đợt giao này -->
        <VCard class="mb-6">
          <VCardItem>
            <VCardTitle>Thông tin người nhận chuyến này</VCardTitle>
            <VCardSubtitle>
              Gợi ý từ hồ sơ Khách hàng, có thể chỉnh riêng nếu giao tới chi nhánh hoặc kho khác
            </VCardSubtitle>

            <template #append>
              <VBtn
                v-if="selectedCustomer"
                size="small"
                variant="tonal"
                color="secondary"
                prepend-icon="tabler-copy"
                :disabled="saving"
                @click="copyCustomerToRecipient"
              >
                Lấy lại từ hồ sơ khách
              </VBtn>
            </template>
          </VCardItem>

          <VCardText>
            <VRow>
              <VCol
                cols="12"
                sm="6"
              >
                <AppTextField
                  v-model="form.recipient_name"
                  label="Tên người nhận"
                  placeholder="Tên người nhận hàng..."
                  :disabled="saving"
                  :error-messages="errors.recipient_name"
                />
              </VCol>

              <VCol
                cols="12"
                sm="6"
              >
                <AppTextField
                  v-model="form.recipient_phone"
                  label="SĐT người nhận"
                  placeholder="09xx..."
                  :disabled="saving"
                  :error-messages="errors.recipient_phone"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="form.shipping_address"
                  label="Địa chỉ giao nhận chi tiết"
                  rows="2"
                  placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành hoặc tên chành xe..."
                  :disabled="saving"
                  :error-messages="errors.shipping_address"
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <!-- Khối 4: Ảnh kiện hàng & biên bản ký nhận -->
        <MediaAttachmentListField
          v-model="form.proof_media_ids"
          slot-name="shipping.proofs"
          title="Ảnh kiện hàng & biên bản ký nhận"
          subtitle="Lưu ảnh đóng gói, tem vận đơn hoặc phiếu ký nhận của chuyến giao"
          folder="shipping"
          :disabled="saving"
          :error-messages="errors.proof_media_ids"
        />
      </VCol>

      <!-- Cột phải: Vận chuyển, Trạng thái, Cước phí chuyến & Ghi chú -->
      <VCol
        cols="12"
        md="4"
      >
        <VCard class="mb-6">
          <VCardItem>
            <VCardTitle>Vận chuyển & Trạng thái</VCardTitle>
          </VCardItem>

          <VCardText>
            <VRow>
              <VCol
                v-if="!isEdit"
                cols="12"
              >
                <AppTextField
                  v-model="form.shipment_code"
                  label="Mã phiếu giao (bỏ trống tự sinh)"
                  placeholder="VD: SHP-20261216-XXXX"
                  :disabled="saving"
                  :error-messages="errors.shipment_code"
                />
              </VCol>

              <VCol cols="12">
                <AppSelect
                  v-model="form.status"
                  label="Trạng thái phiếu"
                  :items="selectableStatuses"
                  item-title="label"
                  item-value="value"
                  :disabled="saving"
                  :error-messages="errors.status"
                />
              </VCol>

              <VCol cols="12">
                <AppSelect
                  v-model="form.shipping_method"
                  label="Hình thức vận chuyển"
                  :items="methodOptions"
                  item-title="label"
                  item-value="value"
                  :disabled="saving"
                  :error-messages="errors.shipping_method"
                />
              </VCol>

              <VCol cols="12">
                <AppTextField
                  v-model="form.carrier_name"
                  label="Đơn vị vận chuyển / Chành xe"
                  placeholder="VD: Giao Hàng Nhanh, Xe Thành Bưởi..."
                  :disabled="saving"
                  :error-messages="errors.carrier_name"
                />
              </VCol>

              <VCol cols="12">
                <AppTextField
                  v-model="form.tracking_code"
                  label="Mã vận đơn / Số xe"
                  placeholder="Nhập mã vận đơn..."
                  :disabled="saving"
                  :error-messages="errors.tracking_code"
                />
              </VCol>

              <VCol cols="12">
                <AppTextField
                  v-model.number="form.shipping_fee"
                  type="number"
                  min="0"
                  label="Cước phí chuyến giao này (₫)"
                  hint="Lưu riêng cho từng đợt, không làm thay đổi tổng tiền đơn đã chốt"
                  persistent-hint
                  :disabled="saving"
                  :error-messages="errors.shipping_fee"
                />
                <div class="text-caption text-medium-emphasis mt-1">
                  Hiển thị: <strong>{{ formatShippingMoney(form.shipping_fee) }}</strong>
                </div>
              </VCol>

              <VCol cols="12">
                <AppTextField
                  v-model="form.expected_at"
                  type="datetime-local"
                  label="Dự kiến giao"
                  :disabled="saving"
                  :error-messages="errors.expected_at"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="form.note"
                  label="Ghi chú nội bộ đợt xuất"
                  rows="3"
                  placeholder="VD: Khách dặn giao buổi sáng, gọi trước 30 phút..."
                  :disabled="saving"
                  :error-messages="errors.note"
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>
  </VForm>
</template>
