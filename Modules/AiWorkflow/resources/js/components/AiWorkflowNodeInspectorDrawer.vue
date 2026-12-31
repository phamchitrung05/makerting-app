<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trượt cấu hình chi tiết bên phải Bảng vẽ Canvas
  (`AiWorkflowNodeInspectorDrawer.vue`).
  =====================================================================
  Hỗ trợ 3 chế độ theo lựa chọn hiện tại trên `useAiWorkflowCanvasStore`:
  1. `node`: Cấu hình chuyên sâu cho cả 8 loại Node (`trigger`, `ai_router`,
  `collect_brief`, `tool_action`, `condition`, `agent_step`, `followup_wait`, `handoff_escalate`).
  2. `edge`: Đổi nhãn hiển thị trên sợi dây nối hoặc xóa dây nối.
  3. `settings`: Cài đặt tên quy trình, phạm vi, khung giờ yên tĩnh `22:00–08:00`, `max_steps_per_tick`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, watch } from 'vue'
import { AI_WORKFLOW_DEFAULT_SETTINGS } from '../data/aiWorkflowStaticData'
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import { useAiWorkflowCanvasStore } from '../stores/aiWorkflowCanvas'
import {
  AI_WORKFLOW_MODULE_SCOPES,
  AI_WORKFLOW_TRIGGERS,
  getWorkflowNodeMeta,
  slugifyWorkflowCode,
} from '../utils/aiWorkflowMeta'
import AiWorkflowAgentStepEditor from './inspector/AiWorkflowAgentStepEditor.vue'
import AiWorkflowCollectBriefEditor from './inspector/AiWorkflowCollectBriefEditor.vue'
import AiWorkflowScheduleTriggerEditor from './inspector/AiWorkflowScheduleTriggerEditor.vue'

const emit = defineEmits(['validateExpression'])

defineOptions({ name: 'AiWorkflowNodeInspectorDrawer' })

const store = useAiWorkflowStore()
const canvasStore = useAiWorkflowCanvasStore()

const isVisible = computed(() => Boolean(canvasStore.inspectorMode))
const activeNode = computed(() => canvasStore.selectedNode)
const activeEdge = computed(() => canvasStore.selectedEdge)

const nodeMeta = computed(() => getWorkflowNodeMeta(activeNode.value?.type))
const nodeErrors = computed(() => {
  if (!activeNode.value?.id)
    return []

  return canvasStore.errorsByNodeId[activeNode.value.id] || []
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

const variableHintTokens = computed(() => {
  const tokens = ['{{ message }}']
  for (const slot of canvasStore.declaredSlots)
    tokens.push(`{{ slots.${slot.key} }}`)

  for (const stKey of canvasStore.declaredStateKeys)
    tokens.push(`{{ state.${stKey} }}`)

  return tokens
})

// Quick builder cho Condition Node
const condLeft = shallowRef('state.catalog_match_first.price')
const condOp = shallowRef('>')
const condRight = shallowRef('0')

const conditionVarOptions = computed(() => {
  const opts = ['message']
  for (const slot of canvasStore.declaredSlots)
    opts.push(`slots.${slot.key}`)

  for (const stKey of canvasStore.declaredStateKeys) {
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

const triggerEntryModeOptions = [
  { title: 'Mọi tin nhắn mới (always)', value: 'always' },
  { title: 'Chỉ khi có tín hiệu mua / đặt hàng (buying_signal)', value: 'buying_signal' },
]

const toolIdempotencyOptions = [
  { title: 'Không khóa (chạy mỗi lượt)', value: 'none' },
  { title: '1 lần trong toàn phiên chạy (per_run)', value: 'per_run' },
  { title: '1 lần theo phiên bản Brief (per_brief_version)', value: 'per_brief_version' },
]

function updateTriggerBuyingKeywords(rawText) {
  const list = String(rawText || '')
    .split(/[,;\n]+/)
    .map(s => s.trim())
    .filter(Boolean)

  patchNodeData({ buying_keywords: list })
}

// Arguments editor cho Tool Action Node
const argRows = ref([])

watch(
  () => activeNode.value?.id,
  () => {
    if (activeNode.value?.type === 'tool_action') {
      const rawArgs = activeNode.value.data?.arguments
      if (rawArgs && typeof rawArgs === 'object' && !Array.isArray(rawArgs)) {
        argRows.value = Object.entries(rawArgs).map(([k, v]) => ({
          key: k,
          value: typeof v === 'string' ? v : JSON.stringify(v),
        }))
      } else {
        argRows.value = []
      }
    }
  },
  { immediate: true },
)

function patchNodeData(patch) {
  if (!activeNode.value?.id)
    return

  canvasStore.updateNodeData(activeNode.value.id, patch)
}

function syncToolArguments(rows) {
  argRows.value = rows

  const built = {}
  for (const row of rows) {
    const k = String(row.key || '').trim()
    if (!k)
      continue

    const rawVal = String(row.value ?? '').trim()
    if (
      (rawVal.startsWith('[') && rawVal.endsWith(']'))
      || (rawVal.startsWith('{') && rawVal.endsWith('}'))
      || rawVal === 'true'
      || rawVal === 'false'
      || (/^-?\d+(\.\d+)?$/.test(rawVal) && !rawVal.startsWith('0'))
    ) {
      try {
        built[k] = JSON.parse(rawVal)
        continue
      } catch {
        // Giữ nguyên chuỗi nếu không phải JSON hợp lệ.
      }
    }

    built[k] = row.value ?? ''
  }

  patchNodeData({ arguments: built })
}

function addToolArgRow() {
  syncToolArguments([...argRows.value, { key: '', value: '' }])
}

function updateToolArgRow(idx, field, val) {
  const next = argRows.value.map((r, i) => (i === idx ? { ...r, [field]: val } : { ...r }))

  syncToolArguments(next)
}

function removeToolArgRow(idx) {
  syncToolArguments(argRows.value.filter((_, i) => i !== idx))
}

function appendTokenToLastArg(token) {
  if (argRows.value.length === 0) {
    syncToolArguments([{ key: 'keyword', value: token }])

    return
  }

  const lastIdx = argRows.value.length - 1
  const current = String(argRows.value[lastIdx].value || '')
  const sep = current && !current.endsWith(' ') ? ' ' : ''

  updateToolArgRow(lastIdx, 'value', `${current}${sep}${token}`)
}

// Branches cho AI Router
const routerBranches = computed(() => {
  return Array.isArray(activeNode.value?.data?.branches) ? activeNode.value.data.branches : []
})

function addRouterBranch() {
  const idx = routerBranches.value.length + 1

  const next = [
    ...routerBranches.value.map(b => ({ ...b })),
    { key: `branch_${idx}`, label: `Nhánh ${idx}`, keywords: [] },
  ]

  patchNodeData({ branches: next })
}

function updateRouterBranch(idx, field, val) {
  const next = routerBranches.value.map((b, i) => {
    if (i !== idx)
      return { ...b }

    if (field === 'key')
      return { ...b, key: slugifyWorkflowCode(val) }

    if (field === 'keywords') {
      const list = String(val || '')
        .split(',')
        .map(s => s.trim())
        .filter(Boolean)

      return { ...b, keywords: list }
    }

    return { ...b, [field]: val }
  })

  patchNodeData({ branches: next })
}

function removeRouterBranch(idx) {
  patchNodeData({ branches: routerBranches.value.filter((_, i) => i !== idx) })
}

function applyQuickCondition() {
  const left = condLeft.value.trim() || 'slots.qty'
  const op = condOp.value
  const rightRaw = condRight.value.trim()

  if (op === 'str_contains') {
    const cleanText = rightRaw.replace(/^["']|["']$/g, '')

    patchNodeData({ expression: `str_contains(${left}, "${cleanText}")` })

    return
  }

  const formattedRight = /^-?\d+(\.\d+)?$/.test(rightRaw) || rightRaw === 'true' || rightRaw === 'false'
    ? rightRaw
    : `"${rightRaw.replace(/^["']|["']$/g, '')}"`

  const safeLeft = ['>', '>=', '<', '<='].includes(op) ? `(${left} ?? 0)` : left
  const parts = left.split('.')
  const parentGuard = parts.length >= 3 ? `${parts.slice(0, 2).join('.')} != null and ` : ''

  patchNodeData({ expression: `${parentGuard}${safeLeft} ${op} ${formattedRight}` })
}

// Settings toàn cục của Workflow
const wfSettings = computed(() => {
  const raw = canvasStore.workflow?.settings_json

  return {
    max_steps_per_tick: Number(raw?.max_steps_per_tick ?? AI_WORKFLOW_DEFAULT_SETTINGS.max_steps_per_tick),
    quiet_hours: {
      ...AI_WORKFLOW_DEFAULT_SETTINGS.quiet_hours,
      ...(raw?.quiet_hours || {}),
    },
  }
})

function patchWorkflowSettings(nextSettings) {
  canvasStore.updateWorkflowMeta({
    settings_json: nextSettings,
  })
}
</script>

<template>
  <aside
    v-if="isVisible"
    class="wf-inspector d-flex flex-column h-100"
  >
    <!-- 1. CHẾ ĐỘ CẤU HÌNH NODE -->
    <template v-if="canvasStore.inspectorMode === 'node' && activeNode">
      <div class="d-flex align-center justify-space-between gap-2 px-4 py-3 border-b">
        <div class="d-flex align-center gap-2 min-w-0">
          <VAvatar
            :color="nodeMeta.color"
            variant="tonal"
            size="32"
            rounded="lg"
          >
            <VIcon
              :icon="nodeMeta.icon"
              size="18"
            />
          </VAvatar>

          <div class="min-w-0">
            <div class="text-subtitle-2 font-weight-semibold text-high-emphasis text-truncate">
              {{ nodeMeta.label }}
            </div>
            <code class="text-caption text-medium-emphasis">{{ activeNode.id }}</code>
          </div>
        </div>

        <div class="d-flex align-center gap-1">
          <VBtn
            v-if="activeNode.type !== 'trigger'"
            icon="tabler-trash"
            variant="text"
            color="error"
            size="small"
            title="Xóa Node này"
            @click="canvasStore.removeNode(activeNode.id)"
          />
          <VBtn
            icon="tabler-x"
            variant="text"
            color="secondary"
            size="small"
            @click="canvasStore.closeInspector()"
          />
        </div>
      </div>

      <div class="wf-inspector__scroll flex-grow-1 pa-4 d-flex flex-column gap-4">
        <VAlert
          v-if="nodeErrors.length > 0"
          color="error"
          variant="tonal"
          density="compact"
        >
          <div
            v-for="(err, idx) in nodeErrors"
            :key="idx"
            class="text-caption"
          >
            • {{ err.message }}
          </div>
        </VAlert>

        <AppTextField
          :model-value="activeNode.data?.label || ''"
          label="Tiêu đề hiển thị trên thẻ Node"
          placeholder="Nhập tên bước dễ nhớ..."
          density="compact"
          @update:model-value="val => patchNodeData({ label: val })"
        />

        <VDivider />

        <!-- Node 1: Trigger -->
        <template v-if="activeNode.type === 'trigger'">
          <AppSelect
            :model-value="activeNode.data?.trigger_type || 'inbox_message'"
            label="Nguồn kích hoạt quy trình *"
            :items="triggerOptions"
            item-title="label"
            item-value="value"
            density="compact"
            @update:model-value="val => canvasStore.updateWorkflowMeta({ trigger_type: val })"
          />

          <template v-if="(activeNode.data?.trigger_type || 'inbox_message') === 'inbox_message'">
            <AppSelect
              :model-value="activeNode.data?.entry_mode || 'always'"
              label="Cổng lọc tín hiệu đầu vào (Entry Guard)"
              :items="triggerEntryModeOptions"
              item-title="title"
              item-value="value"
              density="compact"
              hint="Chọn Tín hiệu mua để câu chào xã giao ('Alo em') được Agent kênh tự trả lời tự do, chưa ép mở quy trình."
              persistent-hint
              @update:model-value="val => patchNodeData({ entry_mode: val || 'always' })"
            />

            <div
              v-if="activeNode.data?.entry_mode === 'buying_signal'"
              class="pa-3 border rounded-lg d-flex flex-column gap-3"
            >
              <AppTextField
                :model-value="Array.isArray(activeNode.data?.buying_keywords) ? activeNode.data.buying_keywords.join(', ') : ''"
                label="Từ khóa tín hiệu mở quy trình (tùy chọn)"
                placeholder="báo giá, in tem, decal, ly nhựa, thiết kế..."
                hint="Để trống = tự dùng bộ từ khóa bán hàng/in ấn mặc định (0 token)."
                persistent-hint
                density="compact"
                @update:model-value="updateTriggerBuyingKeywords"
              />

              <VSwitch
                :model-value="activeNode.data?.allow_attachment_entry !== false"
                label="Khách gửi ảnh mẫu tự động mở quy trình (0 token)"
                color="info"
                density="compact"
                hide-details
                @update:model-value="val => patchNodeData({ allow_attachment_entry: Boolean(val) })"
              />

              <VSwitch
                :model-value="Boolean(activeNode.data?.ai_entry_fallback)"
                label="Dùng AI phân loại nhẹ cho câu dài mơ hồ"
                color="primary"
                density="compact"
                hide-details
                @update:model-value="val => patchNodeData({ ai_entry_fallback: Boolean(val) })"
              />

              <AppTextarea
                v-if="activeNode.data?.ai_entry_fallback"
                :model-value="activeNode.data?.entry_instruction || ''"
                label="Hướng dẫn lọc tín hiệu bổ sung cho AI"
                rows="2"
                auto-grow
                density="compact"
                @update:model-value="val => patchNodeData({ entry_instruction: val })"
              />
            </div>
          </template>

          <AiWorkflowScheduleTriggerEditor
            v-if="activeNode.data?.trigger_type === 'schedule_cron'"
            :key="activeNode.id"
            :data="activeNode.data"
            :has-agent-step="canvasStore.nodes.some(node => node.type === 'agent_step')"
            @patch="patchNodeData"
          />

          <p
            v-else
            class="text-caption text-medium-emphasis mb-0"
          >
            Node Trigger tự nạp tin nhắn khách hàng vào <code>message</code>, thông tin liên hệ vào <code>contact</code> và khởi tạo bộ nhớ <code>slots</code>.
          </p>
        </template>

        <!-- Node 2: AI Router -->
        <template v-else-if="activeNode.type === 'ai_router'">
          <VSwitch
            :model-value="activeNode.data?.enable_keyword_fast_path !== false"
            label="Ưu tiên bắt từ khóa nhanh (PHP · 0 token)"
            color="info"
            density="compact"
            hide-details
            @update:model-value="val => patchNodeData({ enable_keyword_fast_path: Boolean(val) })"
          />

          <div class="d-flex align-center justify-space-between">
            <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
              Các nhánh ý định ({{ routerBranches.length }})
            </span>
            <VBtn
              size="x-small"
              color="primary"
              variant="tonal"
              prepend-icon="tabler-plus"
              @click="addRouterBranch"
            >
              Thêm nhánh
            </VBtn>
          </div>

          <div
            v-for="(branch, idx) in routerBranches"
            :key="idx"
            class="pa-3 border rounded-lg d-flex flex-column gap-2"
          >
            <div class="d-flex align-center justify-space-between">
              <code class="text-caption text-primary">{{ branch.key || '...' }}</code>
              <VBtn
                icon="tabler-trash"
                size="x-small"
                variant="text"
                color="error"
                @click="removeRouterBranch(idx)"
              />
            </div>

            <AppTextField
              :model-value="branch.key"
              label="Mã cổng ra (key) *"
              density="compact"
              @update:model-value="val => updateRouterBranch(idx, 'key', val)"
            />

            <AppTextField
              :model-value="branch.label"
              label="Tên hiển thị nhánh"
              density="compact"
              @update:model-value="val => updateRouterBranch(idx, 'label', val)"
            />

            <AppTextField
              :model-value="Array.isArray(branch.keywords) ? branch.keywords.join(', ') : ''"
              label="Từ khóa nhận diện nhanh (cách bằng dấu phẩy)"
              placeholder="tem, decal, nhãn dán"
              density="compact"
              @update:model-value="val => updateRouterBranch(idx, 'keywords', val)"
            />
          </div>

          <AppTextarea
            :model-value="activeNode.data?.instruction || ''"
            label="Hướng dẫn phân loại bổ sung cho AI"
            rows="2"
            auto-grow
            density="compact"
            @update:model-value="val => patchNodeData({ instruction: val })"
          />
        </template>

        <!-- Node 3: Collect Brief -->
        <AiWorkflowCollectBriefEditor
          v-else-if="activeNode.type === 'collect_brief'"
          :data="activeNode.data || {}"
          :writing-profiles="store.catalog.writing_profiles"
          @patch="patchNodeData"
        />

        <!-- Node 4: Tool Action -->
        <template v-else-if="activeNode.type === 'tool_action'">
          <AppAutocomplete
            :model-value="activeNode.data?.tool_key || ''"
            label="Công cụ hệ thống (Studio Tool) *"
            placeholder="Chọn Tool..."
            :items="store.catalog.tools"
            item-title="label"
            item-value="key"
            density="compact"
            @update:model-value="val => patchNodeData({ tool_key: val || '' })"
          />

          <AppTextField
            :model-value="activeNode.data?.output_key || 'last_tool'"
            label="Tên biến lưu kết quả vào state *"
            placeholder="catalog_match"
            density="compact"
            @update:model-value="val => patchNodeData({ output_key: slugifyWorkflowCode(val) || 'last_tool' })"
          />

          <VSwitch
            :model-value="Boolean(activeNode.data?.extract_first_item)"
            label="Tách phần tử đầu tiên (tiện đọc state.var.price)"
            color="info"
            density="compact"
            hide-details
            @update:model-value="val => patchNodeData({ extract_first_item: Boolean(val) })"
          />

          <AppSelect
            :model-value="activeNode.data?.idempotency_mode || 'none'"
            label="Chống chạy trùng ghi dữ liệu (Idempotency)"
            :items="toolIdempotencyOptions"
            item-title="title"
            item-value="value"
            density="compact"
            hint="Khuyên chọn 'per_brief_version' cho Tool tạo đơn nháp để chống tạo đúp đơn hàng."
            persistent-hint
            @update:model-value="val => patchNodeData({ idempotency_mode: val || 'none' })"
          />

          <VSwitch
            :model-value="Boolean(activeNode.data?.queue_attachments_for_channel)"
            label="Đẩy ảnh/file sinh ra vào khay bàn giao cho Agent kênh"
            color="primary"
            density="compact"
            hide-details
            @update:model-value="val => patchNodeData({ queue_attachments_for_channel: Boolean(val) })"
          />

          <div class="d-flex align-center justify-space-between">
            <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
              Tham số truyền vào Tool
            </span>
            <VBtn
              size="x-small"
              color="primary"
              variant="tonal"
              prepend-icon="tabler-plus"
              @click="addToolArgRow"
            >
              Thêm tham số
            </VBtn>
          </div>

          <div
            v-for="(arg, idx) in argRows"
            :key="idx"
            class="d-flex align-center gap-2"
          >
            <AppTextField
              :model-value="arg.key"
              placeholder="Tên tham số"
              density="compact"
              hide-details
              style="max-inline-size: 125px;"
              @update:model-value="val => updateToolArgRow(idx, 'key', val)"
            />

            <AppTextField
              :model-value="arg.value"
              placeholder="Giá trị / {{ slots.x }}"
              density="compact"
              hide-details
              class="flex-grow-1"
              @update:model-value="val => updateToolArgRow(idx, 'value', val)"
            />

            <VBtn
              icon="tabler-trash"
              size="x-small"
              variant="text"
              color="error"
              @click="removeToolArgRow(idx)"
            />
          </div>

          <div class="d-flex flex-wrap align-center gap-1">
            <span class="text-caption text-medium-emphasis">Chèn biến:</span>
            <VChip
              v-for="token in variableHintTokens"
              :key="token"
              size="x-small"
              color="primary"
              variant="tonal"
              class="cursor-pointer"
              @click="appendTokenToLastArg(token)"
            >
              {{ token }}
            </VChip>
          </div>
        </template>

        <!-- Node 5: Condition -->
        <template v-else-if="activeNode.type === 'condition'">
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
            :model-value="activeNode.data?.expression || ''"
            label="Biểu thức điều kiện an toàn (Symfony Expression) *"
            placeholder="(state.catalog_match.price ?? 0) > 0"
            rows="3"
            auto-grow
            density="compact"
            @update:model-value="val => patchNodeData({ expression: val })"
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
        </template>

        <!-- Node 6: Agent Step -->
        <AiWorkflowAgentStepEditor
          v-else-if="activeNode.type === 'agent_step'"
          :data="activeNode.data || {}"
          :agents="store.catalog.agents"
          :skills="store.catalog.skills"
          :tools="store.catalog.tools"
          :variable-hints="variableHintTokens"
          :available-slots="canvasStore.declaredSlots"
          :available-state-keys="canvasStore.declaredStateKeys"
          @patch="patchNodeData"
        />

        <!-- Node 7: Followup Wait -->
        <template v-else-if="activeNode.type === 'followup_wait'">
          <VRow dense>
            <VCol cols="6">
              <AppTextField
                :model-value="activeNode.data?.max_reminders ?? 1"
                type="number"
                min="1"
                max="5"
                label="Số lần nhắc tối đa *"
                density="compact"
                @update:model-value="val => patchNodeData({ max_reminders: Math.max(1, Math.min(5, Number(val || 1))) })"
              />
            </VCol>

            <VCol cols="6">
              <AppTextField
                :model-value="Math.max(1, Math.round(Number(activeNode.data?.next_timeout_seconds ?? 7200) / 60))"
                type="number"
                min="1"
                label="Chờ lần kế (phút)"
                density="compact"
                @update:model-value="val => patchNodeData({ next_timeout_seconds: Math.max(60, Number(val || 120) * 60) })"
              />
            </VCol>
          </VRow>

          <AppSelect
            :model-value="activeNode.data?.delivery_mode || 'auto_send'"
            label="Chế độ gửi lời nhắc"
            :items="[
              { title: 'Gửi tự động ra khung chat', value: 'auto_send' },
              { title: 'Lưu bản nháp chờ chủ shop duyệt', value: 'draft_for_approval' },
            ]"
            item-title="title"
            item-value="value"
            density="compact"
            @update:model-value="val => patchNodeData({ delivery_mode: val })"
          />

          <VSwitch
            :model-value="Boolean(activeNode.data?.use_llm)"
            label="Dùng AI biến tấu câu nhắc theo Hồ sơ Văn phong"
            color="success"
            density="compact"
            hide-details
            @update:model-value="val => patchNodeData({ use_llm: Boolean(val) })"
          />

          <AppTextarea
            :model-value="activeNode.data?.message_template || ''"
            label="Mẫu tin nhắc khách (hỗ trợ {{ missing_slots_text }})"
            rows="3"
            auto-grow
            density="compact"
            @update:model-value="val => patchNodeData({ message_template: val })"
          />
        </template>

        <!-- Node 8: Handoff / Escalate -->
        <template v-else-if="activeNode.type === 'handoff_escalate'">
          <AppSelect
            :model-value="activeNode.data?.mode || 'escalate'"
            label="Chế độ chuyển giao"
            :items="[
              { title: 'Chuyển nhân viên xử lý (Kết thúc nhánh)', value: 'escalate' },
              { title: 'Cổng xin duyệt Chủ shop (Approval Gate)', value: 'approval' },
            ]"
            item-title="title"
            item-value="value"
            density="compact"
            @update:model-value="val => patchNodeData({ mode: val })"
          />

          <template v-if="activeNode.data?.mode === 'approval'">
            <AppTextarea
              :model-value="activeNode.data?.approval_message || ''"
              label="Nội dung trình duyệt gửi Phòng Báo Cáo"
              rows="3"
              auto-grow
              density="compact"
              @update:model-value="val => patchNodeData({ approval_message: val })"
            />
          </template>

          <template v-else>
            <AppTextField
              :model-value="activeNode.data?.reason || ''"
              label="Lý do chuyển nhân viên"
              density="compact"
              @update:model-value="val => patchNodeData({ reason: val })"
            />

            <AppTextarea
              :model-value="activeNode.data?.reply_text || ''"
              label="Tin nhắn trấn an gửi khách (tùy chọn)"
              rows="3"
              auto-grow
              density="compact"
              @update:model-value="val => patchNodeData({ reply_text: val })"
            />
          </template>
        </template>
      </div>
    </template>

    <!-- 2. CHẾ ĐỘ CẤU HÌNH DÂY NỐI (EDGE) -->
    <template v-else-if="canvasStore.inspectorMode === 'edge' && activeEdge">
      <div class="d-flex align-center justify-space-between px-4 py-3 border-b">
        <div>
          <div class="text-subtitle-2 font-weight-semibold text-high-emphasis">
            Cấu hình Dây nối (Edge)
          </div>
          <code class="text-caption text-medium-emphasis">{{ activeEdge.source }} → {{ activeEdge.target }}</code>
        </div>

        <VBtn
          icon="tabler-x"
          variant="text"
          color="secondary"
          size="small"
          @click="canvasStore.closeInspector()"
        />
      </div>

      <div class="pa-4 d-flex flex-column gap-4">
        <AppTextField
          :model-value="activeEdge.label || ''"
          label="Nhãn hiển thị trên dây nối"
          placeholder="Ví dụ: Đủ 3 thông số, Giá > 0đ..."
          density="compact"
          @update:model-value="val => canvasStore.updateEdgeLabel(activeEdge.id, val)"
        />

        <VBtn
          color="error"
          variant="tonal"
          prepend-icon="tabler-trash"
          @click="canvasStore.removeEdge(activeEdge.id)"
        >
          Xóa dây nối này
        </VBtn>
      </div>
    </template>

    <!-- 3. CHẾ ĐỘ CÀI ĐẶT CHUNG CỦA QUY TRÌNH -->
    <template v-else-if="canvasStore.inspectorMode === 'settings' && canvasStore.workflow">
      <div class="d-flex align-center justify-space-between px-4 py-3 border-b">
        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis">
          Cài đặt Quy trình & Khung giờ Yên tĩnh
        </div>

        <VBtn
          icon="tabler-x"
          variant="text"
          color="secondary"
          size="small"
          @click="canvasStore.closeInspector()"
        />
      </div>

      <div class="wf-inspector__scroll flex-grow-1 pa-4 d-flex flex-column gap-4">
        <AppTextField
          :model-value="canvasStore.workflow.name || ''"
          label="Tên quy trình *"
          density="compact"
          @update:model-value="val => canvasStore.updateWorkflowMeta({ name: val })"
        />

        <AppSelect
          :model-value="canvasStore.workflow.module_scope || 'omni_inbox'"
          label="Phạm vi Module"
          :items="AI_WORKFLOW_MODULE_SCOPES"
          item-title="label"
          item-value="value"
          density="compact"
          @update:model-value="val => canvasStore.updateWorkflowMeta({ module_scope: val })"
        />

        <AppTextarea
          :model-value="canvasStore.workflow.description || ''"
          label="Mô tả quy trình"
          rows="2"
          auto-grow
          density="compact"
          @update:model-value="val => canvasStore.updateWorkflowMeta({ description: val })"
        />

        <VDivider />

        <AppTextField
          :model-value="wfSettings.max_steps_per_tick"
          type="number"
          min="3"
          max="50"
          label="Giới hạn cầu chì bước liên tiếp / lượt (max_steps_per_tick)"
          density="compact"
          @update:model-value="val => patchWorkflowSettings({ ...wfSettings, max_steps_per_tick: Math.max(3, Math.min(50, Number(val || 15))) })"
        />

        <VSwitch
          :model-value="wfSettings.quiet_hours.enabled !== false"
          label="Bật tự né khung giờ đêm (Quiet Hours)"
          color="primary"
          density="compact"
          hide-details
          @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, enabled: Boolean(val) } })"
        />

        <VRow
          v-if="wfSettings.quiet_hours.enabled !== false"
          dense
        >
          <VCol cols="4">
            <AppTextField
              :model-value="wfSettings.quiet_hours.start"
              label="Bắt đầu nghỉ"
              placeholder="22:00"
              density="compact"
              @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, start: val } })"
            />
          </VCol>
          <VCol cols="4">
            <AppTextField
              :model-value="wfSettings.quiet_hours.end"
              label="Kết thúc"
              placeholder="08:00"
              density="compact"
              @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, end: val } })"
            />
          </VCol>
          <VCol cols="4">
            <AppTextField
              :model-value="wfSettings.quiet_hours.resume_after"
              label="Gửi lại lúc"
              placeholder="08:05"
              density="compact"
              @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, resume_after: val } })"
            />
          </VCol>
        </VRow>
      </div>
    </template>
  </aside>
</template>

<style scoped>
.wf-inspector {
  border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgb(var(--v-theme-surface));
  inline-size: 376px;
}

.wf-inspector__scroll {
  overflow-y: auto;
  align-content: flex-start;
}

/* Các App* của Vuexy gắn sẵn `flex-grow-1` (!important), khiến input bị kéo giãn chiều dọc
   và hở khoảng trắng lớn khi nằm trực tiếp trong container `d-flex flex-column`. */
.wf-inspector :deep(.flex-column > .app-text-field),
.wf-inspector :deep(.flex-column > .app-select),
.wf-inspector :deep(.flex-column > .app-autocomplete),
.wf-inspector :deep(.flex-column > .app-textarea),
.wf-inspector :deep(.flex-column > .v-input) {
  flex: 0 0 auto !important;
}

.wf-inspector :deep(.flex-column > *) {
  flex-shrink: 0;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
