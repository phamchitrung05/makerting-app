<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog quét QR nhanh cho kênh Zalo Cá nhân từ trang danh sách.
  =====================================================================

  Bọc `ZaloPersonalQrPanel` trong `AppDialogLayout` chuẩn 3 vùng để admin
  có thể bấm "Quét QR" trực tiếp trên hàng của bảng kênh mà không phải mở
  toàn bộ form cấu hình.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `channel` (Object|null).
  - OUTPUT: Emit `update:modelValue`, `updated(channel)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import ZaloPersonalQrPanel from '../ZaloPersonalQrPanel.vue'

const props = defineProps({
  channel: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['updated'])

const isOpen = defineModel({ type: Boolean, default: false })
const localChannel = ref(null)

const currentChannel = computed(() => localChannel.value || props.channel)

const dialogSubtitle = computed(() => {
  if (!currentChannel.value)
    return 'Quét mã QR bằng Zalo điện thoại để kích hoạt phiên lắng nghe tin nhắn'

  return `Kênh: ${currentChannel.value.name} (${currentChannel.value.code})`
})

watch([isOpen, () => props.channel], ([open, ch]) => {
  if (open)
    localChannel.value = ch ? { ...ch } : null
})

function handleChannelUpdated(updated) {
  localChannel.value = updated
  emit('updated', updated)
}

function resetAfterLeave() {
  if (!isOpen.value)
    localChannel.value = null
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="540"
    scrollable
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Đăng nhập QR Zalo Cá nhân"
      :subtitle="dialogSubtitle"
      close-label="Đóng hộp thoại Quét QR Zalo Cá nhân"
      @close="isOpen = false"
    >
      <VCardText>
        <ZaloPersonalQrPanel
          :channel="currentChannel"
          :active="isOpen"
          :auto-start="!currentChannel?.qr_ready && !currentChannel?.has_qr_session"
          @channel-updated="handleChannelUpdated"
        />
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="isOpen = false"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
