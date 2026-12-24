<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Kho mẫu & Khởi tạo Quy trình mới (`AiWorkflowCreateView`).
  =====================================================================
  Cho phép xem trực quan cấu trúc các bước trong 3 mẫu chuẩn Malibu Print
  và khởi tạo nhanh để chuyển thẳng sang bảng vẽ Canvas.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { AI_WORKFLOW_TEMPLATES, findWorkflowTemplate } from '../data/aiWorkflowStaticData'
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import {
  AI_WORKFLOW_EXECUTION_MODE_META,
  AI_WORKFLOW_MODULE_SCOPES,
  AI_WORKFLOW_TRIGGERS,
  getWorkflowNodeMeta,
  slugifyWorkflowCode,
  summarizeWorkflowGraph,
} from '../utils/aiWorkflowMeta'

defineOptions({ name: 'AiWorkflowCreateView' })

const router = useRouter()
const snackbar = useSnackbar()
const store = useAiWorkflowStore()

const selectedKey = shallowRef('sticker_decal_quote')
const codeTouched = shallowRef(false)

const form = ref({
  name: '',
  code: '',
  module_scope: 'omni_inbox',
  trigger_type: 'inbox_message',
  description: '',
})

const selectedTemplate = computed(() => findWorkflowTemplate(selectedKey.value))

const previewNodes = computed(() => {
  const nodes = selectedTemplate.value?.graph_json?.nodes

  return Array.isArray(nodes) ? nodes : []
})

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

function selectTemplate(templateKey) {
  const tpl = findWorkflowTemplate(templateKey)
  const defaultName = tpl.defaultName || 'Quy trình tự động mới'

  selectedKey.value = tpl.key
  codeTouched.value = false
  form.value = {
    name: defaultName,
    code: tpl.defaultCode || slugifyWorkflowCode(defaultName),
    module_scope: tpl.module_scope || 'omni_inbox',
    trigger_type: tpl.trigger_type || 'inbox_message',
    description: tpl.description || '',
  }
}

function onNameInput(val) {
  const nextName = String(val ?? '')

  form.value.name = nextName
  if (!codeTouched.value)
    form.value.code = slugifyWorkflowCode(nextName)
}

function onCodeInput(val) {
  codeTouched.value = true
  form.value.code = slugifyWorkflowCode(val)
}

function goBackList() {
  router.push({ name: 'admin-ai-workflow-workflows' })
}

async function handleCreate() {
  if (!canSubmit.value)
    return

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

    snackbar.success(`Đã tạo quy trình "${created.name}".`)
    router.push({ name: 'admin-ai-workflow-workflows-id-canvas', params: { id: created.id } })
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

selectTemplate('sticker_decal_quote')

onMounted(() => {
  store.fetchCatalog().catch(() => null)
})
</script>

<template>
  <div>
    <div class="d-flex flex-wrap justify-space-between align-center gap-4 mb-6">
      <div>
        <h4 class="text-h4 font-weight-medium mb-1">
          Kho Mẫu & Khởi tạo Quy trình Workflow
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Chọn một mẫu thực chiến cho Malibu Print hoặc tạo bảng vẽ trống
        </div>
      </div>

      <VBtn
        variant="tonal"
        color="secondary"
        prepend-icon="tabler-arrow-left"
        @click="goBackList"
      >
        Quay lại danh sách
      </VBtn>
    </div>

    <VRow class="mb-6">
      <VCol
        v-for="tpl in AI_WORKFLOW_TEMPLATES"
        :key="tpl.key"
        cols="12"
        md="4"
      >
        <VCard
          class="create-tpl-card h-100 cursor-pointer"
          :class="{ 'create-tpl-card--active': selectedKey === tpl.key }"
          @click="selectTemplate(tpl.key)"
        >
          <VCardText class="d-flex flex-column justify-space-between h-100 pa-5">
            <div>
              <div class="d-flex align-center justify-space-between gap-2 mb-3">
                <VAvatar
                  :color="tpl.badgeColor"
                  variant="tonal"
                  size="42"
                  rounded="lg"
                >
                  <VIcon
                    :icon="tpl.icon"
                    size="22"
                  />
                </VAvatar>

                <VChip
                  size="small"
                  :color="tpl.badgeColor"
                  variant="tonal"
                >
                  {{ tpl.badge }}
                </VChip>
              </div>

              <h6 class="text-h6 font-weight-semibold mb-2">
                {{ tpl.title }}
              </h6>

              <p class="text-body-2 text-medium-emphasis mb-4">
                {{ tpl.description }}
              </p>

              <div class="d-flex flex-column gap-2 mb-4">
                <div
                  v-for="(point, idx) in tpl.highlights"
                  :key="idx"
                  class="d-flex align-start gap-2 text-body-2 text-high-emphasis"
                >
                  <VIcon
                    icon="tabler-circle-check"
                    color="success"
                    size="17"
                    class="mt-1 flex-shrink-0"
                  />
                  <span>{{ point }}</span>
                </div>
              </div>
            </div>

            <div class="d-flex align-center justify-space-between pt-3 border-t text-caption text-medium-emphasis">
              <span>{{ summarizeWorkflowGraph(tpl.graph_json).nodesCount }} node</span>
              <span>{{ summarizeWorkflowGraph(tpl.graph_json).edgesCount }} nhánh nối</span>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <VRow>
      <VCol
        cols="12"
        md="7"
      >
        <VCard title="Thông tin Quy trình mới">
          <VCardText class="d-flex flex-column gap-4">
            <VRow>
              <VCol
                cols="12"
                md="7"
              >
                <AppTextField
                  :model-value="form.name"
                  label="Tên quy trình *"
                  placeholder="Nhập tên quy trình..."
                  @update:model-value="onNameInput"
                />
              </VCol>

              <VCol
                cols="12"
                md="5"
              >
                <AppTextField
                  :model-value="form.code"
                  label="Mã định danh (code)"
                  placeholder="sales_sticker_decal_quote"
                  @update:model-value="onCodeInput"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppSelect
                  v-model="form.module_scope"
                  label="Phạm vi Module"
                  :items="AI_WORKFLOW_MODULE_SCOPES"
                  item-title="label"
                  item-value="value"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppSelect
                  v-model="form.trigger_type"
                  label="Nguồn kích hoạt"
                  :items="triggerOptions"
                  item-title="label"
                  item-value="value"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="form.description"
                  label="Mô tả mục tiêu quy trình"
                  rows="3"
                  auto-grow
                />
              </VCol>
            </VRow>

            <div class="d-flex justify-end gap-3">
              <VBtn
                variant="tonal"
                color="secondary"
                :disabled="store.saving"
                @click="goBackList"
              >
                Hủy
              </VBtn>
              <VBtn
                color="primary"
                prepend-icon="tabler-rocket"
                :loading="store.saving"
                :disabled="!canSubmit"
                @click="handleCreate"
              >
                Tạo quy trình & Mở Canvas
              </VBtn>
            </div>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        md="5"
      >
        <VCard title="Xem trước các bước trong mẫu">
          <VCardText class="d-flex flex-column gap-3">
            <div
              v-for="(node, idx) in previewNodes"
              :key="node.id"
              class="d-flex align-center justify-space-between gap-2 pa-3 border rounded-lg"
            >
              <div class="d-flex align-center gap-3">
                <VAvatar
                  :color="getWorkflowNodeMeta(node.type).color"
                  variant="tonal"
                  size="34"
                  rounded="lg"
                >
                  <VIcon
                    :icon="getWorkflowNodeMeta(node.type).icon"
                    size="18"
                  />
                </VAvatar>

                <div>
                  <div class="text-body-2 font-weight-semibold text-high-emphasis">
                    {{ idx + 1 }}. {{ node.data?.label || getWorkflowNodeMeta(node.type).label }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ getWorkflowNodeMeta(node.type).label }}
                  </div>
                </div>
              </div>

              <VChip
                size="x-small"
                :color="AI_WORKFLOW_EXECUTION_MODE_META[getWorkflowNodeMeta(node.type).executionMode]?.color || 'info'"
                variant="tonal"
              >
                {{ AI_WORKFLOW_EXECUTION_MODE_META[getWorkflowNodeMeta(node.type).executionMode]?.label || 'PHP' }}
              </VChip>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>
  </div>
</template>

<style scoped>
.create-tpl-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
}

.create-tpl-card:hover {
  border-color: rgba(var(--v-theme-primary), 0.45);
  transform: translateY(-2px);
}

.create-tpl-card--active {
  border-color: rgb(var(--v-theme-primary));
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
}
</style>
