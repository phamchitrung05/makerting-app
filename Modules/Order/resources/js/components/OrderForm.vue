<!--
  =====================================================================
  CHỨC NĂNG FILE: Form dùng chung cho Tạo mới và Chỉnh sửa đơn hàng (`OrderForm`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { reactive, ref, watch } from 'vue'
import { createDefaultOrderForm, createDefaultOrderItem } from '../data/orderStaticData'
import OrderCustomerCard from './OrderCustomerCard.vue'
import OrderItemsCard from './OrderItemsCard.vue'
import OrderSidebarCard from './OrderSidebarCard.vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  statusItems: { type: Array, default: () => [] },
  paymentStatusItems: { type: Array, default: () => [] },
  paymentMethodItems: { type: Array, default: () => [] },
  sourceItems: { type: Array, default: () => [] },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit'])

defineOptions({ name: 'OrderForm' })

const formRef = ref(null)
const form = reactive(createDefaultOrderForm())

function hydrateFromInitial(data) {
  if (!data)
    return

  form.order_code = data.order_code || ''
  form.customer_id = data.customer_id ?? null
  form.conversation_id = data.conversation_id ?? null
  form.customer_name = data.customer_name || ''
  form.customer_phone = data.customer_phone || ''
  form.customer_address = data.customer_address || ''
  form.status = data.status || 'pending'
  form.payment_status = data.payment_status || 'unpaid'
  form.payment_method = data.payment_method || 'bank_transfer'
  form.source = data.source || 'admin'
  form.discount_amount = Number(data.discount_amount ?? 0)
  form.shipping_fee = Number(data.shipping_fee ?? 0)
  form.paid_amount = Number(data.paid_amount ?? 0)
  form.expected_delivery_at = data.expected_delivery_at ? String(data.expected_delivery_at).slice(0, 10) : ''
  form.cancel_reason = data.cancel_reason || ''
  form.note = data.note || ''
  form.internal_note = data.internal_note || ''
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
    }))
    : [createDefaultOrderItem()]
}

watch(
  () => props.initialData,
  val => hydrateFromInitial(val),
  { immediate: true },
)

function buildPayload() {
  const payload = {
    customer_id: form.customer_id ? Number(form.customer_id) : null,
    conversation_id: form.conversation_id ? Number(form.conversation_id) : null,
    customer_name: String(form.customer_name || '').trim(),
    customer_phone: String(form.customer_phone || '').trim() || null,
    customer_address: String(form.customer_address || '').trim() || null,
    status: form.status || 'pending',
    payment_status: form.payment_status || 'unpaid',
    payment_method: form.payment_method || null,
    source: form.source || 'admin',
    discount_amount: Math.max(0, Number(form.discount_amount || 0)),
    shipping_fee: Math.max(0, Number(form.shipping_fee || 0)),
    paid_amount: Math.max(0, Number(form.paid_amount || 0)),
    expected_delivery_at: String(form.expected_delivery_at || '').trim() || null,
    cancel_reason: String(form.cancel_reason || '').trim() || null,
    note: String(form.note || '').trim() || null,
    internal_note: String(form.internal_note || '').trim() || null,
    items: (form.items || []).map(item => ({
      product_id: item?.product_id ? Number(item.product_id) : null,
      product_variant_id: item?.product_variant_id ? Number(item.product_variant_id) : null,
      product_name: String(item?.product_name || '').trim(),
      variant_name: String(item?.variant_name || '').trim() || null,
      sku: String(item?.sku || '').trim() || null,
      unit: String(item?.unit || '').trim() || 'cái',
      quantity: Math.max(1, Number(item?.quantity || 1)),
      unit_price: Math.max(0, Number(item?.unit_price || 0)),
      specifications_note: String(item?.specifications_note || '').trim() || null,
    })),
  }

  if (props.mode === 'create' && String(form.order_code || '').trim())
    payload.order_code = String(form.order_code).trim().toUpperCase()

  return payload
}

async function handleSubmit() {
  const result = await formRef.value?.validate()
  if (result && !result.valid)
    return

  emit('submit', buildPayload())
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
          :errors="props.errors"
          :disabled="props.saving"
        />

        <OrderItemsCard
          v-model:form="form"
          :errors="props.errors"
          :disabled="props.saving"
        />

        <VCard
          title="Ghi chú đơn hàng &amp; Nội bộ"
          class="mb-6"
        >
          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextarea
                  v-model="form.note"
                  label="Ghi chú giao hàng / Khách dặn"
                  placeholder="Giao giờ hành chính, gọi trước khi đến..."
                  rows="3"
                  auto-grow
                  :disabled="props.saving"
                />
              </VCol>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextarea
                  v-model="form.internal_note"
                  label="Ghi chú nội bộ (Xưởng / Sales)"
                  placeholder="Lưu ý sản xuất, người phụ trách file thiết kế..."
                  rows="3"
                  auto-grow
                  :disabled="props.saving"
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <OrderSidebarCard
          v-model:form="form"
          :status-items="props.statusItems"
          :payment-status-items="props.paymentStatusItems"
          :payment-method-items="props.paymentMethodItems"
          :source-items="props.sourceItems"
          :errors="props.errors"
          :disabled="props.saving"
        />
      </VCol>
    </VRow>
  </VForm>
</template>
