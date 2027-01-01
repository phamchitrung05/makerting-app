<!--
  =====================================================================
  CHỨC NĂNG FILE: Dựng form từ schema cho Plugin Node và tham số Tool.
  CÁC HÀM/METHOD TRONG FILE: fields; fieldValue, updateField.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: schema và data; giữ số hoặc biến nội suy trong cùng ô văn bản.
  - OUTPUT: patch giá trị và focusField cho trường hỗ trợ chèn biến.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { aiWorkflowFieldOptions, formatAiWorkflowField, parseAiWorkflowField } from '../../utils/aiWorkflowSchemaFields'

const props = defineProps({
  schema: { type: Array, default: () => [] },
  data: { type: Object, required: true },
})

const emit = defineEmits(['patch', 'focusField'])

defineOptions({ name: 'AiWorkflowDynamicSchemaFields' })

const fields = computed(() => props.schema.filter(field => field?.key))

/** INPUT: schema trường. OUTPUT: giá trị hiển thị, dùng default khi chưa khai báo. */
function fieldValue(field) {
  const value = Object.hasOwn(props.data, field.key) ? props.data[field.key] : field.default

  return ['boolean', 'select'].includes(field.type) ? value : formatAiWorkflowField(field, value)
}

/** INPUT: schema và nội dung nhập. OUTPUT: phát patch đã chuyển kiểu; không sửa props. */
function updateField(field, value) {
  emit('patch', { [field.key]: parseAiWorkflowField(field, value) })
}
</script>

<template>
  <div class="d-flex flex-column gap-3">
    <template
      v-for="field in fields"
      :key="field.key"
    >
      <AppSelect
        v-if="field.type === 'select'"
        :model-value="fieldValue(field)"
        :label="`${field.label || field.key}${field.required ? ' *' : ''}`"
        :items="aiWorkflowFieldOptions(field)"
        item-title="label"
        item-value="value"
        :clearable="!field.required"
        :placeholder="field.placeholder"
        :hint="field.description"
        density="compact"
        @update:model-value="value => updateField(field, value)"
      />
      <VSwitch
        v-else-if="field.type === 'boolean'"
        :model-value="Boolean(fieldValue(field))"
        :label="`${field.label || field.key}${field.required ? ' *' : ''}`"
        :hint="field.description"
        color="primary"
        density="compact"
        @update:model-value="value => updateField(field, value)"
      />
      <AppTextarea
        v-else-if="['textarea', 'json', 'expression'].includes(field.type)"
        :model-value="fieldValue(field)"
        :label="`${field.label || field.key}${field.required ? ' *' : ''}`"
        :placeholder="field.placeholder"
        :hint="field.description"
        rows="2"
        auto-grow
        density="compact"
        @focus="emit('focusField', field.key)"
        @update:model-value="value => updateField(field, value)"
      />
      <AppTextField
        v-else
        :model-value="fieldValue(field)"
        :label="`${field.label || field.key}${field.required ? ' *' : ''}`"
        :placeholder="field.placeholder"
        :hint="field.description"
        density="compact"
        @focus="emit('focusField', field.key)"
        @update:model-value="value => updateField(field, value)"
      />
    </template>
  </div>
</template>
