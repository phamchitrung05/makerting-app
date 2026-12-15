<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel cột phải gồm 2 tab Thông tin đơn hàng & Thông tin giao hàng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { DELIVERY_TYPE_ITEMS, SHIPPING_METHOD_ITEMS } from '../data/orderStaticData'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderRightTabsCard' })

const { dateFormat, flatpickrDateFormat, ensureSiteDateFormat } = useSiteDateFormat()
const activeTab = ref('order')

onMounted(() => {
  ensureSiteDateFormat()
})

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
  const orderIds = new Set(['order-code', 'order-delivery-type', 'order-expected-delivery-at', 'app-picker-field-order-expected-delivery-at', 'order-note'])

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
              <AppDateTimePicker
                id="order-expected-delivery-at"
                v-model="form.expected_delivery_at"
                :placeholder="dateFormat"
                :config="{ dateFormat: flatpickrDateFormat }"
                append-inner-icon="tabler-calendar"
                clearable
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
                Mã giao hàng nhanh
              </VLabel>
              <AppTextField
                id="order-shipping-tracking-code"
                v-model="form.shipping_tracking_code"
                placeholder="Nhập mã giao hàng nhanh (nếu có)..."
                maxlength="100"
                :disabled="disabled"
                :error-messages="props.errors.shipping_tracking_code"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Địa chỉ giao hàng (theo khách hàng)
              </VLabel>
              <AppTextarea
                id="order-customer-address"
                :model-value="form.customer_address || ''"
                placeholder="Địa chỉ sẽ tự động lấy từ hồ sơ khách hàng liên kết..."
                rows="2"
                auto-grow
                readonly
                hint="Đơn hàng liên kết trực tiếp hồ sơ Khách hàng để đồng bộ địa chỉ."
                persistent-hint
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>
    </VWindow>
  </VCard>
</template>
