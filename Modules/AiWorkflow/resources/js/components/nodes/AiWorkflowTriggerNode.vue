<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `1. Trigger` (`AiWorkflowTriggerNode.vue`).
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

const triggerMeta = computed(() => {
  return getWorkflowTriggerMeta(props.data?.trigger_type || 'inbox_message', store.catalog.triggers)
})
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
      <span class="font-weight-medium">{{ triggerMeta.label }}</span>
    </div>
  </AiWorkflowBaseNodeCard>
</template>
