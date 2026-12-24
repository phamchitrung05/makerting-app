<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn mẫu khởi tạo nhanh quy trình (`AiWorkflowTemplatePickerDialog`).
  =====================================================================
  Cho phép tạo quy trình mới chỉ trong 2 cú click từ 3 mẫu chuẩn Malibu Print:
  1. Tư vấn & Báo giá Tem Nhãn / Decal
  2. Tư vấn Ly Nhựa & Dịch vụ In Ly
  3. Quy trình Trống (Blank Canvas)
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { firstErrorMessage } from '@/utils/api'
import { AI_WORKFLOW_TEMPLATES, findWorkflowTemplate } from '../../data/aiWorkflowStaticData'
import { useAiWorkflowStore } from '../../stores/aiWorkflow'
import {
  AI_WORKFLOW_MODULE_SCOPES,
  AI_WORKFLOW_TRIGGERS,
  slugifyWorkflowCode,
  summarizeWorkflowGraph,
} from '../../utils/aiWorkflowMeta'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  initialTemplateKey: { type: String, default: 'sticker_decal_quote' },
})

const emit = defineEmits(['update:modelValue', 'created'])

defineOptions({ name: 'AiWorkflowTemplatePickerDialog' })

const store = useAiWorkflowStore()

const selectedKey = shallowRef('sticker_decal_quote')
const nameTouched = shallowRef(false)
const codeTouched = shallowRef(false)
const errorMessage = shallowRef('')

const form = ref({
  name: '',
  code: '',
  module_scope: 'omni_inbox',
  trigger_type: 'inbox_message',
  description: '',
})

const selectedTemplate = computed(() => findWorkflowTemplate(selectedKey.value))

const triggerOptions = computed(() => {
  if (store.catalog.triggers.length > 0) {
    return store.catalog.triggers.map(item => ({
      value: item.type,
      label: item.label || item.type,
    }))
  }

  return AI_WORKFLOW_TRIGGERS.map(item => ({
    value: item.value,
    label: item.label,
  }))
})

const canSubmit = computed(() => !store.saving && String(form.value.name || '').trim().length > 0)

function applyTemplate(templateKey) {
  const tpl = findWorkflowTemplate(templateKey)

  selectedKey.value = tpl.key
  nameTouched.value = false
  codeTouched.value = false
  errorMessage.value = ''

  const defaultName = tpl.defaultName || 'Quy trình tự động mới'

  form.value = {
    name: defaultName,
    code: tpl.defaultCode || slugifyWorkflowCode(defaultName),
    module_scope: tpl.module_scope || 'omni_inbox',
    trigger_type: tpl.trigger_type || 'inbox_message',
    description: tpl.description || '',
  }
}

watch(
  () => props.modelValue,
  isOpen => {
    if (isOpen)
      applyTemplate(props.initialTemplateKey || 'sticker_decal_quote')
  },
  { immediate: true },
)

function onNameInput(val) {
  const nextName = String(val ?? '')

  nameTouched.value = true
  form.value.name = nextName

  if (!codeTouched.value)
    form.value.code = slugifyWorkflowCode(nextName)
}

function onCodeInput(val) {
  codeTouched.value = true
  form.value.code = slugifyWorkflowCode(val)
}

function requestClose() {
  if (!store.saving)
    emit('update:modelValue', false)
}

async function handleCreate() {
  if (!canSubmit.value)
    return

  errorMessage.value = ''

  const tpl = selectedTemplate.value
  const graphClone = JSON.parse(JSON.stringify(tpl.graph_json || { nodes: [], edges: [] }))

  if (Array.isArray(graphClone.nodes)) {
    const trigNode = graphClone.nodes.find(n => n?.type === 'trigger')
    if (trigNode && trigNode.data)
      trigNode.data.trigger_type = form.value.trigger_type
  }

  try {
    const created = await store.createWorkflow({
      name: form.value.name.trim(),
      code: form.value.code.trim() || undefined,
      description: form.value.description.trim() || null,
      module_scope: form.value.module_scope,
      trigger_type: form.value.trigger_type,
      graph_json: graphClone,
      variables_schema_json: tpl.variables_schema_json || [],
      settings_json: tpl.settings_json || null,
      is_active: true,
    })

    emit('update:modelValue', false)
    emit('created', created)
  } catch (error) {
    errorMessage.value = firstErrorMessage(error)
  }
}
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="920"
    :persistent="store.saving"
    @update:model-value="val => { if (!store.saving) emit('update:modelValue', val) }"
  >
    <AppDialogLayout
      title="Khởi tạo Quy trình Workflow mới"
      subtitle="Chọn mẫu dựng sẵn chuẩn Malibu Print hoặc bảng vẽ trống để bắt đầu trong 2 cú click"
      :close-disabled="store.saving"
      @close="requestClose"
    >
      <VCardText class="pa-6">
        <VAlert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          class="mb-4"
        >
          {{ errorMessage }}
        </VAlert>

        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-3">
          1. Chọn mẫu quy trình khởi tạo
        </div>

        <VRow class="mb-5">
          <VCol
            v-for="tpl in AI_WORKFLOW_TEMPLATES"
            :key="tpl.key"
            cols="12"
            md="4"
          >
            <VCard
              variant="outlined"
              class="workflow-tpl-card h-100 cursor-pointer"
              :class="{ 'workflow-tpl-card--active': selectedKey === tpl.key }"
              @click="applyTemplate(tpl.key)"
            >
              <VCardText class="d-flex flex-column justify-space-between h-100 pa-4">
                <div>
                  <div class="d-flex align-center justify-space-between gap-2 mb-3">
                    <VAvatar
                      :color="tpl.badgeColor"
                      variant="tonal"
                      size="38"
                      rounded="lg"
                    >
                      <VIcon
                        :icon="tpl.icon"
                        size="20"
                      />
                    </VAvatar>

                    <VChip
                      size="x-small"
                      :color="tpl.badgeColor"
                      variant="tonal"
                    >
                      {{ tpl.badge }}
                    </VChip>
                  </div>

                  <div class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-1">
                    {{ tpl.title }}
                  </div>

                  <p class="text-caption text-medium-emphasis mb-3">
                    {{ tpl.description }}
                  </p>

                  <div class="d-flex flex-column gap-1 mb-3">
                    <div
                      v-for="(point, idx) in tpl.highlights"
                      :key="idx"
                      class="d-flex align-start gap-1 text-caption text-high-emphasis"
                    >
                      <VIcon
                        icon="tabler-circle-check"
                        color="success"
                        size="14"
                        class="mt-1 flex-shrink-0"
                      />
                      <span>{{ point }}</span>
                    </div>
                  </div>
                </div>

                <div class="d-flex align-center justify-space-between pt-2 border-t text-caption text-medium-emphasis">
                  <span>{{ summarizeWorkflowGraph(tpl.graph_json).nodesCount }} bước xử lý</span>
                  <span>{{ summarizeWorkflowGraph(tpl.graph_json).edgesCount }} nhánh nối</span>
                </div>
              </VCardText>
            </VCard>
          </VCol>
        </VRow>

        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-3">
          2. Thông tin định danh quy trình
        </div>

        <VRow>
          <VCol
            cols="12"
            md="7"
          >
            <AppTextField
              :model-value="form.name"
              label="Tên quy trình *"
              placeholder="Ví dụ: Quy trình Tư vấn & Báo giá Tem Nhãn"
              density="compact"
              @update:model-value="onNameInput"
            />
          </VCol>

          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              :model-value="form.code"
              label="Mã định danh (tự sinh nếu để trống)"
              placeholder="sales_sticker_decal_quote"
              density="compact"
              @update:model-value="onCodeInput"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="form.module_scope"
              label="Phạm vi áp dụng"
              :items="AI_WORKFLOW_MODULE_SCOPES"
              item-title="label"
              item-value="value"
              density="compact"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="form.trigger_type"
              label="Nguồn kích hoạt (Trigger)"
              :items="triggerOptions"
              item-title="label"
              item-value="value"
              density="compact"
            />
          </VCol>

          <VCol cols="12">
            <AppTextarea
              v-model="form.description"
              label="Mô tả ngắn"
              placeholder="Ghi chú mục tiêu và phạm vi xử lý của quy trình..."
              rows="2"
              auto-grow
              density="compact"
            />
          </VCol>
        </VRow>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="store.saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-rocket"
            :loading="store.saving"
            :disabled="!canSubmit"
            @click="handleCreate"
          >
            Tạo & Mở Canvas
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.workflow-tpl-card {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
}

.workflow-tpl-card:hover {
  border-color: rgba(var(--v-theme-primary), 0.5);
  transform: translateY(-2px);
}

.workflow-tpl-card--active {
  background-color: rgba(var(--v-theme-primary), 0.04);
  border-color: rgb(var(--v-theme-primary)) !important;
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
}
</style>
