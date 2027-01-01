<!--
  =====================================================================
  CHỨC NĂNG FILE: Dựng và kiểm tra biểu thức điều kiện.
  CÁC HÀM/METHOD TRONG FILE: conditionVarOptions; applyQuickCondition.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: props dữ liệu cấu hình và catalog.
  - OUTPUT: Form tiếng Việt; sự kiện patch / điều phối tương ứng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, shallowRef } from 'vue'

const props = defineProps({
  data: { type: Object, required: true },
  availableSlots: { type: Array, default: () => [] },
  availableStateKeys: { type: Array, default: () => [] },
})

const emit = defineEmits(['patch', 'validateExpression'])

defineOptions({ name: 'AiWorkflowConditionEditor' })

const condLeft = shallowRef('state.catalog_match_first.price')
const condOp = shallowRef('>')
const condRight = shallowRef('0')

const conditionVarOptions = computed(() => {
  const opts = ['message']
  for (const slot of props.availableSlots)
    opts.push(`slots.${slot.key}`)

  for (const stKey of props.availableStateKeys) {
    opts.push(`state.${stKey}.price`)
    opts.push(`state.${stKey}`)
  }

  if (opts.length === 1)
    opts.push('state.lookup_result.price', 'slots.qty')

  return opts
})

const conditionOperators = [
  { title: '> (Lớn hơn)', value: '>' },
  { title: '>= (Lớn hơn hoặc bằng)', value: '>=' },
  { title: '< (Nhỏ hơn)', value: '<' },
  { title: '<= (Nhỏ hơn hoặc bằng)', value: '<=' },
  { title: '== (Bằng)', value: '==' },
  { title: '!= (Khác)', value: '!=' },
  { title: 'Chứa từ khóa (str_contains)', value: 'str_contains' },
]

/** INPUT: các ô dựng điều kiện. OUTPUT: cập nhật cấu hình qua sự kiện; không sửa props. */
function applyQuickCondition() {
  const left = String(condLeft.value || '').trim() || 'slots.qty'
  const op = condOp.value
  const rightRaw = String(condRight.value || '').trim()

  if (op === 'str_contains') {
    const cleanText = rightRaw.replace(/^["']|["']$/g, '')

    emit('patch', { expression: `str_contains(${left}, ${JSON.stringify(cleanText)})` })

    return
  }

  const formattedRight = /^-?\d+(?:\.\d+)?$/.test(rightRaw) || rightRaw === 'true' || rightRaw === 'false'
    ? rightRaw
    : JSON.stringify(rightRaw.replace(/^["']|["']$/g, ''))

  const safeLeft = ['>', '>=', '<', '<='].includes(op) ? `(${left} ?? 0)` : left
  const parts = left.split('.')
  const parentGuard = parts.length >= 3 ? `${parts.slice(0, 2).join('.')} != null and ` : ''

  emit('patch', { expression: `${parentGuard}${safeLeft} ${op} ${formattedRight}` })
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <div class="pa-3 border rounded-lg d-flex flex-column gap-2">
      <div class="text-caption font-weight-semibold text-high-emphasis">
        Trình dựng điều kiện nhanh
      </div>

      <AppAutocomplete
        v-model="condLeft"
        label="Biến kiểm tra"
        :items="conditionVarOptions"
        density="compact"
      />

      <VRow dense>
        <VCol cols="6">
          <AppSelect
            v-model="condOp"
            label="Toán tử"
            :items="conditionOperators"
            item-title="title"
            item-value="value"
            density="compact"
          />
        </VCol>
        <VCol cols="6">
          <AppTextField
            v-model="condRight"
            label="Giá trị so sánh"
            placeholder="0, 500..."
            density="compact"
          />
        </VCol>
      </VRow>

      <VBtn
        size="small"
        variant="tonal"
        color="primary"
        @click="applyQuickCondition"
      >
        Điền vào biểu thức
      </VBtn>
    </div>

    <AppTextarea
      :model-value="props.data?.expression || ''"
      label="Biểu thức điều kiện an toàn (Symfony Expression) *"
      placeholder="(state.catalog_match.price ?? 0) > 0"
      rows="3"
      auto-grow
      density="compact"
      @update:model-value="val => emit('patch', { expression: val })"
    />

    <div class="d-flex align-center justify-space-between">
      <span class="text-caption text-medium-emphasis">
        Biến gốc: <code>slots</code>, <code>state</code>, <code>contact</code>, <code>message</code>
      </span>
      <VBtn
        size="x-small"
        variant="tonal"
        color="info"
        prepend-icon="tabler-shield-check"
        @click="emit('validateExpression')"
      >
        Kiểm tra cú pháp
      </VBtn>
    </div>
  </div>
</template>
