<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `4. Tool Action` (`AiWorkflowToolActionNode.vue`).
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

defineOptions({ name: 'AiWorkflowToolActionNode' })

const store = useAiWorkflowStore()

const toolLabel = computed(() => {
  const key = props.data?.tool_key || ''
  if (!key)
    return 'Chưa chọn công cụ'

  const matched = store.catalog.tools.find(t => t.key === key)

  return matched?.label || key
})

const outputVar = computed(() => props.data?.output_key || 'last_tool')
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="tool_action"
    :data="props.data"
    :selected="props.selected"
  >
    <div class="text-caption font-weight-semibold text-high-emphasis text-truncate">
      {{ toolLabel }}
    </div>
    <div class="text-caption text-medium-emphasis mt-1">
      Lưu vào: <code>state.{{ outputVar }}</code>
    </div>
  </AiWorkflowBaseNodeCard>
</template>
