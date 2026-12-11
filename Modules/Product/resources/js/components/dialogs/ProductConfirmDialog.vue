<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xác nhận thao tác xóa sản phẩm.
  =====================================================================

  Dùng khung 3 vùng bắt buộc `AppDialogLayout` (header cố định -> body
  `VCardText` cuộn -> footer `VCardActions` cố định) đúng chuẩn
  `docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §4 & §7.4.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - requestClose(): đóng dialog nếu không đang xử lý API.
  - confirmAction(): phát sự kiện `confirm` lên component cha.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `modelValue` (v-model), `title`, `subtitle`, `message`,
  `confirmLabel`, `confirmColor`, `loading`.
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

defineOptions({ name: 'ProductConfirmDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

/**
 * CHỨC NĂNG: Đóng hộp thoại xác nhận nếu không đang chờ API xử lý.
 * INPUT: không (đọc `props.loading`). OUTPUT: void.
 * SIDE EFFECT: đặt `isOpen = false`.
 */
function requestClose() {
  if (!props.loading)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Phát sự kiện `confirm` cho component cha thực hiện hành động.
 * INPUT: không. OUTPUT: void (`emit('confirm')`).
 * SIDE EFFECT: không tự gọi API.
 */
function confirmAction() {
  if (!props.loading)
    emit('confirm')
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="460"
    scrollable
    :persistent="props.loading"
  >
    <AppDialogLayout
      close-label="Đóng hộp thoại xác nhận"
      :close-disabled="props.loading"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              :color="props.confirmColor"
              variant="tonal"
              size="38"
              rounded="lg"
            >
              <VIcon
                icon="tabler-alert-triangle"
                size="20"
              />
            </VAvatar>
          </template>
          <VCardTitle>{{ props.title }}</VCardTitle>
          <VCardSubtitle v-if="props.subtitle">
            {{ props.subtitle }}
          </VCardSubtitle>
        </VCardItem>
      </template>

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
            @click="requestClose"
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
