<!--
  =====================================================================
  CHỨC NĂNG FILE: Bảng Lịch sử Thực thi & Soi Prompt của 1 AI Agent
  (`AiAgentExecutionsPanel.vue`).
  =====================================================================

  Hiển thị danh sách phân trang các lượt chạy (`ai_agent_executions`) của
  Agent đang mở (từ OmniInbox tự do, Workflow `agent_step`, hoặc Sandbox),
  cho phép lọc theo trạng thái và bấm mở `AiExecutionPromptDialog` để soi
  trọn vẹn 7 tầng prompt đã gửi lên LLM.
  =====================================================================
-->
<script setup>
import { computed, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { aiAgentApi } from '../services/aiAgentApi'
import AiExecutionPromptDialog from './dialogs/AiExecutionPromptDialog.vue'

const props = defineProps({
  agentId: {
    type: [String, Number],
    required: true,
  },
})

const snackbar = useSnackbar()

const items = ref([])
const loading = shallowRef(false)
const page = shallowRef(1)
const itemsPerPage = shallowRef(15)
const totalItems = shallowRef(0)
const statusFilter = shallowRef('')

const promptDialogOpen = shallowRef(false)
const selectedExecutionId = shallowRef(null)

let fetchSeq = 0

const statusOptions = [
  { title: 'Tất cả trạng thái', value: '' },
  { title: 'Hoàn tất', value: 'completed' },
  { title: 'Thất bại', value: 'failed' },
  { title: 'Đang chạy', value: 'running' },
]

const totalPages = computed(() => Math.max(1, Math.ceil(totalItems.value / itemsPerPage.value)))

function getStatusChip(status) {
  if (status === 'completed')
    return { label: 'Hoàn tất', color: 'success' }
  if (status === 'failed')
    return { label: 'Thất bại', color: 'error' }
  if (status === 'running')
    return { label: 'Đang chạy', color: 'info' }

  return { label: status || 'Chờ', color: 'secondary' }
}

function formatDateTime(iso) {
  if (!iso)
    return '—'

  try {
    return new Date(iso).toLocaleString('vi-VN')
  } catch {
    return iso
  }
}

function summarizeInput(raw) {
  const clean = String(raw || '').replace(/\s+/g, ' ').trim()
  if (!clean)
    return '—'

  return clean.length > 120 ? `${clean.slice(0, 120)}…` : clean
}

async function loadExecutions() {
  if (!props.agentId)
    return

  const seq = ++fetchSeq

  loading.value = true
  try {
    const res = await aiAgentApi.executions(props.agentId, {
      page: page.value,
      itemsPerPage: itemsPerPage.value,
      status: statusFilter.value || undefined,
    })
    if (seq !== fetchSeq)
      return

    const payload = res?.data ?? res ?? {}

    items.value = Array.isArray(payload.items) ? payload.items : []
    totalItems.value = Number(payload.itemsLength ?? items.value.length)
  } catch (e) {
    if (seq !== fetchSeq)
      return

    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được lịch sử chạy Agent.')
  } finally {
    if (seq === fetchSeq)
      loading.value = false
  }
}

function onFilterChange() {
  page.value = 1
  loadExecutions()
}

function openPromptInspector(executionId) {
  selectedExecutionId.value = String(executionId)
  promptDialogOpen.value = true
}

watch(
  () => [props.agentId, page.value],
  () => {
    loadExecutions()
  },
  { immediate: true },
)
</script>

<template>
  <VCard>
    <VCardItem>
      <VCardTitle class="d-flex align-center gap-2 flex-wrap">
        <VIcon
          icon="tabler-history"
          color="primary"
          size="20"
        />
        <span>Nhật ký thực thi &amp; Soi Prompt (7 tầng ngữ cảnh)</span>
      </VCardTitle>
      <VCardSubtitle>
        Bấm <strong>Soi Prompt</strong> ở bất kỳ lượt chạy nào để kiểm tra toàn bộ System Instructions, User Prompt, Skills và Tools thực tế đã gửi lên LLM.
      </VCardSubtitle>
      <template #append>
        <div class="d-flex align-center gap-2 flex-wrap">
          <AppSelect
            v-model="statusFilter"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            density="compact"
            style="min-inline-size: 180px;"
            @update:model-value="onFilterChange"
          />
          <VBtn
            variant="tonal"
            color="secondary"
            size="small"
            prepend-icon="tabler-refresh"
            :loading="loading"
            @click="loadExecutions"
          >
            Làm mới
          </VBtn>
        </div>
      </template>
    </VCardItem>

    <VDivider />

    <VTable density="comfortable">
      <thead>
        <tr>
          <th>Thời gian</th>
          <th>Trạng thái</th>
          <th>Model &amp; Tokens</th>
          <th>Tools gọi</th>
          <th>Tóm tắt đầu vào</th>
          <th class="text-end">
            Thao tác
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="loading && !items.length">
          <td
            colspan="6"
            class="text-center py-8"
          >
            <VProgressCircular
              indeterminate
              size="28"
              color="primary"
            />
          </td>
        </tr>
        <tr v-else-if="!items.length">
          <td
            colspan="6"
            class="text-center py-8 text-medium-emphasis"
          >
            Chưa có lượt chạy nào được ghi nhận cho Agent này.
          </td>
        </tr>
        <tr
          v-for="row in items"
          :key="row.id"
        >
          <td class="text-caption whitespace-nowrap">
            {{ formatDateTime(row.created_at) }}
          </td>
          <td>
            <VChip
              size="x-small"
              variant="tonal"
              :color="getStatusChip(row.status).color"
            >
              {{ getStatusChip(row.status).label }}
            </VChip>
          </td>
          <td class="text-caption">
            <div v-if="row.usage">
              <div class="font-weight-medium">
                {{ row.usage.model }}
              </div>
              <div class="text-medium-emphasis">
                {{ row.usage.input_units }} in / {{ row.usage.output_units }} out
              </div>
            </div>
            <span
              v-else
              class="text-medium-emphasis"
            >—</span>
          </td>
          <td>
            <VChip
              size="x-small"
              variant="tonal"
              :color="row.tool_trace_json?.length ? 'info' : 'secondary'"
            >
              {{ row.tool_trace_json?.length || 0 }} tool
            </VChip>
          </td>
          <td
            class="text-caption text-medium-emphasis"
            style="max-inline-size: 340px;"
          >
            {{ summarizeInput(row.input_summary) }}
          </td>
          <td class="text-end whitespace-nowrap">
            <VBtn
              size="x-small"
              :color="row.has_compiled_prompt ? 'primary' : 'secondary'"
              variant="tonal"
              prepend-icon="tabler-file-code-2"
              @click="openPromptInspector(row.id)"
            >
              Soi Prompt
            </VBtn>
          </td>
        </tr>
      </tbody>
    </VTable>

    <VCardText
      v-if="totalPages > 1"
      class="d-flex justify-end pt-3"
    >
      <VPagination
        v-model="page"
        :length="totalPages"
        :total-visible="5"
        size="small"
      />
    </VCardText>

    <AiExecutionPromptDialog
      v-model="promptDialogOpen"
      :execution-id="selectedExecutionId"
    />
  </VCard>
</template>

<style scoped>
.whitespace-nowrap {
  white-space: nowrap;
}
</style>
