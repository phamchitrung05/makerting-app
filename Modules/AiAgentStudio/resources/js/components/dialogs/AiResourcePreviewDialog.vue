<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chạy thử chỉ đọc (Preview / Playground) cho
  một Nguồn dữ liệu (`QueryableEntity`) trong `AiAgentStudio`.
  =====================================================================

  Dùng `AppDialogLayout` 3 vùng chuẩn hệ thống. Gọi API
  `POST /v1/admin/ai-agent-studio/query-entities/{key}/preview` đi qua
  đúng `StudioDataQueryExecutor` / `AggregateExecutor` (KHÔNG chạy SQL thô).
  Hỗ trợ mô phỏng quyền theo 1 Agent cụ thể (`G14`).
  =====================================================================
-->
<script setup>
import { computed, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { aiAgentApi } from '../../services/aiAgentApi'

const props = defineProps({
  resource: {
    type: Object,
    default: null,
  },
  agents: {
    type: Array,
    default: () => [],
  },
})

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'AiResourcePreviewDialog' })

const snackbar = useSnackbar()

const mode = shallowRef('query')
const simulatedAgentId = ref(null)
const keyword = shallowRef('')
const limit = ref(10)
const includeInactiveCustomers = shallowRef(false)
const aggOperation = shallowRef('count')
const aggField = ref(null)
const groupByField = ref(null)
const filterRows = ref([])
const running = shallowRef(false)
const resultTab = shallowRef('table')
const previewResponse = ref(null)

const supportsTyped = computed(() => Boolean(props.resource?.supports_typed))
const supportsAggregate = computed(() => Boolean(props.resource?.supports_aggregate))

const modeOptions = computed(() => {
  const opts = [{ value: 'query', label: 'Truy vấn danh sách (query)' }]
  if (supportsAggregate.value)
    opts.push({ value: 'aggregate', label: 'Thống kê SQL (aggregate)' })

  return opts
})

const agentOptions = computed(() => [
  { value: null, label: 'Quyền Admin hiện tại (không mô phỏng Agent)' },
  ...(props.agents || []).map(a => ({
    value: a.id,
    label: `${a.name} (${a.code})`,
  })),
])

const filterableFields = computed(() => {
  const defs = props.resource?.field_definitions || {}

  return Object.entries(defs)
    .filter(([, def]) => Array.isArray(def?.filter_ops) && def.filter_ops.length > 0)
    .map(([key, def]) => ({
      value: key,
      label: `${key} (${def.type || 'string'})`,
      ops: def.filter_ops,
      type: def.type || 'string',
    }))
})

const summableFields = computed(() => {
  const defs = props.resource?.field_definitions || {}

  return Object.entries(defs)
    .filter(([, def]) => Array.isArray(def?.aggregate_ops) && def.aggregate_ops.includes('sum'))
    .map(([key, def]) => ({
      value: key,
      label: def.unit ? `${key} (${def.unit})` : key,
    }))
})

const groupByOptions = computed(() => {
  const groups = Array.isArray(props.resource?.group_by) ? props.resource.group_by : []

  return [
    { value: null, label: 'Không gom nhóm' },
    ...groups.map(g => ({ value: g, label: g })),
  ]
})

const previewResult = computed(() => previewResponse.value?.result || null)

const defaultFilterHint = computed(() => {
  const key = props.resource?.entity
  if (key === 'customer')
    return 'Lưu ý: Tìm theo từ khóa mặc định chỉ lấy khách đang hoạt động (is_active = true). Bật tùy chọn “Bao gồm khách đã ngừng hoạt động” hoặc thêm điều kiện is_active eq false để xem đủ.'
  if (key === 'product')
    return 'Lưu ý: Mặc định chỉ trả sản phẩm đang mở bán (status = active).'

  return ''
})

const hasIsActiveFilter = computed(() => (
  filterRows.value.some(r => r.field === 'is_active' && String(r.rawValue ?? '').trim() !== '')
))

const resultRows = computed(() => {
  const res = previewResult.value
  if (!res || !res.ok)
    return []

  if (mode.value === 'aggregate') {
    if (Array.isArray(res.data?.groups))
      return res.data.groups

    return [{ metric: aggOperation.value, value: res.data?.value ?? 0, matched: res.meta?.matched ?? 0 }]
  }

  return Array.isArray(res.items) ? res.items : []
})

const resultHeaders = computed(() => {
  if (!resultRows.value.length)
    return []

  return Object.keys(resultRows.value[0]).map(key => ({
    title: key,
    key,
    sortable: false,
  }))
})

const rawJsonText = computed(() => (
  previewResponse.value ? JSON.stringify(previewResponse.value, null, 2) : ''
))

function opsForField(fieldKey) {
  const match = filterableFields.value.find(f => f.value === fieldKey)

  return match ? match.ops : ['eq']
}

function addFilterRow() {
  const first = filterableFields.value[0]
  if (!first)
    return

  filterRows.value.push({
    field: first.value,
    op: first.ops[0] || 'eq',
    rawValue: '',
  })
}

function removeFilterRow(index) {
  filterRows.value.splice(index, 1)
}

function onFilterFieldChange(row) {
  const ops = opsForField(row.field)
  if (!ops.includes(row.op))
    row.op = ops[0] || 'eq'
}

function coerceFilterValue(raw, type, op) {
  const text = String(raw ?? '').trim()
  if (op === 'in') {
    return text.split(',').map(part => {
      const clean = part.trim()
      if (type === 'integer')
        return Number.parseInt(clean, 10)
      if (type === 'float')
        return Number.parseFloat(clean)

      return clean
    }).filter(v => v !== '' && !(typeof v === 'number' && Number.isNaN(v)))
  }

  if (type === 'integer') {
    const parsed = Number.parseInt(text, 10)

    return Number.isNaN(parsed) ? text : parsed
  }

  if (type === 'float') {
    const parsed = Number.parseFloat(text)

    return Number.isNaN(parsed) ? text : parsed
  }

  if (type === 'boolean')
    return text.toLowerCase() === 'true' || text === '1'

  return text
}

function buildPayload() {
  const payload = {
    mode: mode.value,
  }

  payload['agent_id'] = simulatedAgentId.value || null

  if (supportsTyped.value && filterRows.value.length) {
    payload.filters = filterRows.value
      .filter(r => r.field && r.op && String(r.rawValue ?? '').trim() !== '')
      .map(r => {
        const meta = filterableFields.value.find(f => f.value === r.field)

        return {
          field: r.field,
          op: r.op,
          value: coerceFilterValue(r.rawValue, meta?.type || 'string', r.op),
        }
      })
  }

  if (mode.value === 'aggregate') {
    payload.operation = aggOperation.value
    payload.field = aggOperation.value === 'sum' ? aggField.value : null
    payload['group_by'] = groupByField.value ? [groupByField.value] : []
  } else {
    payload.limit = Math.max(1, Math.min(Number(props.resource?.max_page_size || 20), Number(limit.value || 10)))
    if (keyword.value.trim())
      payload.keyword = keyword.value.trim()

    if (
      props.resource?.entity === 'customer'
      && includeInactiveCustomers.value
      && !payload.filters?.length
      && !hasIsActiveFilter.value
    )
      payload['filters_json'] = '{"is_active":"all"}'
  }

  return payload
}

async function runPreview() {
  if (!props.resource?.entity)
    return

  running.value = true
  try {
    previewResponse.value = await aiAgentApi.previewQueryEntity(props.resource.entity, buildPayload())
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không chạy thử được truy vấn')
  } finally {
    running.value = false
  }
}

function formatCell(val) {
  if (val === null || val === undefined)
    return '—'
  if (typeof val === 'object')
    return JSON.stringify(val)

  return String(val)
}

function resetState() {
  mode.value = 'query'
  simulatedAgentId.value = null
  keyword.value = ''
  limit.value = 10
  includeInactiveCustomers.value = false
  aggOperation.value = 'count'
  aggField.value = summableFields.value[0]?.value || null
  groupByField.value = null
  filterRows.value = []
  previewResponse.value = null
  resultTab.value = 'table'
}

watch(isOpen, open => {
  if (open)
    resetState()
})

watch(aggOperation, op => {
  if (op === 'sum' && !aggField.value)
    aggField.value = summableFields.value[0]?.value || null
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="1040"
    max-width="96vw"
    height="86dvh"
    max-height="86dvh"
  >
    <AppDialogLayout
      height="100%"
      close-label="Đóng hộp thoại chạy thử"
      @close="isOpen = false"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon icon="tabler-database-search" />
            </VAvatar>
          </template>
          <VCardTitle>
            Chạy thử Nguồn dữ liệu: {{ resource?.label || resource?.entity }}
          </VCardTitle>
          <VCardSubtitle>
            <code>{{ resource?.entity }}</code> · Chỉ đọc qua Executor chuẩn (không chạy SQL thô)
          </VCardSubtitle>
        </VCardItem>
      </template>

      <div class="pa-6 d-flex flex-column gap-4">
        <VRow>
          <VCol
            cols="12"
            md="5"
          >
            <AppSelect
              v-model="mode"
              label="Chế độ chạy thử"
              :items="modeOptions"
              item-title="label"
              item-value="value"
            />
          </VCol>

          <VCol
            cols="12"
            md="7"
          >
            <AppSelect
              v-model="simulatedAgentId"
              label="Mô phỏng quyền theo Agent (giao với quyền của bạn)"
              :items="agentOptions"
              item-title="label"
              item-value="value"
            />
          </VCol>
        </VRow>

        <VRow v-if="mode === 'query'">
          <VCol
            cols="12"
            md="8"
          >
            <AppTextField
              v-model="keyword"
              label="Từ khóa tìm nhanh (kết hợp được cùng bộ lọc op)"
              placeholder="vd: Quy Nhơn, Hà Nội, ORD-102..."
              clearable
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model.number="limit"
              label="Số dòng tối đa"
              type="number"
              :min="1"
              :max="resource?.max_page_size || 20"
            />
          </VCol>
        </VRow>

        <VAlert
          v-if="defaultFilterHint && mode === 'query'"
          type="info"
          variant="tonal"
          density="compact"
        >
          <div class="d-flex flex-wrap align-center justify-space-between gap-2">
            <span>{{ defaultFilterHint }}</span>
            <VCheckbox
              v-if="resource?.entity === 'customer' && !filterRows.length"
              v-model="includeInactiveCustomers"
              label="Bao gồm khách ngừng hoạt động"
              density="compact"
              hide-details
              class="flex-shrink-0"
            />
          </div>
        </VAlert>

        <VRow v-else>
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="aggOperation"
              label="Phép tổng hợp"
              :items="[
                { value: 'count', label: 'count (Đếm bản ghi)' },
                { value: 'sum', label: 'sum (Cộng tổng)', props: { disabled: !summableFields.length } },
              ]"
              item-title="label"
              item-value="value"
            />
          </VCol>
          <VCol
            v-if="aggOperation === 'sum'"
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="aggField"
              label="Trường tính tổng"
              :items="summableFields"
              item-title="label"
              item-value="value"
            />
          </VCol>
          <VCol
            cols="12"
            :md="aggOperation === 'sum' ? 4 : 8"
          >
            <AppSelect
              v-model="groupByField"
              label="Gom nhóm (group_by)"
              :items="groupByOptions"
              item-title="label"
              item-value="value"
            />
          </VCol>
        </VRow>

        <!-- Typed Filter Builder -->
        <div
          v-if="supportsTyped"
          class="pa-4 rounded-lg border"
        >
          <div class="d-flex align-center justify-space-between mb-3">
            <div class="text-body-2 font-weight-semibold">
              Bộ lọc có toán tử (op: eq / gt / gte / lt / in)
            </div>
            <VBtn
              size="small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-plus"
              @click="addFilterRow"
            >
              Thêm điều kiện
            </VBtn>
          </div>

          <div
            v-if="!filterRows.length"
            class="text-caption text-medium-emphasis"
          >
            Chưa có điều kiện lọc. Bấm “Thêm điều kiện” để lọc theo ngày, trạng thái hoặc khoảng tiền.
          </div>

          <VRow
            v-for="(row, idx) in filterRows"
            :key="idx"
            align="center"
            class="mb-2"
          >
            <VCol
              cols="12"
              sm="4"
            >
              <AppSelect
                v-model="row.field"
                :items="filterableFields"
                item-title="label"
                item-value="value"
                density="compact"
                @update:model-value="onFilterFieldChange(row)"
              />
            </VCol>
            <VCol
              cols="5"
              sm="2"
            >
              <AppSelect
                v-model="row.op"
                :items="opsForField(row.field)"
                density="compact"
              />
            </VCol>
            <VCol
              cols="5"
              sm="5"
            >
              <AppTextField
                v-model="row.rawValue"
                :placeholder="row.op === 'in' ? 'vd: pending, processing' : 'vd: 2026-12-21T00:00:00+07:00'"
                density="compact"
              />
            </VCol>
            <VCol
              cols="2"
              sm="1"
              class="d-flex justify-end"
            >
              <IconBtn
                size="small"
                color="error"
                aria-label="Xóa điều kiện"
                @click="removeFilterRow(idx)"
              >
                <VIcon icon="tabler-trash" />
              </IconBtn>
            </VCol>
          </VRow>
        </div>

        <VAlert
          v-else
          type="info"
          variant="tonal"
          density="compact"
        >
          Resource này đang chạy chế độ <strong>Legacy</strong> (chưa triển khai <code>SupportsTypedFiltersContract</code>). Bạn vẫn có thể chạy thử theo từ khóa và số dòng.
        </VAlert>

        <!-- Result Area -->
        <div
          v-if="previewResult"
          class="border rounded-lg pa-4"
        >
          <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-3">
            <div class="d-flex align-center gap-2 flex-wrap">
              <VChip
                size="small"
                :color="previewResult.ok ? 'success' : 'error'"
                variant="tonal"
              >
                {{ previewResult.ok ? 'Thành công' : (previewResult.error?.code || previewResult.error || 'Lỗi') }}
              </VChip>
              <VChip
                v-if="previewResult.trace_id"
                size="x-small"
                variant="outlined"
                color="secondary"
              >
                trace_id: {{ previewResult.trace_id }}
              </VChip>
            </div>

            <VTabs
              v-if="previewResult.ok"
              v-model="resultTab"
              density="compact"
            >
              <VTab value="table">
                Bảng kết quả
              </VTab>
              <VTab value="json">
                JSON thô
              </VTab>
            </VTabs>
          </div>

          <VAlert
            v-if="!previewResult.ok"
            type="error"
            variant="tonal"
            density="compact"
          >
            {{ previewResult.error?.message || previewResult.message || 'Yêu cầu bị từ chối.' }}
          </VAlert>

          <template v-else>
            <VDataTable
              v-if="resultTab === 'table'"
              :headers="resultHeaders"
              :items="resultRows"
              density="compact"
              :items-per-page="10"
            >
              <template
                v-for="col in resultHeaders"
                :key="col.key"
                #[`item.${col.key}`]="{ value }"
              >
                <span class="text-body-2">{{ formatCell(value) }}</span>
              </template>
              <template #no-data>
                <div class="text-center py-6 text-medium-emphasis">
                  Không có bản ghi khớp điều kiện (tập rỗng hợp lệ).
                </div>
              </template>
            </VDataTable>

            <pre
              v-else
              class="preview-json-block pa-3 rounded text-caption"
            >{{ rawJsonText }}</pre>
          </template>
        </div>
      </div>

      <template #footer>
        <VCardActions class="justify-space-between w-100">
          <div class="text-caption text-medium-emphasis">
            Múi giờ chuẩn: <code>Asia/Ho_Chi_Minh</code>
          </div>
          <div class="d-flex align-center gap-3">
            <VBtn
              variant="tonal"
              color="secondary"
              @click="isOpen = false"
            >
              Đóng
            </VBtn>
            <VBtn
              variant="flat"
              color="primary"
              prepend-icon="tabler-player-play"
              :loading="running"
              @click="runPreview"
            >
              Chạy thử
            </VBtn>
          </div>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.preview-json-block {
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  max-block-size: 300px;
  overflow: auto;
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
