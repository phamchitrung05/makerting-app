<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối Tổng kết thanh toán (tiền sản phẩm, tiền dịch vụ in ly,
  giảm giá, phí giao hàng, tổng cộng, đã thanh toán và còn phải thu) cho OrderForm.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - subtotal / serviceQuantity / serviceFee: tính tổng hàng hóa và dịch vụ in ly (`170đ × SL`).
  - totalAmount / remainingAmount: tính tổng đơn hàng và công nợ còn lại.
  - markFullPaid(): điền nhanh `paid_amount = totalAmount`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `form`, props `errors`, `disabled`, `paymentManaged`.
  - OUTPUT: Cập nhật `discount_amount`, `shipping_fee`, `paid_amount` trên `form`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { ORDER_SERVICE_FEE_RATE, formatOrderMoney } from '../data/orderStaticData'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
  paymentManaged: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderSummaryCard' })

const subtotal = computed(() => {
  const list = Array.isArray(form.value?.items) ? form.value.items : []

  return list.reduce((sum, item) => {
    const qty = Math.max(1, Number(item?.quantity || 1))
    const price = Math.max(0, Number(item?.unit_price || 0))

    return sum + (qty * price)
  }, 0)
})

const serviceQuantity = computed(() => {
  const list = Array.isArray(form.value?.items) ? form.value.items : []

  return list.reduce((sum, item) => {
    const hasSelectedService = Boolean(item?.product_service_id)
    const hasLegacyNote = String(item?.specifications_note || '').trim() !== ''
    if (!hasSelectedService && !hasLegacyNote)
      return sum

    return sum + Math.max(1, Number(item?.quantity || 1))
  }, 0)
})

const serviceFee = computed(() => {
  const list = Array.isArray(form.value?.items) ? form.value.items : []

  return list.reduce((sum, item) => {
    const qty = Math.max(1, Number(item?.quantity || 1))
    if (item?.product_service_id)
      return sum + (qty * Math.max(0, Number(item?.service_unit_price || 0)))

    if (String(item?.specifications_note || '').trim() !== '')
      return sum + (qty * ORDER_SERVICE_FEE_RATE)

    return sum
  }, 0)
})

const totalAmount = computed(() => Math.max(
  0,
  subtotal.value
    + serviceFee.value
    - Math.max(0, Number(form.value?.discount_amount || 0))
    + Math.max(0, Number(form.value?.shipping_fee || 0)),
))

const remainingAmount = computed(() => Math.max(
  0,
  totalAmount.value - Math.max(0, Number(form.value?.paid_amount || 0)),
))

function formatMoneyNoSpace(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0đ'

  return `${new Intl.NumberFormat('vi-VN').format(num)}đ`
}

function markFullPaid() {
  form.value.payment_status = 'paid'
  form.value.paid_amount = totalAmount.value
}
</script>

<template>
  <VRow>
    <VCol
      cols="12"
      md="8"
    >
      <VCard
        title="Tổng kết thanh toán"
        class="h-100"
      >
        <VCardText>
          <!-- Tiền sản phẩm -->
          <div class="order-summary__row">
            <span class="text-body-2 text-medium-emphasis">Tiền sản phẩm</span>
            <span class="text-body-2 font-weight-semibold text-high-emphasis">
              {{ formatMoneyNoSpace(subtotal) }}
            </span>
          </div>

          <!-- Tiền dịch vụ (tổng các dòng có chọn dịch vụ) -->
          <div class="order-summary__row">
            <span class="text-body-2 text-medium-emphasis">
              {{ serviceQuantity > 0 ? `Tiền dịch vụ (${serviceQuantity} SP)` : 'Tiền dịch vụ' }}
            </span>
            <span class="text-body-2 font-weight-semibold text-high-emphasis">
              {{ formatMoneyNoSpace(serviceFee) }}
            </span>
          </div>

          <!-- Giảm giá -->
          <div class="order-summary__row order-summary__row--input">
            <span class="text-body-2 text-medium-emphasis">Giảm giá</span>
            <div class="order-summary__input-box">
              <AppTextField
                v-model.number="form.discount_amount"
                type="number"
                min="0"
                step="1000"
                placeholder="0"
                hide-details="auto"
                class="order-summary__currency-input"
                :disabled="props.disabled"
                :error-messages="props.errors.discount_amount"
              >
                <template #append-inner>
                  <span class="order-summary__unit-addon text-body-2">đ</span>
                </template>
              </AppTextField>
            </div>
          </div>

          <!-- Phí giao hàng -->
          <div class="order-summary__row order-summary__row--input">
            <span class="text-body-2 text-medium-emphasis">Phí giao hàng</span>
            <div class="order-summary__input-box">
              <AppTextField
                v-model.number="form.shipping_fee"
                type="number"
                min="0"
                step="1000"
                placeholder="0"
                hide-details="auto"
                class="order-summary__currency-input"
                :disabled="props.disabled"
                :error-messages="props.errors.shipping_fee"
              >
                <template #append-inner>
                  <span class="order-summary__unit-addon text-body-2">đ</span>
                </template>
              </AppTextField>
            </div>
          </div>

          <VDivider class="my-4" />

          <!-- Tổng cộng -->
          <div class="order-summary__row mb-4">
            <span class="text-body-1 font-weight-semibold text-high-emphasis">Tổng cộng</span>
            <span class="text-h6 text-primary font-weight-bold">
              {{ formatMoneyNoSpace(totalAmount) }}
            </span>
          </div>

          <!-- Đã thanh toán / Đặt cọc -->
          <div class="order-summary__row order-summary__row--input">
            <span class="text-body-2 text-medium-emphasis">Đã thanh toán / Đặt cọc</span>
            <div class="order-summary__input-box">
              <AppTextField
                v-model.number="form.paid_amount"
                type="number"
                min="0"
                step="1000"
                placeholder="0"
                hide-details="auto"
                class="order-summary__currency-input"
                :disabled="props.disabled || props.paymentManaged"
                :hint="props.paymentManaged ? 'Được đồng bộ tự động từ module Thanh toán' : ''"
                :persistent-hint="props.paymentManaged"
                :error-messages="props.errors.paid_amount"
              >
                <template #append-inner>
                  <VBtn
                    v-if="!props.paymentManaged"
                    size="x-small"
                    variant="tonal"
                    color="success"
                    class="me-1"
                    :disabled="props.disabled"
                    @click="markFullPaid"
                  >
                    Đủ
                  </VBtn>
                  <span class="order-summary__unit-addon text-body-2">đ</span>
                </template>
              </AppTextField>
            </div>
          </div>

          <!-- Còn phải thu -->
          <div class="order-summary__row mb-0">
            <span class="text-body-2 text-medium-emphasis">Còn phải thu</span>
            <span :class="remainingAmount > 0 ? 'text-warning font-weight-medium' : 'text-success font-weight-medium'">
              {{ formatOrderMoney(remainingAmount) }}
            </span>
          </div>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>

<style scoped lang="scss">
.order-summary__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.order-summary__input-box {
  width: min(100%, 340px);
}

.order-summary__currency-input {
  :deep(.v-field) {
    padding-inline-end: 0;
  }

  :deep(.v-field__append-inner) {
    padding-block: 0;
    align-self: stretch;
    align-items: center;
  }
}

.order-summary__unit-addon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 36px;
  height: 100%;
  padding-inline: 10px;
  color: rgba(var(--v-theme-on-surface), 0.68);
  border-left: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.02);
}
</style>
