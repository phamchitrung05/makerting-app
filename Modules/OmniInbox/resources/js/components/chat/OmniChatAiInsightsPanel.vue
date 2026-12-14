<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối tab "AI Assistant" trong sidebar ngữ cảnh Live Chat
  (`OmniChatAiInsightsPanel.vue`), tách khỏi `OmniChatContextInfoTab.vue`.
  =====================================================================

  Hiển thị trạng thái dấu kẹp chưa xem/đã xem, tóm tắt hội thoại do AI
  phân tích và danh sách đề xuất hành động tiếp theo kèm badge chặng/nhóm.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `conversation`, `aiSummary`, `aiNextActions`, `aiInsightsMeta`, `markingSeen`, `aiInsightsRefreshing`.
  - OUTPUT: Emit `refreshAiInsights`, `markSeen`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import OmniChatRollingSummaryCard from './OmniChatRollingSummaryCard.vue'

defineProps({
  conversation: {
    type: Object,
    required: true,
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
  markingSeen: {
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
})

const emit = defineEmits(['refreshAiInsights', 'refreshRollingSummary', 'markSeen'])

const STAGE_BADGE_META = {
  collect_customer_info: { label: '1. Lấy thông tin', color: 'info' },
  consult_and_close: { label: '2. Chốt đơn', color: 'primary' },
  after_sales_care: { label: '3. Về sau', color: 'success' },
}

const CATEGORY_BADGE_META = {
  sales: { label: 'Tư vấn', color: 'primary' },
  crm: { label: 'CRM', color: 'info' },
  ops: { label: 'Vận hành', color: 'warning' },
}

function stageBadgeFor(stageKey) {
  return STAGE_BADGE_META[stageKey] || null
}

function categoryBadgeFor(category) {
  return CATEGORY_BADGE_META[category] || null
}
</script>

<template>
  <div>
    <div class="d-flex justify-space-between align-center gap-2 mb-3">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-sparkles"
          color="primary"
          size="18"
        />
        <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
          AI Assistant
        </span>
      </div>

      <VBtn
        size="x-small"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-refresh"
        :loading="aiInsightsRefreshing"
        @click="emit('refreshAiInsights')"
      >
        Phân tích lại
      </VBtn>
    </div>

    <div
      v-if="conversation.unseenSinceCheckpointCount > 0 || conversation.staffLastSeenTimeLabel || aiInsightsMeta?.windowRange"
      class="d-flex flex-wrap align-center justify-space-between gap-2 pa-2 rounded border omni-soft-panel mb-4"
    >
      <div class="d-flex flex-wrap align-center gap-1">
        <VChip
          v-if="conversation.unseenSinceCheckpointCount > 0"
          size="x-small"
          color="warning"
          variant="tonal"
          label
          prepend-icon="tabler-bookmark"
        >
          Chưa xem • {{ conversation.unseenSinceCheckpointCount }} tin mới
        </VChip>
        <VChip
          v-else-if="conversation.staffLastSeenTimeLabel"
          size="x-small"
          color="success"
          variant="tonal"
          label
          prepend-icon="tabler-checks"
        >
          Đã xem • {{ conversation.staffLastSeenTimeLabel }}
        </VChip>

        <VChip
          v-if="aiInsightsMeta?.windowRange"
          size="x-small"
          color="secondary"
          variant="tonal"
          label
          prepend-icon="tabler-clock"
        >
          Đợt {{ aiInsightsMeta.windowRange }}
        </VChip>
      </div>

      <VBtn
        v-if="conversation.unseenSinceCheckpointCount > 0"
        size="x-small"
        variant="tonal"
        color="primary"
        prepend-icon="tabler-check"
        :loading="markingSeen"
        @click="emit('markSeen')"
      >
        Đánh dấu đã xem
      </VBtn>
    </div>

    <div class="mb-4">
      <div class="d-flex align-center justify-space-between gap-2 text-body-2 font-weight-medium text-high-emphasis mb-1">
        <div class="d-flex align-center gap-2">
          <VIcon
            icon="tabler-file-text"
            size="16"
            color="primary"
          />
          <span>Tóm tắt hội thoại</span>
        </div>
        <span
          v-if="aiInsightsMeta?.updatedAtLabel"
          class="text-caption text-disabled font-weight-regular"
        >
          Cập nhật {{ aiInsightsMeta.updatedAtLabel }}
        </span>
      </div>
      <div class="text-body-2 text-medium-emphasis">
        {{ aiSummary }}
      </div>
    </div>

    <OmniChatRollingSummaryCard
      :rolling-summary="rollingSummary"
      :refreshing="rollingSummaryRefreshing"
      class="mb-4"
      @refresh="emit('refreshRollingSummary')"
    />

    <div>
      <div class="d-flex align-center gap-2 text-body-2 font-weight-medium text-high-emphasis mb-2">
        <VIcon
          icon="tabler-bulb"
          size="16"
          color="primary"
        />
        <span>Đề xuất hành động tiếp theo</span>
      </div>
      <div class="d-flex flex-column gap-2 text-body-2 text-medium-emphasis">
        <div
          v-for="(action, idx) in aiNextActions"
          :key="idx"
          class="pa-2 rounded border omni-soft-panel d-flex align-start gap-2"
        >
          <VIcon
            :icon="action?.priority === 'high' ? 'tabler-alert-circle' : 'tabler-circle-check'"
            size="16"
            :color="action?.priority === 'high' ? 'warning' : 'success'"
            class="mt-1 flex-shrink-0"
          />
          <div class="min-w-0 flex-grow-1">
            <div class="text-body-2 text-high-emphasis">
              {{ typeof action === 'string' ? action : action.title }}
            </div>
            <div
              v-if="typeof action === 'object' && !action.isFallback"
              class="d-flex flex-wrap align-center gap-1 mt-1"
            >
              <VChip
                v-if="stageBadgeFor(action.stage_key)"
                size="x-small"
                :color="stageBadgeFor(action.stage_key).color"
                variant="tonal"
                label
              >
                {{ stageBadgeFor(action.stage_key).label }}
              </VChip>
              <VChip
                v-if="categoryBadgeFor(action.category)"
                size="x-small"
                :color="categoryBadgeFor(action.category).color"
                variant="outlined"
                label
              >
                {{ categoryBadgeFor(action.category).label }}
              </VChip>
              <VChip
                v-if="action.priority === 'high'"
                size="x-small"
                color="error"
                variant="tonal"
                label
              >
                Ưu tiên cao
              </VChip>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.omni-soft-panel {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
