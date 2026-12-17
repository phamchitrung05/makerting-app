<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận xóa mềm phiếu giao hàng (`ShippingConfirmDialog`).
  =====================================================================

  Hiển thị cảnh báo rõ ràng cho nhân viên nếu phiếu cần xóa thuộc nhóm
  `consignment_dispatch` đã từng trừ kho (`is_stock_deducted = true`) để
  yên tâm rằng hệ thống sẽ tự động hoàn nhập kho (`return_in`) khi xóa.

  CÁC HÀM/COMPUTED TRONG FILE:
  - close() / handleConfirm().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `modelValue`, `shipment`, `loading`.
  - OUTPUT: Emit `'update:modelValue'` và `'confirm'`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

defineOptions({ name: 'ShippingConfirmDialog' })

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  shipment: { type: Object, default: null },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'confirm'])

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng hộp thoại xác nhận khi không trong lúc xử lý.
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
 * CHỨC NĂNG: Phát sự kiện xác nhận xóa phiếu lên component cha.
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
      title="Xác nhận xóa phiếu giao hàng"
      :subtitle="shipment ? shipment.shipment_code : ''"
      :close-disabled="loading"
      @close="close"
    >
      <VCardText>
        <p class="text-body-1 mb-3">
          Bạn có chắc chắn muốn xóa phiếu giao hàng
          <strong>{{ shipment?.shipment_code }}</strong>?
        </p>

        <VAlert
          v-if="shipment?.is_stock_deducted"
          color="warning"
          variant="tonal"
          icon="tabler-rotate-clockwise"
        >
          Phiếu này đã trừ tồn kho ký gửi. Khi xóa, hệ thống sẽ tự động hoàn trả lại số lượng vào Kho ký gửi của khách.
        </VAlert>
      </VCardText>

      <template #footer>
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="loading"
          @click="close"
        >
          Hủy bỏ
        </VBtn>
        <VBtn
          variant="flat"
          color="error"
          prepend-icon="tabler-trash"
          :loading="loading"
          @click="handleConfirm"
        >
          Xóa phiếu
        </VBtn>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
