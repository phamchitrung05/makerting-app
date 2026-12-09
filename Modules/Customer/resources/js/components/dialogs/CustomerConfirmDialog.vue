<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận thao tác (xóa mềm / khôi phục) cho Customer.
  =====================================================================

  Dùng khung 3 vùng bắt buộc `AppDialogLayout` để xác nhận xóa mềm hoặc
  khôi phục hồ sơ khách hàng mà không chặn cuộn trang.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - closeDialog(): đóng dialog nếu không đang xử lý API.
  - confirmAction(): phát sự kiện `confirm` lên component cha.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (v-model), title, subtitle, message, confirmLabel,
  confirmColor, loading.
  - OUTPUT: emit `confirm`, `update:modelValue`.
  =====================================================================
-->
<script setup>
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  title: { type: String, default: 'Xác nhận thao tác' },
  subtitle: { type: String, default: '' },
  message: { type: String, default: '' },
  confirmLabel: { type: String, default: 'Xác nhận' },
  confirmColor: { type: String, default: 'error' },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['confirm'])

const isOpen = defineModel({ type: Boolean, default: false })

/**
 * CHỨC NĂNG: Đóng dialog xác nhận nếu không đang xử lý request.
 * INPUT: không. OUTPUT: void.
 */
function closeDialog() {
  if (!props.loading)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Phát sự kiện `confirm` cho component cha thực hiện hành động.
 * INPUT: không. OUTPUT: void.
 */
function confirmAction() {
  emit('confirm')
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="460"
    :persistent="props.loading"
  >
    <AppDialogLayout
      :title="props.title"
      :subtitle="props.subtitle"
      :close-disabled="props.loading"
      @close="closeDialog"
    >
      <VCardText>
        <p class="text-body-1 mb-0">
          {{ props.message }}
        </p>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="props.loading"
            @click="closeDialog"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            :color="props.confirmColor"
            :loading="props.loading"
            @click="confirmAction"
          >
            {{ props.confirmLabel }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
