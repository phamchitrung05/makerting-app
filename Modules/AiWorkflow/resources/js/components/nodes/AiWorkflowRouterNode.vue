<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `2. AI Router` (`AiWorkflowRouterNode.vue`).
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

defineOptions({ name: 'AiWorkflowRouterNode' })

const branchCount = computed(() => (Array.isArray(props.data?.branches) ? props.data.branches.length : 0))
const fastPath = computed(() => props.data?.enable_keyword_fast_path !== false)
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="ai_router"
    :data="props.data"
    :selected="props.selected"
  >
    <div class="d-flex flex-wrap align-center gap-1">
      <VChip
        size="x-small"
        color="primary"
        variant="tonal"
      >
        {{ branchCount }} nhánh ý định
      </VChip>

      <VChip
        v-if="fastPath"
        size="x-small"
        color="info"
        variant="tonal"
      >
        Từ khóa 0 token
      </VChip>
    </div>
  </AiWorkflowBaseNodeCard>
</template>
