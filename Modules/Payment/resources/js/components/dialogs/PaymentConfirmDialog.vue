<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận xóa mềm giao dịch thanh toán (`PaymentConfirmDialog`).
  =====================================================================

  Cảnh báo nhân viên rằng sau khi xóa, số tiền đã thu và trạng thái thanh toán
  trên `Order` sẽ tự động tính lại từ các giao dịch xác nhận còn lại.

  CÁC HÀM/COMPUTED TRONG FILE:
  - close() / handleConfirm().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `modelValue`, `payment`, `loading`.
  - OUTPUT: Emit `'update:modelValue'` và `'confirm'`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { formatPaymentMoney } from '../../data/paymentStaticData'

defineOptions({ name: 'PaymentConfirmDialog' })

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  payment: { type: Object, default: null },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'confirm'])

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng dialog khi không đang xử lý xóa.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `isOpen`.
 * =====================================================================
 */
function close() {
  if (!props.loading)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Phát sự kiện xác nhận xóa giao dịch lên component cha.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Emit `'confirm'`.
 * =====================================================================
 */
function handleConfirm() {
  emit('confirm')
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="480"
    scrollable
    :persistent="loading"
  >
    <AppDialogLayout
      title="Xác nhận xóa giao dịch thanh toán"
      :subtitle="payment ? payment.payment_code : ''"
      :close-disabled="loading"
      @close="close"
    >
      <VCardText>
        <p class="text-body-1 mb-3">
          Bạn có chắc chắn muốn xóa giao dịch
          <strong>{{ payment?.payment_code }}</strong>
          ({{ formatPaymentMoney(payment?.amount) }})?
        </p>

        <VAlert
          color="warning"
          variant="tonal"
          icon="tabler-refresh"
        >
          Hệ thống sẽ tự động tính lại <strong>Số tiền đã thanh toán</strong> và <strong>Trạng thái thanh toán</strong> của đơn hàng tương ứng.
        </VAlert>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="loading"
            @click="close"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="flat"
            color="error"
            prepend-icon="tabler-trash"
            :loading="loading"
            @click="handleConfirm"
          >
            Xóa giao dịch
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
