<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Node `3. Collect Brief` (`AiWorkflowCollectBriefNode.vue`).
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

defineOptions({ name: 'AiWorkflowCollectBriefNode' })

const slots = computed(() => (Array.isArray(props.data?.slots) ? props.data.slots : []))

const timeoutLabel = computed(() => {
  const sec = Number(props.data?.timeout_seconds ?? 7200)
  if (!sec || sec <= 0)
    return 'Không hẹn giờ'

  if (sec >= 3600 && sec % 3600 === 0)
    return `Chờ ${sec / 3600}h`

  return `Chờ ${Math.max(1, Math.round(sec / 60))}p`
})
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    node-type="collect_brief"
    :data="props.data"
    :selected="props.selected"
  >
    <div
      v-if="slots.length"
      class="d-flex flex-wrap gap-1 mb-1"
    >
      <VChip
        v-for="slot in slots.slice(0, 4)"
        :key="slot.key"
        size="x-small"
        :color="slot.required !== false ? 'warning' : 'secondary'"
        variant="tonal"
      >
        {{ slot.key }}{{ slot.required !== false ? '*' : '' }}
      </VChip>

      <span
        v-if="slots.length > 4"
        class="text-caption text-medium-emphasis"
      >
        +{{ slots.length - 4 }}
      </span>
    </div>

    <div
      v-else
      class="text-caption text-error mb-1"
    >
      Chưa khai báo slot cần gom
    </div>

    <div class="d-flex flex-wrap align-center justify-space-between gap-1 text-caption text-medium-emphasis">
      <span>Tối đa {{ props.data?.max_questions_per_turn || 2 }} câu/lượt • {{ timeoutLabel }}</span>
      <VChip
        v-if="props.data?.inherit_channel_persona !== false"
        size="x-small"
        color="primary"
        variant="tonal"
      >
        Giọng kênh
      </VChip>
    </div>
  </AiWorkflowBaseNodeCard>
</template>
