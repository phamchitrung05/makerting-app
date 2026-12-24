<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ badge tiến độ AI Workflow hiện tại của cuộc hội thoại
  trong cột thông tin phải `OmniChatContextInfoTab.vue` (Task W9).
  =====================================================================

  Giúp nhân viên nhìn 1 giây biết AI Workflow đang dẫn khách tới node nào,
  đang thiếu những thông số (`missing_slots`) gì và có lịch hẹn nhắc khách không.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : prop `progress` (object `workflow_progress` từ `InboxConversationResource`).
  - OUTPUT: Hiển thị badge tiến độ và nút nhảy sang Canvas replay phiên chạy.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { formatOmniShortTime } from '../../utils/omniChatMapper'

const props = defineProps({
  progress: {
    type: Object,
    required: true,
  },
})

const router = useRouter()

const statusMeta = computed(() => {
  const status = props.progress?.status || 'running'

  const map = {
    waiting_input: { color: 'warning', icon: 'tabler-hourglass-low', label: 'Chờ khách trả lời' },
    waiting_approval: { color: 'info', icon: 'tabler-shield-check', label: 'Chờ duyệt' },
    running: { color: 'primary', icon: 'tabler-player-play', label: 'Đang chạy' },
    escalated: { color: 'error', icon: 'tabler-hand-stop', label: 'Đã chuyển NV' },
  }

  return map[status] || {
    color: 'primary',
    icon: 'tabler-git-branch',
    label: props.progress?.status_label || status,
  }
})

const missingLabels = computed(() => {
  const raw = props.progress?.missing_slots
  if (!Array.isArray(raw))
    return []

  return raw
    .map(slot => (typeof slot === 'string' ? slot : (slot?.label || slot?.key || '')))
    .filter(Boolean)
})

const timeoutLabel = computed(() => {
  if (!props.progress?.timeout_at)
    return ''

  return formatOmniShortTime(props.progress.timeout_at)
})

function openReplayOnCanvas() {
  const workflowId = props.progress?.workflow_id
  const runId = props.progress?.run_id
  if (!workflowId)
    return

  router.push({
    name: 'admin-ai-workflow-workflows-id-canvas',
    params: { id: workflowId },
    query: runId ? { replayRunId: String(runId) } : undefined,
  })
}
</script>

<template>
  <div class="pa-3 rounded-lg border omni-wf-progress-card">
    <div class="d-flex align-center justify-space-between gap-2 mb-1">
      <div class="d-flex align-center gap-1 min-w-0">
        <VIcon
          icon="tabler-git-branch"
          size="16"
          color="primary"
          class="flex-shrink-0"
        />
        <span class="text-caption font-weight-semibold text-high-emphasis text-truncate">
          {{ progress.workflow_name || 'AI Workflow' }}
        </span>
        <VChip
          v-if="progress.workflow_version"
          size="x-small"
          color="secondary"
          variant="tonal"
          label
        >
          v{{ progress.workflow_version }}
        </VChip>
      </div>

      <VTooltip
        location="top"
        text="Xem tiến trình trực quan trên Canvas"
      >
        <template #activator="{ props: tooltipProps }">
          <VBtn
            v-bind="tooltipProps"
            icon="tabler-external-link"
            size="x-small"
            variant="text"
            color="primary"
            @click="openReplayOnCanvas"
          />
        </template>
      </VTooltip>
    </div>

    <div class="d-flex flex-wrap align-center gap-1 mb-1">
      <VChip
        size="x-small"
        :color="statusMeta.color"
        variant="tonal"
        label
        :prepend-icon="statusMeta.icon"
      >
        Đang ở bước: {{ progress.current_node_label || progress.current_node_id || 'Khởi tạo' }}
      </VChip>

      <VChip
        size="x-small"
        :color="statusMeta.color"
        variant="outlined"
        label
      >
        {{ statusMeta.label }}
      </VChip>
    </div>

    <div
      v-if="missingLabels.length"
      class="text-caption text-medium-emphasis mt-1"
    >
      <span class="font-weight-medium text-warning">Thiếu:</span>
      {{ missingLabels.join(', ') }}
    </div>

    <div
      v-if="timeoutLabel"
      class="d-flex align-center gap-1 text-caption text-medium-emphasis mt-1"
    >
      <VIcon
        icon="tabler-clock-play"
        size="13"
        color="info"
      />
      <span>Hẹn nhắc khách: {{ timeoutLabel }}</span>
      <span v-if="progress.reminder_count > 0">
        (đã nhắc {{ progress.reminder_count }} lần)
      </span>
    </div>
  </div>
</template>

<style scoped>
.omni-wf-progress-card {
  background-color: rgba(var(--v-theme-primary), 0.05);
  border-color: rgba(var(--v-theme-primary), 0.24) !important;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
