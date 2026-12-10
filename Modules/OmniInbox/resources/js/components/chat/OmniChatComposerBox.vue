<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh bản nháp AI chờ duyệt và khung soạn tin nhắn ghim đáy
  bên trong `OmniChatConversation.vue`.
  =====================================================================

  Gồm:
  - Thanh bản nháp AI đang chờ duyệt (text + hình ảnh đính kèm + Chỉnh sửa / Duyệt & Gửi / Hủy).
  - Các nút AI soạn gợi ý, Điền câu mẫu, Chọn ảnh gửi khách, ô nhập tin nhắn,
  nút Gửi và thanh Mẫu trả lời nhanh.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: draftImageAttachments.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `conversation`, `messageInput`, `sending`, `aiGenerating`,
  `quickReplies`, `aiSmartReplies`.
  - OUTPUT: Emit `update:messageInput`, `send`, `useSmartReply`,
  `generateAiDraft`, `approveAiDraft`, `discardAiDraft`, `openComposerMedia`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  conversation: {
    type: Object,
    required: true,
  },
  messageInput: {
    type: String,
    default: '',
  },
  sending: {
    type: Boolean,
    default: false,
  },
  aiGenerating: {
    type: Boolean,
    default: false,
  },
  quickReplies: {
    type: Array,
    default: () => [],
  },
  aiSmartReplies: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits([
  'update:messageInput',
  'send',
  'useSmartReply',
  'generateAiDraft',
  'approveAiDraft',
  'discardAiDraft',
  'openComposerMedia',
])

const draftImageAttachments = computed(() => {
  const atts = props.conversation?.pendingAiDraftMeta?.attachments
  if (!Array.isArray(atts))
    return []

  return atts.filter(att => att?.url)
})

function updateMessageInput(value) {
  emit('update:messageInput', value || '')
}

function applyQuickReply(text) {
  emit('update:messageInput', text || '')
}
</script>

<template>
  <div class="flex-shrink-0">
    <!-- Thanh bản nháp AI (nếu có) -->
    <Transition name="omni-draft">
      <div
        v-if="conversation.pendingAiDraftText || draftImageAttachments.length"
        class="px-4 py-2 bg-var-theme-background border-b omni-draft-panel"
      >
        <div class="d-flex align-center justify-space-between gap-2 mb-1">
          <span class="text-caption font-weight-medium text-primary d-flex align-center gap-1">
            <VIcon
              icon="tabler-sparkles"
              size="14"
            />
            Bản nháp AI đang chờ duyệt
          </span>
          <div class="d-flex align-center gap-1">
            <VBtn
              size="x-small"
              variant="text"
              color="secondary"
              @click="applyQuickReply(conversation.pendingAiDraftText)"
            >
              Chỉnh sửa
            </VBtn>
            <VBtn
              size="x-small"
              variant="tonal"
              color="success"
              :loading="sending"
              @click="emit('approveAiDraft')"
            >
              Duyệt &amp; Gửi
            </VBtn>
            <IconBtn
              size="x-small"
              color="error"
              aria-label="Hủy nháp AI"
              @click="emit('discardAiDraft')"
            >
              <VIcon
                icon="tabler-x"
                size="14"
              />
            </IconBtn>
          </div>
        </div>
        <div
          v-if="conversation.pendingAiDraftText"
          class="text-body-2 text-high-emphasis"
        >
          {{ conversation.pendingAiDraftText }}
        </div>
        <div
          v-if="draftImageAttachments.length"
          class="d-flex align-center flex-wrap gap-2 mt-2"
        >
          <VAvatar
            v-for="(att, idx) in draftImageAttachments"
            :key="idx"
            rounded
            size="52"
            class="border"
          >
            <VImg
              :src="att.url"
              cover
            />
          </VAvatar>
        </div>
      </div>
    </Transition>

    <!-- Khung soạn tin nhắn ghim đáy -->
    <div class="px-4 py-2">
      <div class="d-flex align-center flex-wrap gap-2 mb-1">
        <VBtn
          variant="text"
          color="primary"
          size="small"
          prepend-icon="tabler-sparkles"
          :loading="aiGenerating"
          @click="emit('generateAiDraft')"
        >
          AI soạn gợi ý
        </VBtn>
        <VBtn
          v-if="aiSmartReplies[0]"
          variant="text"
          color="secondary"
          size="small"
          prepend-icon="tabler-wand"
          @click="emit('useSmartReply', aiSmartReplies[0])"
        >
          Điền câu mẫu
        </VBtn>
      </div>

      <VForm
        class="d-flex align-center gap-2 mb-2"
        @submit.prevent="emit('send')"
      >
        <VBtn
          variant="tonal"
          color="secondary"
          icon="tabler-photo-plus"
          aria-label="Chọn ảnh gửi cho khách"
          :disabled="sending"
          @click="emit('openComposerMedia')"
        />

        <AppTextField
          :model-value="messageInput"
          placeholder="Nhập tin nhắn trả lời khách hàng..."
          class="flex-grow-1"
          :disabled="sending"
          @update:model-value="updateMessageInput"
        />

        <VBtn
          type="submit"
          color="primary"
          variant="flat"
          icon="tabler-send"
          :loading="sending"
          aria-label="Gửi tin nhắn"
        />
      </VForm>

      <div>
        <div class="d-flex justify-space-between align-center mb-2">
          <span class="text-caption font-weight-medium text-high-emphasis d-flex align-center gap-1">
            <VIcon
              icon="tabler-bolt"
              size="14"
              color="warning"
            />
            Mẫu trả lời nhanh
          </span>
        </div>

        <div class="d-flex align-center flex-wrap gap-2">
          <VChip
            v-for="qr in quickReplies"
            :key="qr"
            size="small"
            variant="outlined"
            color="secondary"
            label
            class="cursor-pointer"
            @click="applyQuickReply(qr)"
          >
            {{ qr }}
          </VChip>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.omni-draft-enter-active,
.omni-draft-leave-active {
  transition:
    opacity 0.2s ease,
    transform 0.24s cubic-bezier(0.22, 1, 0.36, 1);
}

.omni-draft-enter-from,
.omni-draft-leave-to {
  opacity: 0;
  transform: translateY(8px);
}

@media (prefers-reduced-motion: reduce) {
  .omni-draft-enter-active,
  .omni-draft-leave-active {
    transition: none;
  }
}
</style>
