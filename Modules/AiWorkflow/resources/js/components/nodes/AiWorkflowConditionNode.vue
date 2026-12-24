<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `5. Condition` (`AiWorkflowConditionNode.vue`).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import AiWorkflowBaseNodeCard from './AiWorkflowBaseNodeCard.vue'

const props = defineProps({
  id: { type: String, required: true },
  data: { type: Object, default: () => ({}) },
  selected: { type: Boolean, default: false },
})

defineOptions({ name: 'AiWorkflowConditionNode' })

const expressionSummary = computed(() => {
  const cases = Array.isArray(props.data?.cases) ? props.data.cases : []
  if (cases.length > 0)
    return `${cases.length} nhánh điều kiện (Multi-case)`

  const expr = String(props.data?.expression || '').trim()

  return expr || 'Chưa nhập biểu thức điều kiện'
})
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="condition"
    :data="props.data"
    :selected="props.selected"
  >
    <div class="wf-expr-preview px-2 py-1 rounded text-caption text-truncate">
      {{ expressionSummary }}
    </div>
  </AiWorkflowBaseNodeCard>
</template>

<style scoped>
.wf-expr-preview {
  background-color: rgba(var(--v-theme-on-surface), 0.05);
  color: rgb(var(--v-theme-primary));
  font-family: monospace;
}
</style>
