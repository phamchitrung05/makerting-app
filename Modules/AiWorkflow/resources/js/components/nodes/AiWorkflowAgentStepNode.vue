<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `6. Agent Step` (`AiWorkflowAgentStepNode.vue`).
  Hiển thị rõ nguồn Agent (Agent của kênh vs Chuyên gia cố định) và chế độ
  Hậu trường (`background_return`).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useAiWorkflowStore } from '../../stores/aiWorkflow'
import AiWorkflowBaseNodeCard from './AiWorkflowBaseNodeCard.vue'

const props = defineProps({
  id: { type: String, required: true },
  data: { type: Object, default: () => ({}) },
  selected: { type: Boolean, default: false },
})

defineOptions({ name: 'AiWorkflowAgentStepNode' })

const store = useAiWorkflowStore()

const isChannelSource = computed(() => {
  const raw = props.data?.agent_source
  if (raw === 'channel' || raw === 'fixed')
    return raw === 'channel'

  return !props.data?.agent_code
})

const isBackground = computed(() => props.data?.collaboration_mode === 'background_return')

const agentDisplay = computed(() => {
  if (isChannelSource.value)
    return 'Agent của kênh (Trung lập)'

  const code = props.data?.agent_code || ''
  if (!code)
    return 'Chưa chọn AI Agent'

  const found = store.catalog.agents.find(a => a.code === code)

  return found?.name || code
})

const skillCount = computed(() => (Array.isArray(props.data?.skill_codes) ? props.data.skill_codes.length : 0))

const watchedSlotsCount = computed(() => (
  Array.isArray(props.data?.watched_slots) ? props.data.watched_slots.filter(Boolean).length : 0
))

const hasConfirmationContext = computed(() => Boolean(String(props.data?.confirmation_context || '').trim()))
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="agent_step"
    :data="props.data"
    :selected="props.selected"
  >
    <div class="text-caption font-weight-semibold text-high-emphasis text-truncate mb-1">
      {{ agentDisplay }}
    </div>

    <div class="d-flex flex-wrap align-center gap-1">
      <VChip
        v-if="isChannelSource"
        size="x-small"
        color="primary"
        variant="tonal"
      >
        Giọng kênh
      </VChip>

      <VChip
        v-if="isBackground"
        size="x-small"
        color="info"
        variant="tonal"
      >
        Hậu trường
      </VChip>

      <VChip
        size="x-small"
        color="success"
        variant="tonal"
      >
        {{ skillCount > 0 ? `${skillCount} Skill` : 'Full Skill Agent' }}
      </VChip>

      <VChip
        v-if="!isBackground && props.data?.wait_for_reply"
        size="x-small"
        color="warning"
        variant="tonal"
      >
        Chờ khách đáp
      </VChip>

      <VChip
        v-if="!isBackground && props.data?.wait_for_reply && watchedSlotsCount > 0"
        size="x-small"
        color="info"
        variant="tonal"
      >
        Bắt đổi ý ({{ watchedSlotsCount }})
      </VChip>

      <VChip
        v-if="!isBackground && props.data?.wait_for_reply && hasConfirmationContext"
        size="x-small"
        color="secondary"
        variant="tonal"
      >
        Khóa "Ok"
      </VChip>
    </div>
  </AiWorkflowBaseNodeCard>
</template>
