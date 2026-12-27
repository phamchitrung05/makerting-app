<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột phải hiển thị hồ sơ CRM, AI Assistant, Ghi chú nội bộ
  và Kho Media của hội thoại hiện tại (Shell gọn 2 Tab).
  =====================================================================

  Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
  - Gắn 2 tab chuyên biệt trong `components/tabs/`:
  `OmniChatContextInfoTab.vue` và `OmniChatContextMediaTab.vue`.
  - Dùng composable `useOmniChatContextMedia` quản lý bộ lọc & preview media.
  - Dùng hộp thoại xem trước `OmniChatMediaPreviewDialog.vue` trong `components/dialogs/`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - watcher [rightMainTab, mediaOriginFilter, conversation.id, mediaItems.length]:
  đặt lại form tạm khi đổi hội thoại và đồng bộ `PerfectScrollbar`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `conversation`, `customerTags`, `customerStatus`, `aiSummary`,
  `aiNextActions`, `internalTasks`, `interactionHistory`,
  `metrics`, `mediaItems`, `mediaCounts`, `mediaLoading`, `savingMediaKey`, `sending`.
  - OUTPUT: emit `update:customerStatus`, `addTag`, `saveContact`,
  `addTask`, `toggleTask`, `refreshMedia`, `openMediaPicker`, `sendMedia`, `saveInboundMedia`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { nextTick, ref, watch } from 'vue'
import { useOmniChatContextMedia } from '../../composables/useOmniChatContextMedia'
import OmniChatMediaPreviewDialog from '../dialogs/OmniChatMediaPreviewDialog.vue'
import OmniChatContextInfoTab from '../tabs/OmniChatContextInfoTab.vue'
import OmniChatContextLearningTab from '../tabs/OmniChatContextLearningTab.vue'
import OmniChatContextMediaTab from '../tabs/OmniChatContextMediaTab.vue'
import OmniChatContextMembersTab from '../tabs/OmniChatContextMembersTab.vue'
import OmniChatContextRollingMemoryTab from '../tabs/OmniChatContextRollingMemoryTab.vue'

const props = defineProps({
  conversation: {
    type: Object,
    default: null,
  },
  customerTags: {
    type: Array,
    default: () => [],
  },
  customerStatus: {
    type: String,
    default: 'Khách hàng tiềm năng',
  },
  aiSummary: {
    type: String,
    default: '',
  },
  aiNextActions: {
    type: Array,
    default: () => [],
  },
  aiInsightsMeta: {
    type: Object,
    default: null,
  },
  rollingSummary: {
    type: Object,
    default: null,
  },
  workChecklist: {
    type: Object,
    default: () => ({
      stages: [],
      extra_tasks: [],
      completed_stages_count: 0,
      total_stages_count: 3,
    }),
  },
  internalNotes: {
    type: Array,
    default: () => [],
  },
  interactionHistory: {
    type: Array,
    default: () => [],
  },
  metrics: {
    type: Array,
    default: () => [],
  },
  mediaItems: {
    type: Array,
    default: () => [],
  },
  mediaCounts: {
    type: Object,
    default: () => ({ all: 0, ai: 0, staff: 0, customer: 0 }),
  },
  mediaLoading: {
    type: Boolean,
    default: false,
  },
  qaExamples: {
    type: Array,
    default: () => [],
  },
  qaCandidates: {
    type: Array,
    default: () => [],
  },
  qaEpisodes: {
    type: Array,
    default: () => [],
  },
  qaCounts: {
    type: Object,
    default: () => ({ all: 0, pending: 0, approved: 0, candidates: 0, episodes: 0 }),
  },
  qaLoading: {
    type: Boolean,
    default: false,
  },
  qaDistilling: {
    type: Boolean,
    default: false,
  },
  qaBusyId: {
    type: Number,
    default: null,
  },
  qaCandidateBusyId: {
    type: Number,
    default: null,
  },
  groupMembers: {
    type: Object,
    default: () => ({ group: null, members: [], total: 0, source: 'idle' }),
  },
  groupMembersLoading: {
    type: Boolean,
    default: false,
  },
  savingMediaKey: {
    type: String,
    default: '',
  },
  sending: {
    type: Boolean,
    default: false,
  },
  markingSeen: {
    type: Boolean,
    default: false,
  },
  customerSyncing: {
    type: Boolean,
    default: false,
  },
  aiInsightsRefreshing: {
    type: Boolean,
    default: false,
  },
  rollingSummaryRefreshing: {
    type: Boolean,
    default: false,
  },
  workChecklistSaving: {
    type: Boolean,
    default: false,
  },
  noteSaving: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'update:customerStatus',
  'openRoomSettings',
  'addTag',
  'saveContact',
  'syncCustomer',
  'markSeen',
  'refreshAiInsights',
  'refreshRollingSummary',
  'toggleWorkStage',
  'addTask',
  'toggleTask',
  'deleteTask',
  'addNote',
  'deleteNote',
  'refreshMedia',
  'refreshMembers',
  'openMediaPicker',
  'sendMedia',
  'saveInboundMedia',
  'refreshQa',
  'distillQa',
  'createQa',
  'updateQa',
  'approveQa',
  'unapproveQa',
  'deleteQa',
  'reviewQaCandidate',
])

const rightMainTab = ref('info')
const infoTabRef = ref(null)
const mediaTabRef = ref(null)
const learningTabRef = ref(null)
const membersTabRef = ref(null)
const memoryTabRef = ref(null)

const {
  mediaOriginFilter,
  previewDialogOpen,
  mediaFilterChips,
  filteredMediaItems,
  activePreviewItem,
  openMediaPreview,
  resetMediaUiState,
} = useOmniChatContextMedia({
  mediaItems: () => props.mediaItems,
  mediaCounts: () => props.mediaCounts,
})

watch(
  () => [
    rightMainTab.value,
    mediaOriginFilter.value,
    props.conversation?.id,
    props.conversation?.isGroup,
    props.mediaItems.length,
    props.qaExamples.length,
    props.qaCandidates.length,
    props.qaEpisodes.length,
    props.groupMembers?.members?.length || 0,
  ],
  async ([, , newConvId, newIsGroup], [, , oldConvId]) => {
    if (!newIsGroup && rightMainTab.value === 'members')
      rightMainTab.value = 'info'

    if (newConvId !== oldConvId) {
      infoTabRef.value?.resetTransientForms?.()
      learningTabRef.value?.resetTransientForms?.()
      resetMediaUiState()
    }

    await nextTick()
    infoTabRef.value?.updateScroll?.()
    mediaTabRef.value?.updateScroll?.()
    learningTabRef.value?.updateScroll?.()
    membersTabRef.value?.updateScroll?.()
    memoryTabRef.value?.updateScroll?.()
  },
)
</script>

<template>
  <VCol
    cols="12"
    md="4"
    class="omni-chat-col d-flex flex-column"
  >
    <template v-if="conversation">
      <!-- Các Tab cố định ở đầu cột phải: Thông tin | Media | AI Học | Thành viên (nhóm) | Trí nhớ -->
      <VTabs
        v-model="rightMainTab"
        color="primary"
        show-arrows
        class="omni-right-tabs flex-shrink-0 border-b"
      >
        <VTab value="info">
          <VIcon
            icon="tabler-user"
            size="18"
            class="me-2"
          />
          Thông tin
        </VTab>
        <VTab value="media">
          <VIcon
            icon="tabler-photo"
            size="18"
            class="me-2"
          />
          Media
          <VChip
            v-if="Number(mediaCounts?.all || 0) > 0"
            size="x-small"
            :color="rightMainTab === 'media' ? 'primary' : 'secondary'"
            variant="tonal"
            label
            class="ms-2"
          >
            {{ mediaCounts.all }}
          </VChip>
        </VTab>
        <VTab value="learning">
          <VIcon
            icon="tabler-brain"
            size="18"
            class="me-2"
          />
          AI Học
          <VChip
            v-if="Number(qaCounts?.pending || 0) > 0 || Number(qaCounts?.all || 0) > 0"
            size="x-small"
            :color="Number(qaCounts?.pending || 0) > 0 ? 'warning' : (rightMainTab === 'learning' ? 'primary' : 'secondary')"
            :variant="Number(qaCounts?.pending || 0) > 0 ? 'flat' : 'tonal'"
            label
            class="ms-2"
          >
            {{ Number(qaCounts?.pending || 0) > 0 ? qaCounts.pending : qaCounts.all }}
          </VChip>
        </VTab>
        <VTab
          v-if="conversation?.isGroup"
          value="members"
        >
          <VIcon
            icon="tabler-users-group"
            size="18"
            class="me-2"
          />
          Thành viên
          <VChip
            v-if="Number(groupMembers?.total || groupMembers?.members?.length || 0) > 0"
            size="x-small"
            :color="rightMainTab === 'members' ? 'primary' : 'secondary'"
            variant="tonal"
            label
            class="ms-2"
          >
            {{ groupMembers.total || groupMembers.members.length }}
          </VChip>
        </VTab>
        <VTab value="memory">
          <VIcon
            icon="tabler-layers-intersect"
            size="18"
            class="me-2"
          />
          Trí nhớ
          <VChip
            v-if="Number(rollingSummary?.summarized_messages_count || 0) > 0"
            size="x-small"
            :color="rightMainTab === 'memory' ? 'primary' : 'secondary'"
            variant="tonal"
            label
            class="ms-2"
          >
            {{ rollingSummary.summarized_messages_count }}
          </VChip>
        </VTab>
      </VTabs>

      <VWindow
        v-model="rightMainTab"
        :touch="false"
        class="omni-right-window"
      >
        <VWindowItem
          value="info"
          class="omni-right-window-item"
        >
          <OmniChatContextInfoTab
            ref="infoTabRef"
            :conversation="conversation"
            :customer-tags="customerTags"
            :customer-status="customerStatus"
            :ai-summary="aiSummary"
            :ai-next-actions="aiNextActions"
            :ai-insights-meta="aiInsightsMeta"
            :work-checklist="workChecklist"
            :internal-notes="internalNotes"
            :interaction-history="interactionHistory"
            :metrics="metrics"
            :marking-seen="markingSeen"
            :customer-syncing="customerSyncing"
            :ai-insights-refreshing="aiInsightsRefreshing"
            :work-checklist-saving="workChecklistSaving"
            :note-saving="noteSaving"
            @update:customer-status="val => emit('update:customerStatus', val)"
            @open-room-settings="emit('openRoomSettings')"
            @add-tag="val => emit('addTag', val)"
            @save-contact="val => emit('saveContact', val)"
            @sync-customer="emit('syncCustomer')"
            @mark-seen="emit('markSeen')"
            @refresh-ai-insights="emit('refreshAiInsights')"
            @toggle-work-stage="val => emit('toggleWorkStage', val)"
            @add-task="val => emit('addTask', val)"
            @toggle-task="val => emit('toggleTask', val)"
            @delete-task="val => emit('deleteTask', val)"
            @add-note="val => emit('addNote', val)"
            @delete-note="val => emit('deleteNote', val)"
          />
        </VWindowItem>

        <VWindowItem
          value="media"
          class="omni-right-window-item"
        >
          <OmniChatContextMediaTab
            ref="mediaTabRef"
            v-model:origin-filter="mediaOriginFilter"
            :filter-chips="mediaFilterChips"
            :items="filteredMediaItems"
            :loading="mediaLoading"
            :saving-media-key="savingMediaKey"
            :sending="sending"
            @open-media-picker="emit('openMediaPicker')"
            @refresh-media="emit('refreshMedia')"
            @preview-media="openMediaPreview"
            @save-inbound-media="val => emit('saveInboundMedia', val)"
            @send-media="val => emit('sendMedia', val)"
          />
        </VWindowItem>

        <VWindowItem
          value="learning"
          class="omni-right-window-item"
        >
          <OmniChatContextLearningTab
            ref="learningTabRef"
            :items="qaExamples"
            :candidates="qaCandidates"
            :episodes="qaEpisodes"
            :counts="qaCounts"
            :loading="qaLoading"
            :distilling="qaDistilling"
            :busy-id="qaBusyId"
            :candidate-busy-id="qaCandidateBusyId"
            @distill="emit('distillQa')"
            @refresh="emit('refreshQa')"
            @create-example="val => emit('createQa', val)"
            @update-example="val => emit('updateQa', val)"
            @approve-example="val => emit('approveQa', val)"
            @unapprove-example="val => emit('unapproveQa', val)"
            @delete-example="val => emit('deleteQa', val)"
            @review-candidate="val => emit('reviewQaCandidate', val)"
          />
        </VWindowItem>

        <VWindowItem
          v-if="conversation?.isGroup"
          value="members"
          class="omni-right-window-item"
        >
          <OmniChatContextMembersTab
            ref="membersTabRef"
            :group-members="groupMembers"
            :loading="groupMembersLoading"
            @refresh="emit('refreshMembers')"
          />
        </VWindowItem>

        <VWindowItem
          value="memory"
          class="omni-right-window-item"
        >
          <OmniChatContextRollingMemoryTab
            ref="memoryTabRef"
            :rolling-summary="rollingSummary"
            :refreshing="rollingSummaryRefreshing"
            @refresh="emit('refreshRollingSummary')"
          />
        </VWindowItem>
      </VWindow>
    </template>

    <div
      v-else
      class="h-100 d-flex align-center justify-center pa-6 text-body-2 text-medium-emphasis text-center"
    >
      Chưa chọn cuộc hội thoại để hiển thị hồ sơ CRM.
    </div>

    <!-- Dialog xem trước & thao tác chi tiết 1 media -->
    <OmniChatMediaPreviewDialog
      v-model="previewDialogOpen"
      :item="activePreviewItem"
      :saving-media-key="savingMediaKey"
      :sending="sending"
      @save-inbound-media="val => emit('saveInboundMedia', val)"
      @send-media="val => emit('sendMedia', val)"
    />
  </VCol>
</template>

<style scoped>
.omni-right-tabs {
  flex: 0 0 auto !important;
}

.omni-right-tabs :deep(.v-tab) {
  flex: 1 0 auto;
  max-inline-size: none;
  min-inline-size: fit-content;
  padding-inline: 12px;
}

.omni-right-window {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  min-block-size: 0;
  overflow: hidden !important;
}

.omni-right-window :deep(.v-window__container) {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100% !important;
  min-block-size: 0;
  overflow: hidden;
}

.omni-right-window-item {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.omni-right-window-item :deep(.omni-chat-scroll-full) {
  position: relative;
  flex: 1 1 0%;
  block-size: auto;
  min-block-size: 0;
  overflow: hidden;
}
</style>
