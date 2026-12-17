<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chuyển nhanh trạng thái đối soát giao dịch (`PaymentStatusDialog`).
  =====================================================================

  Cho phép kế toán xác nhận tiền đã vào tài khoản (`confirmed`) hoặc hủy phiếu
  thu/hoàn (`cancelled`), tự động tính lại công nợ đơn hàng ngay lập tức.

  CÁC HÀM/COMPUTED TRONG FILE:
  - requestClose() / handleSubmit().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `modelValue`, `payment`.
  - OUTPUT: Emit `'update:modelValue'` và `'updated'`.
  =====================================================================
-->
<script setup>
import { computed, ref, shallowRef, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { formatPaymentMoney } from '../../data/paymentStaticData'
import { usePaymentStore } from '../../stores/payment'

defineOptions({ name: 'PaymentStatusDialog' })

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  payment: { type: Object, default: null },
})

const emit = defineEmits(['update:modelValue', 'updated'])

const snackbar = useSnackbar()
const store = usePaymentStore()

const formId = useId()
const saving = shallowRef(false)
const nextStatus = shallowRef('confirmed')
const note = shallowRef('')
const errors = ref({})

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng hộp thoại khi không đang gửi yêu cầu.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `isOpen`.
 * =====================================================================
 */
function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi yêu cầu đổi trạng thái đối soát giao dịch lên API.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.updatePaymentStatus()`, thông báo snackbar và emit `'updated'`.
 * =====================================================================
 */
async function handleSubmit() {
  if (!props.payment?.id)
    return

  errors.value = {}
  saving.value = true

  try {
    const updated = await store.updatePaymentStatus(props.payment.id, {
      status: nextStatus.value,
      note: note.value || null,
    })

    snackbar.success(`Đã cập nhật trạng thái giao dịch ${props.payment.payment_code}`)
    emit('updated', updated)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

function resetAfterLeave() {
  if (isOpen.value)
    return

  errors.value = {}
  note.value = ''
}

watch(isOpen, open => {
  if (!open || !props.payment)
    return

  errors.value = {}
  nextStatus.value = props.payment.status === 'pending' ? 'confirmed' : (props.payment.status || 'confirmed')
  note.value = props.payment.note || ''
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="500"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Đối soát trạng thái thanh toán"
      :subtitle="payment ? `${payment.payment_code} • ${formatPaymentMoney(payment.amount)}` : ''"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          color="info"
          variant="tonal"
          icon="tabler-refresh"
          class="mb-4"
        >
          Chỉ các giao dịch ở trạng thái <strong>Đã xác nhận</strong> mới được cộng vào thực thu đơn hàng.
        </VAlert>

        <VForm
          :id="formId"
          @submit.prevent="handleSubmit"
        >
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="nextStatus"
                label="Trạng thái mới"
                :items="store.options.statuses"
                item-title="label"
                item-value="value"
                :disabled="saving"
                :error-messages="errors.status"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="note"
                label="Ghi chú đối soát"
                rows="3"
                placeholder="Ghi chú xác nhận / lý do hủy giao dịch..."
                :disabled="saving"
                :error-messages="errors.note"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="saving"
            @click="requestClose"
          >
            Đóng
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            prepend-icon="tabler-check"
            :loading="saving"
          >
            Lưu trạng thái
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
