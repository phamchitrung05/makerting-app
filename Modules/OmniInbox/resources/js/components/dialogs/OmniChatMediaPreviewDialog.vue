<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xem trước & thao tác chi tiết 1 tài nguyên
  media trong hội thoại OmniInbox (chuẩn `AppDialogLayout` 3 vùng).
  =====================================================================

  Hiển thị ảnh lớn hoặc biểu tượng tệp, badge nguồn, kích thước/dung lượng,
  prompt AI thiết kế (nếu có), nút Lưu về Media (cho ảnh khách gửi) và
  nút Gửi cho khách.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Sử dụng `defineModel` điều khiển mở/đóng hộp thoại.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), `item` (Object|null), `savingMediaKey`, `sending`.
  - OUTPUT: Emit `update:modelValue`, `saveInboundMedia`, `sendMedia`.
  =====================================================================
-->
<script setup>
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import {
  formatOmniMediaSize,
  omniMediaOriginColor,
} from '../../utils/omniMediaUi'

const props = defineProps({
  item: {
    type: Object,
    default: null,
  },
  savingMediaKey: {
    type: String,
    default: '',
  },
  sending: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['saveInboundMedia', 'sendMedia'])

const isOpen = defineModel({ type: Boolean, default: false })

/**
 * CHỨC NĂNG: Gửi ảnh đang xem cho khách và đóng hộp thoại xem trước.
 */
function handleSend() {
  if (!props.item)
    return

  emit('sendMedia', props.item)
  isOpen.value = false
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="760"
  >
    <AppDialogLayout
      v-if="item"
      :title="item.name || 'Xem trước media'"
      :subtitle="`${item.origin_label}${item.is_draft ? ' • Bản nháp AI' : ''}`"
      close-label="Đóng xem trước media"
      @close="isOpen = false"
    >
      <VCardText>
        <div class="omni-preview-stage rounded border overflow-hidden mb-4">
          <VImg
            v-if="item.type === 'image' && item.url"
            :src="item.url"
            max-height="420"
            contain
          />
          <div
            v-else
            class="d-flex flex-column align-center justify-center py-12 text-medium-emphasis"
          >
            <VIcon
              icon="tabler-file"
              size="42"
            />
            <span class="text-body-2 mt-2">{{ item.name }}</span>
          </div>
        </div>

        <div class="d-flex flex-wrap align-center gap-2 mb-3">
          <VChip
            size="small"
            :color="omniMediaOriginColor(item.origin)"
            variant="tonal"
            label
          >
            {{ item.origin_label }}
          </VChip>
          <VChip
            v-if="item.is_saved_media"
            size="small"
            color="secondary"
            variant="tonal"
            prepend-icon="tabler-database"
            label
          >
            Đã lưu Media #{{ item.media_asset_id }}
          </VChip>
          <VChip
            v-if="item.width && item.height"
            size="small"
            color="secondary"
            variant="tonal"
            label
          >
            {{ item.width }} × {{ item.height }}
          </VChip>
          <VChip
            v-if="item.size"
            size="small"
            color="secondary"
            variant="tonal"
            label
          >
            {{ formatOmniMediaSize(item.size) }}
          </VChip>
        </div>

        <div
          v-if="item.ai_prompt"
          class="pa-3 rounded border omni-soft-panel"
        >
          <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
            Prompt AI thiết kế:
          </div>
          <div class="text-body-2 text-high-emphasis">
            {{ item.ai_prompt }}
          </div>
        </div>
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
          <VBtn
            v-if="item.origin === 'customer' && !item.is_saved_media"
            variant="tonal"
            color="success"
            prepend-icon="tabler-bookmark-plus"
            :loading="savingMediaKey === item.key"
            @click="emit('saveInboundMedia', item)"
          >
            Lưu về Media
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-send"
            :loading="sending"
            @click="handleSend"
          >
            Gửi cho khách
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.omni-preview-stage {
  background-color: rgba(var(--v-theme-on-surface), 0.04);
}

.omni-soft-panel {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}
</style>
