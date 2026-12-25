<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `1. Trigger` (`AiWorkflowTriggerNode.vue`).
  Hiển thị nguồn kích hoạt và huy hiệu `Entry Guard` khi bật lọc tín hiệu.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useAiWorkflowStore } from '../../stores/aiWorkflow'
import { getWorkflowTriggerMeta } from '../../utils/aiWorkflowMeta'
import AiWorkflowBaseNodeCard from './AiWorkflowBaseNodeCard.vue'

const props = defineProps({
  id: { type: String, required: true },
  data: { type: Object, default: () => ({}) },
  selected: { type: Boolean, default: false },
})

defineOptions({ name: 'AiWorkflowTriggerNode' })

const store = useAiWorkflowStore()

const triggerType = computed(() => props.data?.trigger_type || 'inbox_message')

const triggerMeta = computed(() => {
  return getWorkflowTriggerMeta(triggerType.value, store.catalog.triggers)
})

const isBuyingSignalGuard = computed(() => (
  triggerType.value === 'inbox_message' && props.data?.entry_mode === 'buying_signal'
))

const keywordCount = computed(() => (
  Array.isArray(props.data?.buying_keywords) ? props.data.buying_keywords.filter(Boolean).length : 0
))
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="trigger"
    :data="props.data"
    :selected="props.selected"
    hide-target-handle
  >
    <div class="d-flex align-center gap-2 text-caption text-high-emphasis">
      <VIcon
        :icon="triggerMeta.icon"
        color="primary"
        size="15"
      />
      <span class="font-weight-medium text-truncate">{{ triggerMeta.label }}</span>
    </div>

    <div
      v-if="isBuyingSignalGuard"
      class="d-flex flex-wrap align-center gap-1 mt-1"
    >
      <VChip
        size="x-small"
        color="info"
        variant="tonal"
      >
        Entry Guard · Tín hiệu mua
      </VChip>

      <VChip
        v-if="keywordCount > 0"
        size="x-small"
        color="secondary"
        variant="tonal"
      >
        {{ keywordCount }} từ khóa
      </VChip>
    </div>
  </AiWorkflowBaseNodeCard>
</template>
