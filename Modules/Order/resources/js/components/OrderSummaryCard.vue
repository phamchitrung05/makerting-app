<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối dưới cùng (12 cột) gồm Trạng thái & Ghi chú nội bộ + Tổng kết thanh toán.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { formatOrderMoney } from '../data/orderStaticData'

const props = defineProps({
  statusItems: { type: Array, default: () => [] },
  paymentStatusItems: { type: Array, default: () => [] },
  paymentMethodItems: { type: Array, default: () => [] },
  sourceItems: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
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
  <VRow>
    <VCol
      cols="12"
      md="6"
    >
      <VCard
        title="Trạng thái &amp; Ghi chú nội bộ"
        class="h-100"
      >
        <VCardText>
          <VRow dense>
            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="form.status"
                label="Trạng thái xử lý *"
                :items="props.statusItems"
                item-title="label"
                item-value="value"
                :disabled="props.disabled"
                :error-messages="props.errors.status"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="form.source"
                label="Nguồn đơn hàng"
                :items="props.sourceItems"
                item-title="label"
                item-value="value"
                :disabled="props.disabled"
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
                :disabled="props.disabled"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="form.payment_status"
                label="Trạng thái thanh toán *"
                :items="props.paymentStatusItems"
                item-title="label"
                item-value="value"
                :disabled="props.disabled"
                :error-messages="props.errors.payment_status"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="form.payment_method"
                label="Phương thức thanh toán"
                :items="props.paymentMethodItems"
                item-title="label"
                item-value="value"
                clearable
                :disabled="props.disabled"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.internal_note"
                label="Ghi chú nội bộ (Xưởng / Sales)"
                placeholder="Lưu ý sản xuất, người phụ trách file thiết kế..."
                rows="3"
                auto-grow
                :disabled="props.disabled"
                :error-messages="props.errors.internal_note"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <VCard
        title="Tổng kết thanh toán"
        class="h-100"
      >
        <VCardText>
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
                :disabled="props.disabled"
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
                :disabled="props.disabled"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model.number="form.paid_amount"
                type="number"
                min="0"
                step="1000"
                label="Đã thanh toán / Đặt cọc (VNĐ)"
                :disabled="props.disabled"
              >
                <template #append-inner>
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    color="success"
                    :disabled="props.disabled"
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
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
