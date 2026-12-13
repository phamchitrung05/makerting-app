<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xác nhận thao tác xóa đơn hàng (3 vùng Vuexy).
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

function requestClose() {
  if (!props.loading)
    isOpen.value = false
}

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
