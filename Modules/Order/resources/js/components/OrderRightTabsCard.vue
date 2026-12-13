<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel cột phải gồm 2 tab Thông tin đơn hàng & Thông tin giao hàng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'
import { DELIVERY_TYPE_ITEMS, SHIPPING_METHOD_ITEMS } from '../data/orderStaticData'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderRightTabsCard' })

const activeTab = ref('order')

const SHIPPING_ERROR_KEYS = ['shipping_method', 'shipping_tracking_code', 'customer_address']
const ORDER_ERROR_KEYS = ['order_code', 'delivery_type', 'expected_delivery_at', 'note']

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

function focusFirstInvalidTab(invalidIds = []) {
  const shippingIds = new Set(['order-shipping-method', 'order-shipping-tracking-code', 'order-customer-address'])
  const orderIds = new Set(['order-code', 'order-delivery-type', 'order-expected-delivery-at', 'order-note'])

  if (invalidIds.some(id => orderIds.has(String(id)))) {
    activeTab.value = 'order'

    return
  }

  if (invalidIds.some(id => shippingIds.has(String(id))))
    activeTab.value = 'shipping'
}

defineExpose({ focusFirstInvalidTab })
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
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Mã đơn hàng
              </VLabel>
              <AppTextField
                id="order-code"
                v-model="form.order_code"
                placeholder="Tự động sau khi lưu"
                maxlength="40"
                :disabled="disabled"
                :error-messages="props.errors.order_code"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Hình thức giao hàng<span class="text-error ms-1">*</span>
              </VLabel>
              <AppSelect
                id="order-delivery-type"
                v-model="form.delivery_type"
                :items="DELIVERY_TYPE_ITEMS"
                item-title="label"
                item-value="value"
                :disabled="disabled"
                :rules="[v => !!v || 'Vui lòng chọn hình thức giao hàng']"
                :error-messages="props.errors.delivery_type"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Ngày dự kiến giao<span class="text-error ms-1">*</span>
              </VLabel>
              <AppTextField
                id="order-expected-delivery-at"
                v-model="form.expected_delivery_at"
                type="date"
                :disabled="disabled"
                :rules="[v => !!v || 'Vui lòng chọn ngày dự kiến giao']"
                :error-messages="props.errors.expected_delivery_at"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Ghi chú đơn hàng
              </VLabel>
              <AppTextarea
                id="order-note"
                v-model="form.note"
                placeholder="Nhập ghi chú đơn hàng..."
                rows="3"
                auto-grow
                :disabled="disabled"
                :error-messages="props.errors.note"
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
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Phương thức vận chuyển<span class="text-error ms-1">*</span>
              </VLabel>
              <AppSelect
                id="order-shipping-method"
                v-model="form.shipping_method"
                :items="SHIPPING_METHOD_ITEMS"
                item-title="label"
                item-value="value"
                :disabled="disabled"
                :rules="[v => !!v || 'Vui lòng chọn phương thức vận chuyển']"
                :error-messages="props.errors.shipping_method"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Mã giao hàng nhanh<span class="text-error ms-1">*</span>
              </VLabel>
              <AppTextField
                id="order-shipping-tracking-code"
                v-model="form.shipping_tracking_code"
                placeholder="Nhập mã giao hàng nhanh..."
                maxlength="100"
                :disabled="disabled"
                :rules="form.shipping_method !== 'pickup' ? [v => !!(v && String(v).trim()) || 'Vui lòng nhập mã giao hàng nhanh'] : []"
                :error-messages="props.errors.shipping_tracking_code"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Địa chỉ giao hàng
              </VLabel>
              <AppTextarea
                id="order-customer-address"
                v-model="form.customer_address"
                placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành..."
                rows="2"
                auto-grow
                :disabled="disabled"
                :error-messages="props.errors.customer_address"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>
    </VWindow>
  </VCard>
</template>
