<!--
  =====================================================================
  CHỨC NĂNG FILE: View chính của trang Inbox Chat đa kênh (Shell 3 cột gọn).
  =====================================================================

  Tuân thủ Section 5 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` và
  `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
  - Ủy quyền toàn bộ state, realtime, fallback polling & API sang
  composable `useOmniChatWorkspace.js`.
  - Gắn kết 3 cột cố định viewport: `OmniChatThreadList`, `OmniChatConversation`,
  `OmniChatContextSidebar` và hộp thoại chọn ảnh `MediaPickerDialog`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Điều phối hoàn toàn thông qua `useOmniChatWorkspace`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route query `conversation_id`, state `useOmniInboxStore`.
  - OUTPUT: Workspace 3 cột tương tác Live Chat thời gian thực.
  =====================================================================
-->
<script setup>
import { ref, shallowRef } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import OmniChatContextSidebar from '../components/chat/OmniChatContextSidebar.vue'
import OmniChatConversation from '../components/chat/OmniChatConversation.vue'
import OmniChatThreadList from '../components/chat/OmniChatThreadList.vue'
import OmniChatLinkCustomerDialog from '../components/dialogs/OmniChatLinkCustomerDialog.vue'
import OmniChatRoomSettingsDialog from '../components/dialogs/OmniChatRoomSettingsDialog.vue'
import { useOmniChatWorkspace } from '../composables/useOmniChatWorkspace'
import {
  CHAT_QUICK_REPLIES,
} from '../data/omniChatStaticData'

const mediaPickerRef = ref(null)
const roomSettingsOpen = shallowRef(false)

const {
  store,
  searchChat,
  activeListFilter,
  messageInput,
  mediaPickerMode,
  orderNoticeRefreshKey,
  currentAgentName,
  currentAgentAvatar,
  uiConversations,
  filterItems,
  filteredConversations,
  selectedConv,
  activeMessages,
  activeHasMoreMessages,
  activeCustomerTyping,
  activeAiSummary,
  activeAiNextActions,
  activeAiInsightsMeta,
  activeRollingSummary,
  activeAiSmartReplies,
  activeWorkChecklist,
  activeInternalNotes,
  activeInteractionHistory,
  activeMetrics,
  selectConversation,
  loadConversations,
  loadOlderMessages,
  markActiveConversationSeen,
  handleRefreshAiInsights,
  handleRefreshRollingSummary,
  handleToggleWorkStage,
  sendMessage,
  retryMessage,
  analyzeMessageImage,
  handleGenerateAiDraft,
  handleApproveAiDraft,
  handleDiscardAiDraft,
  useSmartReply,
  addCustomerTag,
  updateCustomerStatus,
  updateConversationStatus,
  updateConversationAiMode,
  updateTrainingSettings,
  saveCustomerContact,
  customerLinkDialog,
  handleSyncCustomer,
  handleLinkCustomer,
  handleCreateAndLinkCustomer,
  handleUnlinkCustomer,
  handlePushCustomerFields,
  addInternalTask,
  toggleInternalTask,
  deleteInternalTask,
  addInternalNote,
  deleteInternalNote,
  goToChannels,
  refreshConversationMedia,
  refreshConversationMembers,
  openMediaPicker,
  onMediaPickerSelected,
  sendMediaFromTab,
  saveInboundMediaItem,
  refreshConversationQaExamples,
  distillConversationQaExamples,
  createConversationQaExample,
  updateConversationQaExample,
  approveConversationQaExample,
  unapproveConversationQaExample,
  deleteConversationQaExample,
  reviewConversationQaCandidate,
} = useOmniChatWorkspace({ mediaPickerRef })
</script>

<template>
  <!-- Khung Workspace 3 cột cố định viewport chuẩn Mục 5 -->
  <VLayout
    class="omni-chat-layout"
    style="z-index: 0"
  >
    <VMain class="omni-chat-main">
      <VCard
        flat
        class="omni-chat-card h-100 d-flex flex-column"
      >
        <VProgressLinear
          v-if="store.conversationsLoading"
          indeterminate
          color="primary"
        />

        <VRow
          no-gutters
          class="flex-grow-1 omni-chat-row"
        >
          <OmniChatThreadList
            :conversations="filteredConversations"
            :total-raw-count="uiConversations.length"
            :selected-id="selectedConv?.id || null"
            :search="searchChat"
            :active-filter="activeListFilter"
            :filter-items="filterItems"
            @update:search="searchChat = $event"
            @update:active-filter="activeListFilter = $event"
            @select="selectConversation"
            @refresh="loadConversations(false)"
            @connect-channel="goToChannels"
          />

          <OmniChatConversation
            :conversation="selectedConv"
            :messages="activeMessages"
            :message-input="messageInput"
            :sending="store.sending"
            :ai-generating="store.aiGenerating"
            :customer-typing="activeCustomerTyping"
            :analyzing-image-key="store.analyzingImageKey"
            :loading="store.activeLoading"
            :has-more-messages="activeHasMoreMessages"
            :loading-older-messages="store.loadingOlderMessages"
            :quick-replies="CHAT_QUICK_REPLIES"
            :ai-smart-replies="activeAiSmartReplies"
            :agent-avatar="currentAgentAvatar"
            :agent-name="currentAgentName"
            :order-notice-refresh-key="orderNoticeRefreshKey"
            @update:message-input="messageInput = $event"
            @send="sendMessage"
            @retry-message="retryMessage"
            @analyze-image="analyzeMessageImage"
            @load-older-messages="loadOlderMessages"
            @use-smart-reply="useSmartReply"
            @generate-ai-draft="handleGenerateAiDraft"
            @approve-ai-draft="handleApproveAiDraft"
            @discard-ai-draft="handleDiscardAiDraft"
            @update-status="updateConversationStatus"
            @update-ai-mode="updateConversationAiMode"
            @switch-channel="selectConversation"
            @connect-channel="goToChannels"
            @open-composer-media="openMediaPicker('send')"
            @open-room-settings="roomSettingsOpen = true"
          />

          <OmniChatContextSidebar
            :conversation="selectedConv"
            :customer-tags="selectedConv?.tags || []"
            :customer-status="selectedConv?.customerStatus || 'Khách hàng tiềm năng'"
            :ai-summary="activeAiSummary"
            :ai-next-actions="activeAiNextActions"
            :ai-insights-meta="activeAiInsightsMeta"
            :rolling-summary="activeRollingSummary"
            :work-checklist="activeWorkChecklist"
            :internal-notes="activeInternalNotes"
            :interaction-history="activeInteractionHistory"
            :metrics="activeMetrics"
            :media-items="store.conversationMedia.items"
            :media-counts="store.conversationMedia.counts"
            :media-loading="store.conversationMediaLoading"
            :qa-examples="store.conversationQaExamples.items"
            :qa-candidates="store.conversationQaExamples.candidates"
            :qa-episodes="store.conversationQaExamples.episodes"
            :qa-counts="store.conversationQaExamples.counts"
            :qa-loading="store.conversationQaLoading"
            :qa-distilling="store.conversationQaDistilling"
            :qa-busy-id="store.qaExampleBusyId"
            :qa-candidate-busy-id="store.qaCandidateBusyId"
            :group-members="store.conversationMembers"
            :group-members-loading="store.conversationMembersLoading"
            :saving-media-key="store.savingInboundMediaKey"
            :sending="store.sending"
            :marking-seen="store.markingSeen"
            :customer-syncing="store.customerSyncing"
            :ai-insights-refreshing="store.aiInsightsRefreshing"
            :rolling-summary-refreshing="store.rollingSummaryRefreshing"
            :work-checklist-saving="store.workChecklistSaving"
            :note-saving="store.noteSaving"
            @update:customer-status="updateCustomerStatus"
            @open-room-settings="roomSettingsOpen = true"
            @add-tag="addCustomerTag"
            @save-contact="saveCustomerContact"
            @sync-customer="handleSyncCustomer"
            @mark-seen="markActiveConversationSeen"
            @refresh-ai-insights="handleRefreshAiInsights"
            @refresh-rolling-summary="handleRefreshRollingSummary"
            @toggle-work-stage="handleToggleWorkStage"
            @add-task="addInternalTask"
            @toggle-task="toggleInternalTask"
            @delete-task="deleteInternalTask"
            @add-note="addInternalNote"
            @delete-note="deleteInternalNote"
            @refresh-media="refreshConversationMedia"
            @refresh-members="refreshConversationMembers"
            @open-media-picker="openMediaPicker('attach')"
            @send-media="sendMediaFromTab"
            @save-inbound-media="saveInboundMediaItem"
            @refresh-qa="refreshConversationQaExamples"
            @distill-qa="distillConversationQaExamples"
            @create-qa="createConversationQaExample"
            @update-qa="updateConversationQaExample"
            @approve-qa="approveConversationQaExample"
            @unapprove-qa="unapproveConversationQaExample"
            @delete-qa="deleteConversationQaExample"
            @review-qa-candidate="reviewConversationQaCandidate"
          />
        </VRow>
      </VCard>
    </VMain>

    <MediaPickerDialog
      ref="mediaPickerRef"
      multiple
      :allowed-kinds="['image']"
      :title="mediaPickerMode === 'send' ? 'Chọn ảnh gửi cho khách hàng' : 'Chọn hoặc tạo ảnh cho hội thoại'"
      @select="onMediaPickerSelected"
    />

    <OmniChatRoomSettingsDialog
      v-model="roomSettingsOpen"
      :conversation="selectedConv"
      @update-training="updateTrainingSettings"
    />

    <OmniChatLinkCustomerDialog
      v-model="customerLinkDialog.open"
      :conversation="selectedConv"
      :mode="customerLinkDialog.mode"
      :candidates="customerLinkDialog.candidates"
      :diffs="customerLinkDialog.diffs"
      :busy="store.customerSyncing"
      @link="handleLinkCustomer"
      @create-and-link="handleCreateAndLinkCustomer"
      @unlink="handleUnlinkCustomer"
      @push-fields="handlePushCustomerFields"
    />
  </VLayout>
</template>

<style lang="scss" scoped>
@use "@styles/variables/vuetify";
@use "@core-scss/base/mixins";

.omni-chat-layout {
  border-radius: vuetify.$card-border-radius;

  @include mixins.elevation(vuetify.$card-elevation);
}

@media (min-width: 960px) {
  .omni-chat-layout {
    overflow: hidden !important;
    block-size: 100%;
    max-block-size: 100%;
  }

  .omni-chat-main {
    display: flex;
    overflow: hidden;
    flex: 1 1 0;
    flex-direction: column;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
  }

  .omni-chat-card,
  .omni-chat-row {
    overflow: hidden;
    flex: 1 1 0;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
  }

  :deep(.omni-chat-col) {
    overflow: hidden;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
  }

  :deep(.omni-chat-scroll),
  :deep(.omni-chat-scroll-full) {
    flex: 1 1 0;
    block-size: 100%;
    min-block-size: 0;
  }
}

@media (max-width: 959.98px) {
  :deep(.omni-chat-scroll) {
    max-block-size: 460px;
  }
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
