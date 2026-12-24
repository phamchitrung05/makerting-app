<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `8. Handoff / Escalate` (`AiWorkflowHandoffNode.vue`).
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

defineOptions({ name: 'AiWorkflowHandoffNode' })

const isApprovalGate = computed(() => props.data?.mode === 'approval')
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="handoff_escalate"
    :data="props.data"
    :selected="props.selected"
  >
    <div class="mb-1">
      <VChip
        size="x-small"
        :color="isApprovalGate ? 'primary' : 'secondary'"
        variant="tonal"
      >
        {{ isApprovalGate ? 'Cổng xin duyệt (Approval Gate)' : 'Chuyển nhân viên xử lý' }}
      </VChip>
    </div>

    <div
      v-if="props.data?.reason || props.data?.approval_message"
      class="text-caption text-medium-emphasis text-truncate"
    >
      {{ isApprovalGate ? props.data.approval_message : props.data.reason }}
    </div>
  </AiWorkflowBaseNodeCard>
</template>
