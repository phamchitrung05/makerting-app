<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột giữa hiển thị luồng chat & khung soạn tin nhắn (Shell gọn).
  =====================================================================

  Điều phối trạng thái rỗng và các component con trong `components/chat/`:
  - `OmniChatConversationHeader.vue`: Header người nhắn, trạng thái, AI mode, SLA.
  - `OmniChatMessageFeed.vue`       : Danh sách tin nhắn cuộn độc lập.
  - `OrderCustomerNoticePanel.vue`  : Tin báo đơn hàng chờ gửi (cuộn riêng, tối đa 40%).
  - `OmniChatComposerBox.vue`       : Thanh nháp AI + khung soạn tin & trả lời nhanh.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Shell truyền tiếp props/emits giữa `OmniChatWorkspace` và các vùng con.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `conversation`, `messages`, `messageInput`, `sending`, `aiGenerating`,
  `customerTyping`, `quickReplies`, `aiSmartReplies`, `agentAvatar`, `agentName`,
  `hasMoreMessages`, `loadingOlderMessages`, `orderNoticeRefreshKey`.
  - OUTPUT: emit `update:messageInput`, `send`, `retryMessage`, `useSmartReply`,
  `generateAiDraft`, `approveAiDraft`, `discardAiDraft`, `updateStatus`,
  `updateAiMode`, `connectChannel`, `openComposerMedia`, `loadOlderMessages`.
  =====================================================================
-->
<script setup>
import OrderCustomerNoticePanel from '@modules/Order/resources/js/components/OrderCustomerNoticePanel.vue'
import OmniChatComposerBox from './OmniChatComposerBox.vue'
import OmniChatConversationHeader from './OmniChatConversationHeader.vue'
import OmniChatMessageFeed from './OmniChatMessageFeed.vue'

defineProps({
  conversation: {
    type: Object,
    default: null,
  },
  messages: {
    type: Array,
    default: () => [],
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
  customerTyping: {
    type: Object,
    default: null,
  },
  analyzingImageKey: {
    type: String,
    default: '',
  },
  loading: {
    type: Boolean,
    default: false,
  },
  hasMoreMessages: {
    type: Boolean,
    default: false,
  },
  loadingOlderMessages: {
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
  agentAvatar: {
    type: String,
    default: '',
  },
  agentName: {
    type: String,
    default: '',
  },
  orderNoticeRefreshKey: {
    type: Number,
    default: 0,
  },
})

const emit = defineEmits([
  'update:messageInput',
  'send',
  'retryMessage',
  'analyzeImage',
  'loadOlderMessages',
  'useSmartReply',
  'generateAiDraft',
  'approveAiDraft',
  'discardAiDraft',
  'updateStatus',
  'updateAiMode',
  'switchChannel',
  'connectChannel',
  'openComposerMedia',
  'openRoomSettings',
])
</script>

<template>
  <VCol
    cols="12"
    md="5"
    class="omni-chat-col border-e d-flex flex-column"
  >
    <div
      v-if="!conversation"
      class="h-100 d-flex flex-column align-center justify-center pa-8 text-center"
    >
      <VAvatar
        size="64"
        color="primary"
        variant="tonal"
        class="mb-4"
      >
        <VIcon
          icon="tabler-messages"
          size="32"
        />
      </VAvatar>
      <div class="text-h6 mb-2">
        Sẵn sàng tiếp nhận hội thoại
      </div>
      <div class="text-body-2 text-medium-emphasis mb-5">
        Chọn một cuộc hội thoại ở cột trái hoặc kết nối Facebook Fanpage để bắt đầu nhắn tin thật.
      </div>
      <VBtn
        color="primary"
        prepend-icon="tabler-plug-connected"
        @click="emit('connectChannel')"
      >
        Quản lý Kênh kết nối
      </VBtn>
    </div>

    <template v-else>
      <OmniChatConversationHeader
        :conversation="conversation"
        @update-status="val => emit('updateStatus', val)"
        @update-ai-mode="val => emit('updateAiMode', val)"
        @switch-channel="id => emit('switchChannel', id)"
        @open-room-settings="emit('openRoomSettings')"
      />

      <AppCardLoader
        :loading="loading"
        :has-data="messages.length > 0"
        skeleton-type="list-item-avatar-two-line, list-item-two-line, list-item-avatar-two-line, list-item-two-line"
        min-height="240px"
        class="omni-chat-loader"
      >
        <OmniChatMessageFeed
          :conversation="conversation"
          :messages="messages"
          :ai-generating="aiGenerating"
          :customer-typing="customerTyping"
          :analyzing-image-key="analyzingImageKey"
          :has-more-messages="hasMoreMessages"
          :loading-older-messages="loadingOlderMessages"
          :agent-avatar="agentAvatar"
          :agent-name="agentName"
          @retry-message="id => emit('retryMessage', id)"
          @analyze-image="payload => emit('analyzeImage', payload)"
          @load-older-messages="emit('loadOlderMessages')"
        />
      </AppCardLoader>

      <OrderCustomerNoticePanel
        :conversation-id="conversation.id"
        :refresh-key="orderNoticeRefreshKey"
        compact
        class="omni-chat-order-notices"
      />

      <VDivider />

      <OmniChatComposerBox
        :conversation="conversation"
        :message-input="messageInput"
        :sending="sending"
        :ai-generating="aiGenerating"
        :quick-replies="quickReplies"
        :ai-smart-replies="aiSmartReplies"
        @update:message-input="val => emit('update:messageInput', val)"
        @send="emit('send')"
        @use-smart-reply="val => emit('useSmartReply', val)"
        @generate-ai-draft="emit('generateAiDraft')"
        @approve-ai-draft="emit('approveAiDraft')"
        @discard-ai-draft="emit('discardAiDraft')"
        @open-composer-media="emit('openComposerMedia')"
      />
    </template>
  </VCol>
</template>

<style scoped>
.omni-chat-loader {
  display: flex;
  overflow: hidden;
  flex: 1 1 0%;
  flex-direction: column;
  min-block-size: 0;
}

.omni-chat-order-notices {
  flex-shrink: 0;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  max-block-size: 40%;
  overflow-x: hidden;
  overflow-y: auto;
}

@media (max-width: 959.98px) {
  .omni-chat-order-notices {
    max-block-size: 320px;
  }
}
</style>
