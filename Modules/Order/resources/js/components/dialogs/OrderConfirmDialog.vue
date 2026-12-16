<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xác nhận thao tác xóa đơn hàng (3 vùng `AppDialogLayout`).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - requestClose(): đóng dialog nếu không ở trạng thái `loading`.
  - confirmAction(): phát sự kiện `confirm` ra component cha.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, props `title`, `subtitle`, `message`, `confirmLabel`, `confirmColor`, `loading`.
  - OUTPUT: Emit `'confirm'` khi người dùng bấm nút xác nhận.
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

defineOptions({ name: 'OrderConfirmDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

/** CHỨC NĂNG: Đóng hộp thoại nếu không đang xử lý bất đồng bộ. */
function requestClose() {
  if (!props.loading)
    isOpen.value = false
}

/** CHỨC NĂNG: Phát sự kiện xác nhận hành động cho màn hình gọi. */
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
            Hủy bỏ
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
