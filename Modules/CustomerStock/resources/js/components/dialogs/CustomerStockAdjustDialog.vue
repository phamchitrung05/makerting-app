<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog kiểm kê / điều chỉnh tồn kho lô hàng ký gửi (`CustomerStock`).
  =====================================================================

  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout` + `DialogCloseBtn`) với
  liên kết `useId()` tới `<VForm :id="formId">`, cho phép chọn hướng điều chỉnh
  (Bù thêm `+` / Trừ hao hụt `-`), nhập số lượng và lý do bắt buộc.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - previewRemaining: computed dự kiến tồn kho mới sau khi điều chỉnh.
  - requestClose(): đóng dialog nếu không đang lưu API.
  - resetAfterLeave(): đặt lại state form sau khi animation đóng kết thúc.
  - handleSubmit(): validate và phát sự kiện `adjusted` sau khi lưu thành công.
  - watcher isOpen / props.stock: nạp thông tin lô khi mở dialog.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `v-model` (`isOpen`), prop `stock` (Object).
  - OUTPUT: Gọi `store.adjustStock`, cập nhật tồn kho và emit `'adjusted'`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { formatStockNumber } from '../../data/customerStockStaticData'
import { useCustomerStockStore } from '../../stores/customerStock'

defineOptions({ name: 'CustomerStockAdjustDialog' })

const props = defineProps({
  stock: { type: Object, default: null },
})

const emit = defineEmits(['adjusted'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useCustomerStockStore()
const formId = useId()
const formRef = ref(null)

const direction = shallowRef('decrease')
const qtyValue = shallowRef(1)
const note = shallowRef('')
const saving = shallowRef(false)
const errors = ref({})

const DIRECTION_ITEMS = [
  { title: 'Trừ hao hụt / Hỏng / Thất thoát (-)', value: 'decrease' },
  { title: 'Bù thêm / Kiểm dư (+)', value: 'increase' },
]

const signedDelta = computed(() => {
  const absQty = Math.max(0, Math.round(Number(qtyValue.value || 0)))
  if (absQty <= 0)
    return 0

  return direction.value === 'decrease' ? -absQty : absQty
})

const previewRemaining = computed(() => {
  const current = Number(props.stock?.remaining_qty ?? 0)

  return current + signedDelta.value
})

/**
 * =====================================================================
 * CHỨC NĂNG: Yêu cầu đóng dialog kiểm kê khi không đang gửi dữ liệu.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `isOpen.value = false`.
 * =====================================================================
 */
function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đặt lại form về mặc định sau khi hiệu ứng đóng dialog hoàn tất.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Reset `direction`, `qtyValue`, `note` và `errors`.
 * =====================================================================
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  direction.value = 'decrease'
  qtyValue.value = 1
  note.value = ''
  errors.value = {}
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi yêu cầu kiểm kê điều chỉnh tồn kho lên API và thông báo kết quả.
 * =====================================================================
 *
 * INPUT: Không có (đọc từ `props.stock`, `signedDelta`, `note`).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.adjustStock()`, hiển thị snackbar, đóng dialog và emit `'adjusted'`.
 * EXCEPTION: Bắt lỗi HTTP 422 gán vào `errors.value`.
 * =====================================================================
 */
async function handleSubmit() {
  const check = await formRef.value?.validate()
  if ((check && !check.valid) || !props.stock?.id)
    return

  errors.value = {}
  saving.value = true

  try {
    const updated = await store.adjustStock(props.stock.id, {
      qty_delta: signedDelta.value,
      note: note.value.trim(),
    })

    snackbar.success(`Đã điều chỉnh tồn kho lô ${props.stock.stock_code}`)
    emit('adjusted', updated)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

watch(isOpen, open => {
  if (open) {
    errors.value = {}
    direction.value = 'decrease'
    qtyValue.value = 1
    note.value = ''
  }
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="580"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Kiểm kê / Điều chỉnh tồn kho"
      :subtitle="stock ? `${stock.stock_code} • ${stock.product_name}` : ''"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          v-if="stock"
          color="primary"
          variant="tonal"
          class="mb-4"
        >
          <div class="d-flex justify-space-between align-center flex-wrap gap-2">
            <div>
              <div class="text-body-2 font-weight-medium">
                Tồn hiện tại: {{ formatStockNumber(stock.remaining_qty) }} {{ stock.unit }}
              </div>
              <div class="text-caption">
                Tồn dự kiến sau điều chỉnh:
                <strong :class="previewRemaining < 0 ? 'text-error' : 'text-high-emphasis'">
                  {{ formatStockNumber(previewRemaining) }} {{ stock.unit }}
                </strong>
              </div>
            </div>
            <VChip
              size="small"
              :color="previewRemaining < 0 ? 'error' : (signedDelta >= 0 ? 'success' : 'warning')"
              variant="flat"
              label
            >
              {{ signedDelta >= 0 ? `+${signedDelta}` : signedDelta }} {{ stock.unit }}
            </VChip>
          </div>
        </VAlert>

        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="direction"
                label="Loại điều chỉnh"
                :items="DIRECTION_ITEMS"
                :disabled="saving"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model.number="qtyValue"
                type="number"
                min="1"
                step="1"
                label="Số lượng thay đổi"
                placeholder="Nhập số nguyên dương..."
                :disabled="saving"
                :rules="[
                  v => (Number(v) >= 1 && Number.isInteger(Number(v))) || 'Số lượng phải là số nguyên >= 1',
                  () => previewRemaining >= 0 || 'Không thể trừ vượt quá số lượng đang còn tại xưởng',
                ]"
                :error-messages="errors.qty_delta"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="note"
                label="Lý do kiểm kê / điều chỉnh"
                placeholder="Ví dụ: Kiểm kê cuối tháng phát hiện thiếu 20 ly lỗi in..."
                rows="3"
                auto-grow
                maxlength="500"
                :disabled="saving"
                :rules="[v => !!(v && v.trim()) || 'Vui lòng nhập lý do kiểm kê']"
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
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            prepend-icon="tabler-check"
            :loading="saving"
          >
            Xác nhận điều chỉnh
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
