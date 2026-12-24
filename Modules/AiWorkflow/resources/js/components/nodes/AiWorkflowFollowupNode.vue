<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `7. Follow-up Wait` (`AiWorkflowFollowupNode.vue`).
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

defineOptions({ name: 'AiWorkflowFollowupNode' })

const maxReminders = computed(() => Number(props.data?.max_reminders ?? 1))

const deliveryLabel = computed(() => {
  return props.data?.delivery_mode === 'draft_for_approval'
    ? 'Lưu nháp chờ duyệt'
    : 'Gửi tự động'
})
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="followup_wait"
    :data="props.data"
    :selected="props.selected"
  >
    <div class="d-flex flex-wrap align-center gap-1">
      <VChip
        size="x-small"
        color="warning"
        variant="tonal"
      >
        Tối đa {{ maxReminders }} lần nhắc
      </VChip>

      <VChip
        size="x-small"
        color="info"
        variant="tonal"
      >
        {{ deliveryLabel }}
      </VChip>
    </div>
    <div class="text-caption text-medium-emphasis mt-1">
      Tự động né khung giờ yên tĩnh
    </div>
  </AiWorkflowBaseNodeCard>
</template>
