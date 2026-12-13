<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel cột phải gồm 2 tab Thông tin đơn hàng & Thông tin giao hàng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'
import { formatOrderMoney } from '../data/orderStaticData'
import OrderItemsCard from './OrderItemsCard.vue'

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
const ORDER_ERROR_KEYS = ['order_code', 'status', 'payment_status', 'payment_method', 'source', 'items', 'discount_amount', 'paid_amount', 'internal_note']

const hasOrderTabError = computed(() =>
  ORDER_ERROR_KEYS.some(key => Boolean(props.errors?.[key]))
  || Object.keys(props.errors || {}).some(key => key.startsWith('items.')),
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

const subtotal = computed(() => {
  const list = Array.isArray(form.value?.items) ? form.value.items : []

  return list.reduce((sum, item) => {
    const qty = Math.max(1, Number(item?.quantity || 1))
    const price = Math.max(0, Number(item?.unit_price || 0))

    return sum + (qty * price)
  }, 0)
})

const totalAmount = computed(() => Math.max(
  0,
  subtotal.value - Math.max(0, Number(form.value?.discount_amount || 0)) + Math.max(0, Number(form.value?.shipping_fee || 0)),
))

const remainingAmount = computed(() => Math.max(
  0,
  totalAmount.value - Math.max(0, Number(form.value?.paid_amount || 0)),
))

function markFullPaid() {
  form.value.payment_status = 'paid'
  form.value.paid_amount = totalAmount.value
}
</script>

<template>
  <VCard>
    <VTabs
      v-model="activeTab"
      bg-color="transparent"
      color="primary"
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
          <VRow class="mb-4">
            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <AppTextField
                v-model="form.order_code"
                label="Mã đơn hàng"
                placeholder="Để trống sẽ tự sinh ORD-..."
                maxlength="40"
                :disabled="disabled"
                :error-messages="props.errors.order_code"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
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
              cols="12"
              sm="6"
              md="4"
            >
              <AppSelect
                v-model="form.source"
                label="Nguồn đơn hàng"
                :items="props.sourceItems"
                item-title="label"
                item-value="value"
                :disabled="disabled"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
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

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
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

            <VCol
              v-if="form.status === 'cancelled'"
              cols="12"
              sm="6"
              md="4"
            >
              <AppTextField
                v-model="form.cancel_reason"
                label="Lý do hủy đơn"
                placeholder="Khách đổi ý, báo giá lại..."
                maxlength="255"
                :disabled="disabled"
              />
            </VCol>
          </VRow>

          <div class="order-items-embedded">
            <OrderItemsCard
              v-model:form="form"
              :errors="props.errors"
              :disabled="props.disabled"
            />
          </div>

          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextarea
                v-model="form.internal_note"
                label="Ghi chú nội bộ (Xưởng / Sales)"
                placeholder="Lưu ý sản xuất, người phụ trách file thiết kế..."
                rows="5"
                auto-grow
                :disabled="disabled"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VSheet
                border
                rounded
                class="pa-4"
              >
                <div class="text-subtitle-1 font-weight-medium mb-3">
                  Tổng kết thanh toán
                </div>

                <div class="d-flex justify-space-between align-center mb-3 text-body-2">
                  <span class="text-medium-emphasis">Tạm tính hàng hóa</span>
                  <span class="font-weight-medium">{{ formatOrderMoney(subtotal) }}</span>
                </div>

                <VRow dense>
                  <VCol
                    cols="12"
                    sm="6"
                  >
                    <AppTextField
                      v-model.number="form.discount_amount"
                      type="number"
                      min="0"
                      step="1000"
                      label="Giảm giá / Chiết khấu (VNĐ)"
                      :disabled="disabled"
                    />
                  </VCol>

                  <VCol
                    cols="12"
                    sm="6"
                  >
                    <AppTextField
                      v-model.number="form.shipping_fee"
                      type="number"
                      min="0"
                      step="1000"
                      label="Phí vận chuyển (VNĐ)"
                      :disabled="disabled"
                    />
                  </VCol>

                  <VCol cols="12">
                    <AppTextField
                      v-model.number="form.paid_amount"
                      type="number"
                      min="0"
                      step="1000"
                      label="Đã thanh toán / Đặt cọc (VNĐ)"
                      :disabled="disabled"
                    >
                      <template #append-inner>
                        <VBtn
                          size="x-small"
                          variant="tonal"
                          color="success"
                          :disabled="disabled"
                          @click="markFullPaid"
                        >
                          Đủ
                        </VBtn>
                      </template>
                    </AppTextField>
                  </VCol>
                </VRow>

                <VDivider class="my-3" />

                <div class="d-flex justify-space-between align-center mb-2">
                  <span class="text-body-1 font-weight-medium">Tổng thanh toán</span>
                  <span class="text-h6 text-primary font-weight-bold">
                    {{ formatOrderMoney(totalAmount) }}
                  </span>
                </div>

                <div class="d-flex justify-space-between align-center text-body-2">
                  <span class="text-medium-emphasis">Còn phải thu</span>
                  <span :class="remainingAmount > 0 ? 'text-warning font-weight-medium' : 'text-success font-weight-medium'">
                    {{ formatOrderMoney(remainingAmount) }}
                  </span>
                </div>
              </VSheet>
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
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.customer_name"
                label="Người nhận hàng *"
                placeholder="Ví dụ: Nguyễn Văn An"
                maxlength="191"
                :disabled="disabled"
                :error-messages="props.errors.customer_name"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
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

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.expected_delivery_at"
                type="date"
                label="Ngày giao dự kiến"
                :disabled="disabled"
                :error-messages="props.errors.expected_delivery_at"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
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
                rows="3"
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

<style scoped lang="scss">
.order-items-embedded {
  :deep(> .v-card) {
    box-shadow: none !important;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  }
}
</style>
