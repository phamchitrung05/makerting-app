<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `AI Tool` (`AiWorkflowAiToolActionNode.vue`).
  CÁC HÀM/METHOD TRONG FILE: toolLabel, outputVar, idempotencyBadge.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): id/data/selected và catalog → thẻ AI Tool.
  Hiển thị công cụ, biến lưu kết quả, trạng thái chống chạy trùng
  (`Idempotent`) và chế độ bàn giao ảnh cho Agent kênh.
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

defineOptions({ name: 'AiWorkflowAiToolActionNode' })

const store = useAiWorkflowStore()

const toolLabel = computed(() => {
  const key = props.data?.tool_key || ''
  if (!key)
    return 'Chưa chọn công cụ AI'

  const matched = store.catalog.tools.find(t => t.key === key)

  return matched?.label || key
})

const outputVar = computed(() => props.data?.output_key || 'ai_tool_result')

const idempotencyBadge = computed(() => {
  const mode = props.data?.idempotency_mode
  if (mode === 'per_brief_version')
    return 'Idempotent · Theo Brief'

  if (mode === 'per_run')
    return 'Idempotent · Theo Phiên'

  return ''
})
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="ai_tool_action"
    :data="props.data"
    :selected="props.selected"
  >
    <div class="text-caption font-weight-semibold text-high-emphasis text-truncate">
      {{ toolLabel }}
    </div>
    <div class="text-caption text-medium-emphasis mt-1">
      Lưu vào: <code>state.{{ outputVar }}</code>
    </div>

    <div
      v-if="idempotencyBadge || props.data?.queue_attachments_for_channel"
      class="d-flex flex-wrap align-center gap-1 mt-1"
    >
      <VChip
        v-if="idempotencyBadge"
        size="x-small"
        color="success"
        variant="tonal"
      >
        {{ idempotencyBadge }}
      </VChip>

      <VChip
        v-if="props.data?.queue_attachments_for_channel"
        size="x-small"
        color="success"
        variant="tonal"
      >
        Bàn giao ảnh kênh
      </VChip>
    </div>
  </AiWorkflowBaseNodeCard>
</template>
