<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel cột phải gồm 2 tab Thông tin đơn hàng & Thông tin giao hàng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'

const props = defineProps({
  statusItems: { type: Array, default: () => [] },
  paymentStatusItems: { type: Array, default: () => [] },
  paymentMethodItems: { type: Array, default: () => [] },
  sourceItems: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderRightTabsCard' })

const activeTab = ref('order')

const SHIPPING_ERROR_KEYS = ['customer_address', 'expected_delivery_at', 'note']
const ORDER_ERROR_KEYS = ['order_code', 'status', 'cancel_reason', 'source', 'payment_status', 'payment_method']

const hasOrderTabError = computed(() =>
  ORDER_ERROR_KEYS.some(key => Boolean(props.errors?.[key])),
)

const hasShippingTabError = computed(() =>
  SHIPPING_ERROR_KEYS.some(key => Boolean(props.errors?.[key])),
)

watch(
  () => props.errors,
  err => {
    if (!err || typeof err !== 'object')
      return

    if (!hasOrderTabError.value && hasShippingTabError.value)
      activeTab.value = 'shipping'
    else if (hasOrderTabError.value)
      activeTab.value = 'order'
  },
  { deep: true },
)
</script>

<template>
  <VCard>
    <VTabs
      v-model="activeTab"
      bg-color="transparent"
      color="primary"
      grow
    >
      <VTab value="order">
        <VIcon
          icon="tabler-file-invoice"
          size="18"
          class="me-2"
        />
        <span>Thông tin đơn hàng</span>
        <VBadge
          v-if="hasOrderTabError"
          dot
          color="error"
          inline
          class="ms-2"
        />
      </VTab>

      <VTab value="shipping">
        <VIcon
          icon="tabler-truck-delivery"
          size="18"
          class="me-2"
        />
        <span>Thông tin giao hàng</span>
        <VBadge
          v-if="hasShippingTabError"
          dot
          color="error"
          inline
          class="ms-2"
        />
      </VTab>
    </VTabs>

    <VDivider />

    <VWindow
      v-model="activeTab"
      :touch="false"
    >
      <!-- Tab 1: Thông tin đơn hàng -->
      <VWindowItem
        value="order"
        eager
      >
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="form.order_code"
                label="Mã đơn hàng"
                placeholder="Để trống sẽ tự sinh ORD-..."
                maxlength="40"
                :disabled="disabled"
                :error-messages="props.errors.order_code"
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.status"
                label="Trạng thái xử lý *"
                :items="props.statusItems"
                item-title="label"
                item-value="value"
                :disabled="disabled"
                :error-messages="props.errors.status"
              />
            </VCol>

            <VCol
              v-if="form.status === 'cancelled'"
              cols="12"
            >
              <AppTextField
                v-model="form.cancel_reason"
                label="Lý do hủy đơn"
                placeholder="Khách đổi ý, báo giá lại..."
                maxlength="255"
                :disabled="disabled"
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.source"
                label="Nguồn đơn hàng"
                :items="props.sourceItems"
                item-title="label"
                item-value="value"
                :disabled="disabled"
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.payment_status"
                label="Trạng thái thanh toán *"
                :items="props.paymentStatusItems"
                item-title="label"
                item-value="value"
                :disabled="disabled"
                :error-messages="props.errors.payment_status"
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.payment_method"
                label="Phương thức thanh toán"
                :items="props.paymentMethodItems"
                item-title="label"
                item-value="value"
                clearable
                :disabled="disabled"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>

      <!-- Tab 2: Thông tin giao hàng -->
      <VWindowItem
        value="shipping"
        eager
      >
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="form.customer_name"
                label="Người nhận hàng *"
                placeholder="Ví dụ: Nguyễn Văn An"
                maxlength="191"
                :disabled="disabled"
                :error-messages="props.errors.customer_name"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="form.customer_phone"
                label="Số điện thoại nhận hàng"
                placeholder="09xxxxxxxx"
                maxlength="40"
                :disabled="disabled"
                :error-messages="props.errors.customer_phone"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.customer_address"
                label="Địa chỉ giao hàng"
                placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành..."
                rows="3"
                auto-grow
                :disabled="disabled"
                :error-messages="props.errors.customer_address"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="form.expected_delivery_at"
                type="date"
                label="Ngày giao dự kiến"
                :disabled="disabled"
                :error-messages="props.errors.expected_delivery_at"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model.number="form.shipping_fee"
                type="number"
                min="0"
                step="1000"
                label="Phí vận chuyển (VNĐ)"
                :disabled="disabled"
                :error-messages="props.errors.shipping_fee"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.note"
                label="Ghi chú giao hàng / Khách dặn"
                placeholder="Giao giờ hành chính, gọi trước khi đến..."
                rows="2"
                auto-grow
                :disabled="disabled"
                :error-messages="props.errors.note"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>
    </VWindow>
  </VCard>
</template>
