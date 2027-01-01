<!--
  =====================================================================
  CHỨC NĂNG FILE: Form Tool PHP/AI theo schema, giữ nháp và tham số bản cũ.
  CÁC HÀM/METHOD TRONG FILE: toolItems, selectedTool, workflowFields, extraKeys;
  selectTool, patchArguments, appendToken, removeArgument, addArgument;
  watcher nodeId: xóa nháp và focus khi chuyển node.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: nodeId, toolKind, data, tools, variableHints.
  - OUTPUT: patch cấu hình Tool; bộ nhớ nháp chỉ sống trong phiên mở editor.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, watch } from 'vue'
import { slugifyWorkflowCode } from '../../utils/aiWorkflowMeta'
import { aiWorkflowFieldDefaults, formatAiWorkflowField, parseAiWorkflowField } from '../../utils/aiWorkflowSchemaFields'
import AiWorkflowDynamicSchemaFields from './AiWorkflowDynamicSchemaFields.vue'

const props = defineProps({
  nodeId: { type: String, required: true },
  toolKind: { type: String, required: true },
  data: { type: Object, required: true },
  tools: { type: Array, default: () => [] },
  variableHints: { type: Array, default: () => [] },
})

const emit = defineEmits(['patch'])

defineOptions({ name: 'AiWorkflowToolFieldsEditor' })

const draftArgumentsByTool = ref({})
const focusedFieldKey = shallowRef('')
const customKey = shallowRef('')
const customKeyError = shallowRef('')
const selectedTool = computed(() => props.tools.find(tool => tool.key === props.data.tool_key))
const workflowFields = computed(() => Array.isArray(selectedTool.value?.workflow_fields) ? selectedTool.value.workflow_fields : [])
const argumentsData = computed(() => props.data.arguments || {})
const extraKeys = computed(() => Object.keys(argumentsData.value).filter(key => !workflowFields.value.some(field => field.key === key)))

const toolItems = computed(() => {
  const filtered = props.tools
    .filter(tool => tool.is_workflow_callable === true && tool.workflow_kind === props.toolKind)
    .map(tool => ({ ...tool }))
    .sort((a, b) => (a.workflow_category || '').localeCompare(b.workflow_category || '', 'vi') || (a.label || a.key).localeCompare(b.label || b.key, 'vi'))

  const key = props.data.tool_key
  if (key && !filtered.some(tool => tool.key === key)) {
    filtered.push({ ...selectedTool.value, key, label: `${selectedTool.value?.label || key} (Tương thích bản cũ)` })
  }

  return filtered
})

const idempotencyOptions = [
  { value: 'none', label: 'Không khóa (chạy mỗi lượt)' },
  { value: 'per_run', label: 'Một lần trong phiên chạy' },
  { value: 'per_brief_version', label: 'Một lần theo phiên bản thông số' },
]

watch(() => props.nodeId, () => {
  draftArgumentsByTool.value = {}
  focusedFieldKey.value = ''
  customKey.value = ''
  customKeyError.value = ''
})

/** INPUT: mã Tool mới. OUTPUT: lưu nháp cũ, khôi phục nháp/defaults và phát patch. */
function selectTool(value) {
  const key = value || ''
  const oldKey = props.data.tool_key || ''
  if (key === oldKey)
    return

  draftArgumentsByTool.value[oldKey] = JSON.parse(JSON.stringify(argumentsData.value))

  const fields = props.tools.find(tool => tool.key === key)?.workflow_fields

  const nextArgs = Object.hasOwn(draftArgumentsByTool.value, key)
    ? JSON.parse(JSON.stringify(draftArgumentsByTool.value[key]))
    : aiWorkflowFieldDefaults(Array.isArray(fields) ? fields : [])

  focusedFieldKey.value = ''
  customKey.value = ''
  customKeyError.value = ''
  emit('patch', { tool_key: key, arguments: nextArgs })
}

/** INPUT: các tham số thay đổi. OUTPUT: patch hợp nhất, giữ nguyên khóa ngoài schema. */
function patchArguments(patch) {
  emit('patch', { arguments: { ...argumentsData.value, ...patch } })
}

/** INPUT: token. OUTPUT: nối token vào ô đang focus hoặc ô văn bản đầu tiên. */
function appendToken(token) {
  const key = focusedFieldKey.value || workflowFields.value.find(field => !['select', 'boolean'].includes(field.type))?.key || extraKeys.value[0]
  if (!key)
    return

  const field = workflowFields.value.find(item => item.key === key) || { type: 'text' }
  const current = String(formatAiWorkflowField(field, argumentsData.value[key] ?? field.default))
  const value = `${current}${current && !current.endsWith(' ') ? ' ' : ''}${token}`

  patchArguments({ [key]: parseAiWorkflowField(field, value) })
}

/** INPUT: khóa bổ sung. OUTPUT: patch bỏ đúng khóa, xóa focus nếu ô đã bị xóa. */
function removeArgument(key) {
  const next = { ...argumentsData.value }

  delete next[key]
  if (focusedFieldKey.value === key)
    focusedFieldKey.value = ''
  emit('patch', { arguments: next })
}

/** INPUT: tên tham số mới. OUTPUT: thêm khóa trống; báo lỗi khi trống/trùng schema. */
function addArgument() {
  const key = customKey.value.trim()
  if (!key || Object.hasOwn(argumentsData.value, key) || workflowFields.value.some(field => field.key === key)) {
    customKeyError.value = 'Tên tham số không được trống hoặc trùng với trường đã có.'

    return
  }
  patchArguments({ [key]: '' })
  customKey.value = ''
  customKeyError.value = ''
  focusedFieldKey.value = key
}
</script>

<template>
  <div class="d-flex flex-column gap-3">
    <AppAutocomplete
      :model-value="props.data.tool_key || ''"
      :label="props.toolKind === 'ai' ? 'Công cụ AI *' : 'Công cụ PHP *'"
      :items="toolItems"
      item-title="label"
      item-value="key"
      density="compact"
      @update:model-value="selectTool"
    >
      <template #item="{ props: itemProps, item }">
        <VListItem
          v-bind="itemProps"
          :subtitle="item.raw.workflow_category || 'Công cụ khác'"
        />
      </template>
    </AppAutocomplete>
    <AiWorkflowDynamicSchemaFields
      :schema="workflowFields"
      :data="argumentsData"
      @patch="patchArguments"
      @focus-field="focusedFieldKey = $event"
    />
    <div class="d-flex flex-wrap gap-1">
      <VChip
        v-for="token in props.variableHints"
        :key="token"
        size="x-small"
        color="primary"
        variant="tonal"
        @mousedown.prevent
        @click="appendToken(token)"
      >
        {{ token }}
      </VChip>
    </div>
    <VExpansionPanels v-if="extraKeys.length || (props.data.tool_key && !workflowFields.length)">
      <VExpansionPanel title="Tham số bổ sung (tương thích bản cũ)">
        <VExpansionPanelText>
          <div class="d-flex flex-column gap-3">
            <div
              v-for="key in extraKeys"
              :key="key"
              class="d-flex align-center gap-2"
            >
              <AppTextarea
                :model-value="formatAiWorkflowField({ type: 'json' }, argumentsData[key])"
                :label="key"
                rows="2"
                auto-grow
                density="compact"
                @focus="focusedFieldKey = key"
                @update:model-value="value => patchArguments({ [key]: parseAiWorkflowField({ type: 'json' }, value) })"
              />
              <VBtn
                icon="tabler-trash"
                :title="`Xóa tham số ${key}`"
                size="x-small"
                variant="text"
                color="error"
                @click="removeArgument(key)"
              />
            </div>
            <AppTextField
              v-model="customKey"
              label="Tên tham số bổ sung"
              :error-messages="customKeyError"
              density="compact"
              @keydown.enter.prevent="addArgument"
            />
            <VBtn
              size="small"
              variant="tonal"
              prepend-icon="tabler-plus"
              @click="addArgument"
            >
              Thêm tham số
            </VBtn>
          </div>
        </VExpansionPanelText>
      </VExpansionPanel>
    </VExpansionPanels>
    <AppTextField
      :model-value="props.data.output_key || ''"
      label="Tên biến lưu kết quả vào state *"
      density="compact"
      @update:model-value="value => emit('patch', { output_key: slugifyWorkflowCode(value) })"
    />
    <VSwitch
      :model-value="Boolean(props.data.extract_first_item)"
      label="Tách phần tử đầu tiên vào biến có hậu tố _first"
      color="primary"
      density="compact"
      hide-details
      @update:model-value="value => emit('patch', { extract_first_item: Boolean(value) })"
    />
    <AppSelect
      :model-value="props.data.idempotency_mode || 'none'"
      label="Chống chạy trùng ghi dữ liệu"
      :items="idempotencyOptions"
      item-title="label"
      item-value="value"
      density="compact"
      @update:model-value="value => emit('patch', { idempotency_mode: value || 'none' })"
    />
    <VSwitch
      :model-value="Boolean(props.data.queue_attachments_for_channel)"
      label="Bàn giao ảnh và tệp cho Agent kênh"
      color="primary"
      density="compact"
      hide-details
      @update:model-value="value => emit('patch', { queue_attachments_for_channel: Boolean(value) })"
    />
  </div>
</template>
