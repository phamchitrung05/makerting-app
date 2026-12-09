<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xem trước System Prompt DNA biên dịch sẵn
  (chuẩn `AppDialogLayout` 3 vùng trong `components/dialogs/`).
  =====================================================================

  Hiển thị chuỗi System Prompt DNA hoặc mẫu minh họa tĩnh trước khi chạy
  AI Agent, kèm nút sao chép nhanh.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Sử dụng `defineModel` điều khiển đóng/mở dialog.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), `profileName` (String), `promptText` (String),
  `isStatic` (Boolean).
  - OUTPUT: Emit `update:modelValue`, `copy`.
  =====================================================================
-->
<script setup>
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

defineProps({
  profileName: {
    type: String,
    default: '',
  },
  promptText: {
    type: String,
    default: '',
  },
  isStatic: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['copy'])

const isOpen = defineModel({ type: Boolean, default: false })
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="680"
    scrollable
  >
    <AppDialogLayout
      :title="isStatic ? 'System Prompt DNA — Mẫu xem trước' : `System Prompt DNA — ${profileName || 'Writing Profile'}`"
      :subtitle="isStatic ? 'Hiển thị mẫu tĩnh minh họa trước khi chạy AI Agent' : 'Chuỗi hướng dẫn hệ thống biên dịch tự động từ 7 trục DNA'"
      @close="isOpen = false"
    >
      <div class="pa-6">
        <div class="border rounded pa-4 prompt-code-box text-body-2 bg-var-theme-background">
          {{ promptText }}
        </div>
      </div>

      <template #footer>
        <VCardActions class="justify-end px-6 py-3">
          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-copy"
            @click="emit('copy')"
          >
            Sao chép
          </VBtn>
          <VBtn
            color="primary"
            @click="isOpen = false"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.prompt-code-box {
  white-space: pre-wrap;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}
</style>
