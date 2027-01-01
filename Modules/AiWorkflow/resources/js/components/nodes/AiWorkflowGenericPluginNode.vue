<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ dự phòng đồng bộ cho Plugin Node từ catalog.
  CÁC HÀM/METHOD TRONG FILE: summaryFields: tối đa hai trường ngoài label.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: id, type, data, selected của VueFlow.
  - OUTPUT: thẻ và cổng nối lấy metadata từ catalog, không thay đổi dữ liệu.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import AiWorkflowBaseNodeCard from './AiWorkflowBaseNodeCard.vue'

const props = defineProps({
  id: { type: String, required: true },
  type: { type: String, required: true },
  data: { type: Object, default: () => ({}) },
  selected: { type: Boolean, default: false },
})

defineOptions({ name: 'AiWorkflowGenericPluginNode' })

const summaryFields = computed(() => Object.entries(props.data)
  .filter(([key]) => key !== 'label').slice(0, 2)
  .map(([key, value]) => ({ key, text: typeof value === 'object' ? JSON.stringify(value) : String(value ?? '') })))
</script>

<template>
  <AiWorkflowBaseNodeCard
    :node-id="props.id"
    :node-type="props.type"
    :data="props.data"
    :selected="props.selected"
  >
    <div
      v-for="field in summaryFields"
      :key="field.key"
      class="text-caption text-medium-emphasis text-truncate"
      :title="`${field.key}: ${field.text}`"
    >
      {{ field.key }}: {{ field.text }}
    </div>
    <span
      v-if="!summaryFields.length"
      class="text-caption text-medium-emphasis"
    >Chọn khối để cấu hình</span>
  </AiWorkflowBaseNodeCard>
</template>
