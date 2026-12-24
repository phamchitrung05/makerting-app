<!--
  =====================================================================
  CHỨC NĂNG FILE: Form dùng chung cho Tạo mới và Chỉnh sửa đơn hàng (`OrderForm`).
  =====================================================================

  Quản lý state form đặt hàng đa phần (khách hàng, đính kèm, tab phải thông
  tin đơn & phân loại `order_type`, repeater sản phẩm và tổng kết thanh toán),
  kèm khóa bảo vệ sửa `items`/`order_type` khi đơn ký gửi đã nhập kho.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - hydrateFromInitial(data): nạp dữ liệu đơn có sẵn vào reactive `form`.
  - buildPayload(): chuẩn hóa payload gửi POST/PUT API.
  - handleSubmit(): validate form, focus tab lỗi và emit `'submit'`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mode`, `initialData`, options danh mục, `saving`, `errors`.
  - OUTPUT: Emit `'submit'` kèm payload đơn hàng hợp lệ.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import MediaAttachmentListField from '@modules/Media/resources/js/components/MediaAttachmentListField.vue'
import { ORDER_SERVICE_FEE_RATE, createDefaultOrderForm, createDefaultOrderItem } from '../data/orderStaticData'
import { buildOrderReservedByKey } from '../utils/orderItemHelpers'
import OrderAttachmentsPanel from './OrderAttachmentsPanel.vue'
import OrderCustomerCard from './OrderCustomerCard.vue'
import OrderItemsCard from './OrderItemsCard.vue'
import OrderRightTabsCard from './OrderRightTabsCard.vue'
import OrderSummaryCard from './OrderSummaryCard.vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  statusItems: { type: Array, default: () => [] },
  paymentStatusItems: { type: Array, default: () => [] },
  paymentMethodItems: { type: Array, default: () => [] },
  sourceItems: { type: Array, default: () => [] },
  orderTypeItems: { type: Array, default: () => [] },
  productServices: { type: Array, default: () => [] },
  shippingMethodItems: { type: Array, default: () => [] },
  shippingDriverItems: { type: Array, default: () => [] },
  paymentManaged: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  locked: { type: Boolean, default: false },
  attachmentsSaving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit', 'updateAttachments'])

defineOptions({ name: 'OrderForm' })

const isStockLocked = computed(() => Boolean(props.initialData?.consignment_stock_locked))

const route = useRoute()
const snackbar = useSnackbar()
const { dateFormat, ensureSiteDateFormat, formatDate, toIsoDate } = useSiteDateFormat()
const formRef = ref(null)
const rightTabsRef = ref(null)
const form = reactive(createDefaultOrderForm())

onMounted(async () => {
  if (props.mode === 'create' && form.expected_delivery_at)
    form.expected_delivery_at = formatDate(form.expected_delivery_at, '')

  if (props.mode === 'create' && !form.customer_id && route.query?.customer_id) {
    const qId = Number(route.query.customer_id)
    if (Number.isFinite(qId) && qId > 0)
      form.customer_id = qId
  }

  await ensureSiteDateFormat()
  if (props.mode === 'create' && form.expected_delivery_at)
    form.expected_delivery_at = formatDate(toIsoDate(form.expected_delivery_at) || form.expected_delivery_at, '')
})

function hydrateFromInitial(data) {
  if (!data)
    return

  form.order_code = data.order_code || ''
  form.customer_id = data.customer_id ?? null
  form.create_customer = false
  form.conversation_id = data.conversation_id ?? null
  form.customer_name = data.customer_name || ''
  form.customer_brand_name = data.customer?.brand_name || ''
  form.customer_phone = data.customer_phone || ''
  form.customer_address = data.customer_address || ''
  form.customer_note = ''
  form.status = data.status || 'pending'
  form.payment_status = data.payment_status || 'unpaid'
  form.payment_method = data.payment_method || 'bank_transfer'
  form.source = data.source || 'admin'
  form.order_type = data.order_type || 'one_time'
  form.is_urgent = Boolean(data.is_urgent)
  form.delivery_type = data.delivery_type || (form.order_type === 'consignment' ? 'multiple' : 'one_time')
  form.shipping_method = data.shipping_method || 'pickup'
  form.shipping_method_id = data.shipping_method_id ?? null
  form.shipping_method_name = data.shipping_method_name || ''
  form.shipping_driver_id = data.shipping_driver_id ?? null
  form.driver_name = data.driver_name || ''
  form.driver_phone = data.driver_phone || ''
  form.driver_vehicle_plate = data.driver_vehicle_plate || ''
  form.shipping_tracking_code = data.shipping_tracking_code || ''
  form.discount_amount = Number(data.discount_amount ?? 0)
  form.shipping_fee = Number(data.shipping_fee ?? 0)
  form.paid_amount = Number(data.paid_amount ?? 0)
  form.expected_delivery_at = formatDate(data.expected_delivery_at, '')
  form.cancel_reason = data.cancel_reason || ''
  form.note = data.note || ''
  form.internal_note = data.internal_note || ''
  form.attachment_media_ids = Array.isArray(data.attachment_media_ids)
    ? data.attachment_media_ids.map(id => Number(id)).filter(id => id > 0)
    : []
  form.items = Array.isArray(data.items) && data.items.length
    ? data.items.map(item => ({
      product_id: item?.product_id ?? null,
      product_variant_id: item?.product_variant_id ?? null,
      product_name: item?.product_name || '',
      variant_name: item?.variant_name || '',
      sku: item?.sku || '',
      unit: item?.unit || 'cái',
      quantity: Math.max(1, Number(item?.quantity || 1)),
      unit_price: Math.max(0, Number(item?.unit_price || 0)),
      specifications_note: item?.specifications_note || '',
      note: item?.note || '',
      product_service_id: item?.product_service_id ?? null,
      service_name: item?.service_name || '',
      service_unit_price: Math.max(0, Number(item?.service_unit_price || 0)),
      service_total: Math.max(0, Number(item?.service_total || 0)),
      attachment_media_ids: Array.isArray(item?.attachment_media_ids)
        ? item.attachment_media_ids.map(id => Number(id)).filter(id => id > 0)
        : [],
    }))
    : [createDefaultOrderItem()]

  form._reserved_by_key = buildOrderReservedByKey(data)
  form._reserved_revision = Number(form._reserved_revision || 0) + 1
}

watch(
  () => props.initialData,
  val => hydrateFromInitial(val),
  { immediate: true },
)

watch(dateFormat, () => {
  if (props.initialData?.expected_delivery_at)
    form.expected_delivery_at = formatDate(props.initialData.expected_delivery_at, '')
  else if (form.expected_delivery_at)
    form.expected_delivery_at = formatDate(toIsoDate(form.expected_delivery_at) || form.expected_delivery_at, '')
})

function buildPayload() {
  const hasSelectedCustomer = Boolean(form.customer_id)

  const items = (form.items || []).map(item => ({
    product_id: item?.product_id ? Number(item.product_id) : null,
    product_variant_id: item?.product_variant_id ? Number(item.product_variant_id) : null,
    product_name: String(item?.product_name || '').trim(),
    variant_name: String(item?.variant_name || '').trim() || null,
    sku: String(item?.sku || '').trim() || null,
    unit: String(item?.unit || '').trim() || 'cái',
    quantity: Math.max(1, Number(item?.quantity || 1)),
    unit_price: Math.max(0, Number(item?.unit_price || 0)),
    specifications_note: String(item?.specifications_note || '').trim() || null,
    note: String(item?.note || '').trim() || null,
    product_service_id: item?.product_service_id ? Number(item.product_service_id) : null,
    service_unit_price: Math.max(0, Number(item?.service_unit_price || 0)),
    attachment_media_ids: Array.isArray(item?.attachment_media_ids)
      ? item.attachment_media_ids.map(id => Number(id)).filter(id => id > 0)
      : [],
  }))

  const subtotal = items.reduce((sum, item) => sum + (item.quantity * item.unit_price), 0)

  const serviceFee = items.reduce((sum, item) => {
    if (item.product_service_id)
      return sum + (item.quantity * item.service_unit_price)

    return item.specifications_note ? sum + (item.quantity * ORDER_SERVICE_FEE_RATE) : sum
  }, 0)

  const discount = Math.max(0, Number(form.discount_amount || 0))
  const shipping = Math.max(0, Number(form.shipping_fee || 0))
  const totalAmount = Math.max(0, subtotal + serviceFee - discount + shipping)
  const paidAmount = Math.max(0, Number(form.paid_amount || 0))

  let paymentStatus = form.payment_status || 'unpaid'
  if (paymentStatus !== 'refunded') {
    if (totalAmount > 0 && paidAmount >= totalAmount)
      paymentStatus = 'paid'
    else if (paidAmount > 0)
      paymentStatus = 'partial'
    else
      paymentStatus = 'unpaid'
  }

  const payload = {
    customer_id: hasSelectedCustomer ? Number(form.customer_id) : null,
    create_customer: !hasSelectedCustomer && Boolean(form.create_customer),
    conversation_id: form.conversation_id ? Number(form.conversation_id) : null,
    status: form.status || 'pending',
    payment_status: paymentStatus,
    payment_method: form.payment_method || null,
    source: form.source || 'admin',
    order_type: form.order_type || 'one_time',
    is_urgent: Boolean(form.is_urgent),
    delivery_type: form.order_type === 'consignment' ? 'multiple' : (form.delivery_type || 'one_time'),
    shipping_method: form.shipping_method || 'pickup',
    shipping_method_id: form.shipping_method_id ? Number(form.shipping_method_id) : null,
    shipping_driver_id: form.shipping_driver_id ? Number(form.shipping_driver_id) : null,
    driver_name: String(form.driver_name || '').trim() || null,
    driver_phone: String(form.driver_phone || '').trim() || null,
    driver_vehicle_plate: String(form.driver_vehicle_plate || '').trim() || null,
    shipping_tracking_code: String(form.shipping_tracking_code || '').trim() || null,
    discount_amount: discount,
    shipping_fee: shipping,
    paid_amount: paidAmount,
    expected_delivery_at: toIsoDate(form.expected_delivery_at),
    cancel_reason: String(form.cancel_reason || '').trim() || null,
    note: String(form.note || '').trim() || null,
    internal_note: String(form.internal_note || '').trim() || null,
    attachment_media_ids: Array.isArray(form.attachment_media_ids)
      ? form.attachment_media_ids.map(id => Number(id)).filter(id => id > 0)
      : [],
    items,
  }

  if (!hasSelectedCustomer) {
    payload.customer_name = String(form.customer_name || '').trim()
    payload.customer_brand_name = String(form.customer_brand_name || '').trim() || null
    payload.customer_phone = String(form.customer_phone || '').trim() || null
    payload.customer_address = String(form.customer_address || '').trim() || null
    payload.customer_note = String(form.customer_note || '').trim() || null
  }

  if (props.mode === 'create' && String(form.order_code || '').trim())
    payload.order_code = String(form.order_code).trim().toUpperCase()

  return payload
}

async function handleSubmit() {
  const result = await formRef.value?.validate()
  if (result && !result.valid) {
    rightTabsRef.value?.focusFirstInvalidTab(
      (result.errors || []).map(err => err?.id).filter(Boolean),
    )
    snackbar.warning('Vui lòng kiểm tra lại các thông tin bắt buộc trước khi lưu đơn hàng.')

    return
  }

  emit('submit', buildPayload())
}

/**
 * CHỨC NĂNG: Thông báo lên trang cha để lưu ngay tệp đính kèm khi đơn đã khóa chỉnh sửa nội dung.
 * INPUT: mediaIds (Array<number>). OUTPUT: void.
 */
function handleAttachmentsChange(mediaIds) {
  if (props.mode === 'edit' && props.locked)
    emit('updateAttachments', Array.isArray(mediaIds) ? mediaIds : [])
}

defineExpose({ submit: handleSubmit })
</script>

<template>
  <VForm
    ref="formRef"
    @submit.prevent="handleSubmit"
  >
    <VRow>
      <VCol
        cols="12"
        md="8"
      >
        <OrderCustomerCard
          v-model:form="form"
          :mode="props.mode"
          :errors="props.errors"
          :disabled="props.saving || props.locked"
        />

        <MediaAttachmentListField
          v-model="form.attachment_media_ids"
          slot-name="order.attachments"
          title="Tệp đính kèm"
          subtitle="Tệp thiết kế, ảnh mẫu hoặc chứng từ đơn hàng"
          :allowed-kinds="['image', 'document', 'archive', 'video']"
          :max-items="20"
          :disabled="props.saving || props.attachmentsSaving"
          :error-messages="props.errors.attachment_media_ids"
          @update:model-value="handleAttachmentsChange"
        />
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <OrderRightTabsCard
          ref="rightTabsRef"
          v-model:form="form"
          :order-type-items="props.orderTypeItems"
          :shipping-method-items="props.shippingMethodItems"
          :shipping-driver-items="props.shippingDriverItems"
          :stock-locked="isStockLocked"
          :errors="props.errors"
          :disabled="props.saving || props.locked"
        />

        <OrderAttachmentsPanel
          v-if="props.mode === 'edit'"
          :attachments="props.initialData?.attachments || []"
        />
      </VCol>

      <VCol cols="12">
        <OrderItemsCard
          v-model:form="form"
          :product-services="props.productServices"
          :stock-locked="isStockLocked"
          :errors="props.errors"
          :disabled="props.saving || props.locked"
        />
      </VCol>

      <VCol
        cols="12"
        class="pt-0"
      >
        <OrderSummaryCard
          v-model:form="form"
          :payment-managed="props.paymentManaged"
          :errors="props.errors"
          :disabled="props.saving || props.locked"
        />
      </VCol>
    </VRow>
  </VForm>
</template>
