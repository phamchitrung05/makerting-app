<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận & nhập trường phụ cho Bulk Action (`CoreBulkConfirmDialog`).
  =====================================================================
  Dùng chuẩn khung 3 vùng `AppDialogLayout`:
  - Header: tiêu đề thao tác & số bản ghi đang chọn.
  - Body  : thông điệp cảnh báo + render field động từ `action.fields` (`select`, `text`, `number`, `boolean`).
  - Footer: nút Hủy và nút Xác nhận (disabled khi thiếu trường bắt buộc hoặc đang gửi).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  action: { type: Object, default: null },
  selectedCount: { type: Number, default: 0 },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'confirm'])

defineOptions({ name: 'CoreBulkConfirmDialog' })

const formValues = ref({})

const fieldSchemas = computed(() => (Array.isArray(props.action?.fields) ? props.action.fields : []))

const dialogTitle = computed(() => props.action?.confirm?.title || props.action?.label || 'Xác nhận thao tác hàng loạt')

const dialogSubtitle = computed(() => `Đang chọn ${props.selectedCount} bản ghi`)

const dialogMessage = computed(() => props.action?.confirm?.message || `Áp dụng thao tác "${props.action?.label || ''}" cho ${props.selectedCount} bản ghi đã chọn?`)

const confirmText = computed(() => props.action?.confirm?.confirm_text || 'Xác nhận')

const confirmColor = computed(() => props.action?.color || 'primary')

const canSubmit = computed(() => {
  if (props.loading || props.selectedCount <= 0)
    return false

  return fieldSchemas.value.every(field => {
    if (!field.required)
      return true

    const value = formValues.value?.[field.key]
    if (field.type === 'boolean')
      return typeof value === 'boolean'

    return value !== null && value !== undefined && value !== ''
  })
})

function buildInitialValues(fields) {
  const next = {}
  for (const field of fields) {
    if (Object.prototype.hasOwnProperty.call(field, 'default'))
      next[field.key] = field.default
    else if (field.type === 'boolean')
      next[field.key] = false
    else
      next[field.key] = null
  }

  return next
}

watch(
  () => [props.modelValue, props.action],
  ([isOpen]) => {
    if (isOpen)
      formValues.value = buildInitialValues(fieldSchemas.value)
  },
  { immediate: true },
)

function requestClose() {
  if (!props.loading)
    emit('update:modelValue', false)
}

function handleConfirm() {
  if (!canSubmit.value)
    return

  emit('confirm', { ...formValues.value })
}
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="500"
    :persistent="props.loading"
    @update:model-value="val => { if (!props.loading) emit('update:modelValue', val) }"
  >
    <AppDialogLayout
      :title="dialogTitle"
      :subtitle="dialogSubtitle"
      :close-disabled="props.loading"
      @close="requestClose"
    >
      <VCardText class="d-flex flex-column gap-4 pa-6">
        <p class="text-body-1 text-medium-emphasis mb-0">
          {{ dialogMessage }}
        </p>

        <div
          v-if="fieldSchemas.length"
          class="d-flex flex-column gap-3"
        >
          <template
            v-for="field in fieldSchemas"
            :key="field.key"
          >
            <AppSelect
              v-if="field.type === 'select'"
              v-model="formValues[field.key]"
              :label="field.label"
              :placeholder="field.placeholder || 'Chọn giá trị'"
              :items="field.options || []"
              item-title="title"
              item-value="value"
              :required="Boolean(field.required)"
              :clearable="!field.required"
              density="compact"
              hide-details="auto"
            />

            <VSwitch
              v-else-if="field.type === 'boolean'"
              v-model="formValues[field.key]"
              :label="field.label"
              :color="confirmColor"
              density="compact"
              hide-details
            />

            <AppTextField
              v-else
              v-model="formValues[field.key]"
              :label="field.label"
              :type="field.type === 'number' ? 'number' : 'text'"
              :placeholder="field.placeholder || ''"
              :required="Boolean(field.required)"
              density="compact"
              hide-details="auto"
            />
          </template>
        </div>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="props.loading"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            :color="confirmColor"
            :loading="props.loading"
            :disabled="!canSubmit"
            @click="handleConfirm"
          >
            {{ confirmText }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
