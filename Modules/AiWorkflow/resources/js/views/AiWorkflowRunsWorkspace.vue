<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Giám sát & Replay Phiên chạy Workflow
  (`AiWorkflowRunsWorkspace.vue` — Task W8).
  =====================================================================
  Gồm:
  - 4 thẻ KPI `CoreMetricRow` (Tổng phiên, Đang chờ, Phiên thật, Sandbox / Lỗi).
  - Bảng `VDataTableServer` lọc theo trạng thái và ba chế độ chạy.
  - KPI Đang chờ mở lựa chọn Chờ khách / Chờ duyệt vì API lọc một trạng thái.
  - Ngăn chi tiết bên phải (`VNavigationDrawer`) hiển thị timeline `steps`,
  `input_json`, `output_json`, `state_json`, nút **Duyệt / Từ chối**,
  **Chuyển nhân viên**, **Hủy phiên** và **Replay trên Canvas**.
  CÁC HÀM/METHOD TRONG FILE: loadWorkflowAndRuns, loadRuns, selectKpi,
  onTableOptions, openDetail, replayOnCanvas, handleCancel, handleEscalate,
  handleApprove, goCanvas, goList; computed KPI/selectedRun; watcher bộ lọc/route.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): route/store → bảng phiên, chi tiết,
  lựa chọn nhóm chờ và thao tác API; lỗi hiển thị snackbar.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import CoreMetricRow from '@modules/Core/resources/js/components/CoreMetricRow.vue'
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import { getWorkflowNodeMeta, getAiWorkflowStepStatusLabel } from '../utils/aiWorkflowMeta'

defineOptions({ name: 'AiWorkflowRunsWorkspace' })

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()
const store = useAiWorkflowStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const workflowId = computed(() => Number(route.params.id || 0))
const statusFilter = shallowRef('')
const runModeFilter = shallowRef('')
const detailOpen = shallowRef(false)
const waitingFilterOpen = shallowRef(false)

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
})

const headers = [
  { key: 'id', title: 'Phiên', sortable: false, width: '90px' },
  { key: 'mode', title: 'Loại', sortable: false, width: '110px' },
  { key: 'status', title: 'Trạng thái', sortable: false, width: '160px' },
  { key: 'current_node_id', title: 'Node hiện tại', sortable: false },
  { key: 'steps_count', title: 'Bước', sortable: false, align: 'center', width: '90px' },
  { key: 'reminder_count', title: 'Nhắc', sortable: false, align: 'center', width: '80px' },
  { key: 'last_activity_at', title: 'Hoạt động gần nhất', sortable: false, width: '170px' },
  { key: 'actions', title: 'Thao tác', sortable: false, align: 'end', width: '150px' },
]

const statusOptions = [
  { title: 'Tất cả trạng thái', value: '' },
  { title: 'Đang chạy', value: 'running' },
  { title: 'Chờ khách trả lời', value: 'waiting_input' },
  { title: 'Chờ duyệt', value: 'waiting_approval' },
  { title: 'Hoàn thành', value: 'completed' },
  { title: 'Đã chuyển nhân viên', value: 'escalated' },
  { title: 'Lỗi', value: 'failed' },
  { title: 'Đã hủy', value: 'cancelled' },
]

const runModeOptions = [
  { title: 'Tất cả chế độ', value: '' },
  { title: 'Chỉ phiên thật (Live)', value: 'live' },
  { title: 'Chỉ chạy ngầm đối chiếu (Shadow)', value: 'shadow' },
  { title: 'Chỉ phiên Sandbox', value: 'sandbox' },
]

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng phiên chạy',
    value: store.runsSummary.all,
    caption: `Live: ${store.runsSummary.live} • Shadow: ${store.runsSummary.shadow || 0} • Sandbox: ${store.runsSummary.sandbox}`,
    icon: 'tabler-activity',
    color: 'primary',
  },
  {
    key: 'waiting',
    label: 'Đang chờ khách / duyệt',
    value: store.runsSummary.waiting,
    caption: 'Chọn nhóm chờ khách hoặc chờ duyệt',
    icon: 'tabler-clock-pause',
    color: 'warning',
  },
  {
    key: 'live',
    label: 'Phiên thực tế (Live)',
    value: store.runsSummary.live,
    caption: 'Từ khách hàng thật',
    icon: 'tabler-messages',
    color: 'success',
  },
  {
    key: 'failed',
    label: 'Phiên lỗi',
    value: store.runsSummary.failed,
    caption: 'Cần kiểm tra trace',
    icon: 'tabler-alert-triangle',
    color: 'error',
  },
])

const selectedRun = computed(() => store.currentRun)

/** INPUT: ID route. OUTPUT: tải workflow và phiên; lỗi API hiển thị snackbar. */
async function loadWorkflowAndRuns() {
  if (!workflowId.value)
    return

  try {
    await Promise.all([
      store.fetchWorkflow(workflowId.value),
      loadRuns(),
    ])
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

/** INPUT: bộ lọc và phân trang. OUTPUT: tải phiên qua store; lỗi API hiển thị snackbar. */
async function loadRuns() {
  if (!workflowId.value)
    return

  const params = {
    page: tableOptions.value.page,
    itemsPerPage: tableOptions.value.itemsPerPage,
    status: statusFilter.value || undefined,
    run_mode: runModeFilter.value || undefined,
  }

  try {
    await store.fetchRuns(workflowId.value, params)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

/** INPUT: mã KPI. OUTPUT: chọn nhóm chờ hoặc tải đúng một lần theo bộ lọc mới. */
function selectKpi(key) {
  if (key === 'waiting') {
    waitingFilterOpen.value = true

    return
  }

  const previousStatus = statusFilter.value
  const previousMode = runModeFilter.value

  if (key === 'all') {
    statusFilter.value = ''
    runModeFilter.value = ''
  } else if (key === 'waiting_input' || key === 'waiting_approval') {
    statusFilter.value = key
    runModeFilter.value = ''
  } else if (key === 'live') {
    statusFilter.value = ''
    runModeFilter.value = 'live'
  } else if (key === 'failed') {
    statusFilter.value = 'failed'
    runModeFilter.value = ''
  }

  waitingFilterOpen.value = false
  tableOptions.value.page = 1
  if (previousStatus === statusFilter.value && previousMode === runModeFilter.value)
    loadRuns()
}

/** INPUT: phân trang từ bảng. OUTPUT: chỉ tải khi người dùng thực sự đổi trang/số dòng. */
function onTableOptions({ page, itemsPerPage }) {
  if (page === tableOptions.value.page && itemsPerPage === tableOptions.value.itemsPerPage)
    return

  tableOptions.value = { page, itemsPerPage }
  loadRuns()
}

/** INPUT: phiên được chọn. OUTPUT: mở chi tiết và gọi API; lỗi hiển thị snackbar. */
async function openDetail(run) {
  detailOpen.value = true
  try {
    await store.fetchRun(workflowId.value, run.id)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

/** INPUT: phiên được chọn. OUTPUT: điều hướng Canvas kèm ID phát lại. */
function replayOnCanvas(run) {
  router.push({
    name: 'admin-ai-workflow-workflows-id-canvas',
    params: { id: workflowId.value },
    query: { replayRunId: String(run.id) },
  })
}

/** INPUT: phiên chạy. OUTPUT: gọi API hủy và tải lại; báo lỗi qua snackbar. */
async function handleCancel(run) {
  try {
    await store.cancelRun(workflowId.value, run.id)
    snackbar.success(`Đã hủy phiên #${run.id}.`)
    await loadRuns()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

/** INPUT: phiên chạy. OUTPUT: gọi API chuyển nhân viên và tải lại; báo lỗi qua snackbar. */
async function handleEscalate(run) {
  try {
    await store.escalateRun(workflowId.value, run.id)
    snackbar.success(`Đã chuyển phiên #${run.id} cho nhân viên xử lý.`)
    await loadRuns()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

/** INPUT: phiên và quyết định. OUTPUT: gọi API duyệt/từ chối, tải lại chi tiết; báo lỗi snackbar. */
async function handleApprove(run, decision) {
  try {
    await store.approveRun(workflowId.value, run.id, decision)
    snackbar.success(decision === 'approved' ? `Đã duyệt phiên #${run.id}.` : `Đã từ chối phiên #${run.id}.`)
    await Promise.all([loadRuns(), store.fetchRun(workflowId.value, run.id)])
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

/** INPUT: workflowId. OUTPUT: điều hướng Canvas. */
function goCanvas() {
  router.push({ name: 'admin-ai-workflow-workflows-id-canvas', params: { id: workflowId.value } })
}

/** INPUT: không có. OUTPUT: điều hướng danh sách quy trình. */
function goList() {
  router.push({ name: 'admin-ai-workflow-workflows' })
}

watch([statusFilter, runModeFilter], () => {
  waitingFilterOpen.value = false
  tableOptions.value.page = 1
  loadRuns()
})

watch(() => route.params.id, () => {
  if (workflowId.value)
    loadWorkflowAndRuns()
})

onMounted(() => {
  ensureSiteDateFormat()
  loadWorkflowAndRuns()
})
</script>

<template>
  <div>
    <!-- Header -->
    <div class="d-flex flex-wrap justify-space-between align-center gap-4 mb-6">
      <div>
        <h4 class="text-h4 font-weight-medium mb-1">
          Phiên chạy & Replay: {{ store.currentWorkflow?.name || 'Workflow' }}
        </h4>
        <div class="text-body-2 text-medium-emphasis">
          Theo dõi khách đang đứng ở node nào, kiểm tra nhật ký từng bước và phát lại trực quan trên Canvas
        </div>
      </div>

      <div class="d-flex flex-wrap align-center gap-3">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          @click="goList"
        >
          Danh sách
        </VBtn>

        <VBtn
          color="primary"
          prepend-icon="tabler-sitemap"
          @click="goCanvas"
        >
          Mở bảng vẽ Canvas
        </VBtn>
      </div>
    </div>

    <CoreMetricRow
      :cards="kpiCards"
      @select="selectKpi"
    />

    <VCard>
      <div class="d-flex flex-wrap align-center justify-space-between gap-3 pa-4">
        <div class="d-flex flex-wrap align-center gap-3">
          <AppSelect
            v-model="statusFilter"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            density="compact"
            hide-details
            style="min-inline-size: 200px;"
          />

          <AppSelect
            v-model="runModeFilter"
            :items="runModeOptions"
            item-title="title"
            item-value="value"
            density="compact"
            hide-details
            style="min-inline-size: 220px;"
          />
        </div>

        <VBtn
          variant="tonal"
          color="secondary"
          size="small"
          prepend-icon="tabler-refresh"
          :loading="store.loadingRuns"
          @click="loadRuns"
        >
          Làm mới
        </VBtn>
      </div>

      <VAlert
        v-if="waitingFilterOpen"
        type="info"
        variant="tonal"
        title="Chọn phiên đang chờ"
        class="mx-4 mb-4"
        closable
        @click:close="waitingFilterOpen = false"
      >
        Số liệu KPI gồm cả phiên chờ khách trả lời và phiên chờ duyệt. Chọn nhóm cần xem:
        <div class="d-flex flex-wrap gap-2 mt-3">
          <VBtn
            color="warning"
            variant="tonal"
            @click="selectKpi('waiting_input')"
          >
            Chờ khách trả lời
          </VBtn>
          <VBtn
            color="primary"
            variant="tonal"
            @click="selectKpi('waiting_approval')"
          >
            Chờ duyệt
          </VBtn>
        </div>
      </VAlert>

      <VDivider />

      <VDataTableServer
        :items-per-page="tableOptions.itemsPerPage"
        :page="tableOptions.page"
        :headers="headers"
        :items="store.runs"
        :items-length="store.runsTotal"
        :loading="store.loadingRuns"
        item-value="id"
        class="text-no-wrap"
        @update:options="onTableOptions"
      >
        <template #item.id="{ item }">
          <a
            href="javascript:void(0)"
            class="font-weight-semibold text-primary text-decoration-none"
            @click="openDetail(item)"
          >
            #{{ item.id }}
          </a>
        </template>

        <template #item.mode="{ item }">
          <VChip
            size="x-small"
            :color="item.is_sandbox ? 'warning' : (item.is_shadow ? 'info' : 'success')"
            variant="tonal"
          >
            {{ item.is_sandbox ? 'Sandbox' : (item.is_shadow ? 'Shadow' : 'Live') }}
          </VChip>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            :color="item.status_color"
            variant="tonal"
          >
            {{ item.status_label }}
          </VChip>
        </template>

        <template #item.current_node_id="{ item }">
          <code class="text-caption">{{ item.current_node_id || '—' }}</code>
          <div
            v-if="item.missing_slots_json?.length"
            class="text-caption text-warning"
          >
            Thiếu: {{ item.missing_slots_json.join(', ') }}
          </div>
        </template>

        <template #item.last_activity_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDateTime(item.last_activity_at || item.created_at, '—') }}
          </span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex align-center justify-end gap-1">
            <VBtn
              icon="tabler-player-play"
              variant="text"
              color="primary"
              size="small"
              title="Replay trên Canvas"
              @click="replayOnCanvas(item)"
            />

            <VBtn
              icon="tabler-eye"
              variant="text"
              color="secondary"
              size="small"
              title="Xem chi tiết các bước"
              @click="openDetail(item)"
            />

            <VBtn
              v-if="item.is_active"
              icon="tabler-user-share"
              variant="text"
              color="warning"
              size="small"
              title="Chuyển nhân viên"
              :loading="store.mutatingId === item.id"
              @click="handleEscalate(item)"
            />

            <VBtn
              v-if="item.is_active"
              icon="tabler-x"
              variant="text"
              color="error"
              size="small"
              title="Hủy phiên chạy"
              :loading="store.mutatingId === item.id"
              @click="handleCancel(item)"
            />
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <!-- Drawer xem chi tiết & Timeline bước chạy -->
    <VNavigationDrawer
      v-model="detailOpen"
      location="right"
      temporary
      width="460"
    >
      <div
        v-if="selectedRun"
        class="d-flex flex-column h-100"
      >
        <div class="d-flex align-center justify-space-between px-4 py-3 border-b">
          <div>
            <div class="text-subtitle-1 font-weight-semibold text-high-emphasis">
              Chi tiết phiên #{{ selectedRun.id }}
            </div>
            <div class="d-flex align-center gap-2 mt-1">
              <VChip
                size="x-small"
                :color="selectedRun.status_color"
                variant="tonal"
              >
                {{ selectedRun.status_label }}
              </VChip>
              <VChip
                size="x-small"
                :color="selectedRun.is_sandbox ? 'warning' : (selectedRun.is_shadow ? 'info' : 'success')"
                variant="tonal"
              >
                {{ selectedRun.is_sandbox ? 'Sandbox' : (selectedRun.is_shadow ? 'Shadow' : 'Live') }}
              </VChip>
              <span class="text-caption text-medium-emphasis">
                {{ selectedRun.workflow_version > 0 ? `v${selectedRun.workflow_version}` : 'Bản nháp' }}
              </span>
            </div>
          </div>

          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="detailOpen = false"
          />
        </div>

        <div class="flex-grow-1 overflow-y-auto pa-4 d-flex flex-column gap-4">
          <div class="d-flex flex-wrap gap-2">
            <VBtn
              size="small"
              color="primary"
              prepend-icon="tabler-player-play"
              @click="replayOnCanvas(selectedRun)"
            >
              Replay trên Canvas
            </VBtn>

            <template v-if="selectedRun.status === 'waiting_approval'">
              <VBtn
                size="small"
                color="success"
                variant="flat"
                @click="handleApprove(selectedRun, 'approved')"
              >
                Duyệt
              </VBtn>
              <VBtn
                size="small"
                color="error"
                variant="tonal"
                @click="handleApprove(selectedRun, 'rejected')"
              >
                Từ chối
              </VBtn>
            </template>
          </div>

          <VAlert
            v-if="selectedRun.last_error"
            color="error"
            variant="tonal"
            density="compact"
            class="text-caption"
          >
            {{ selectedRun.last_error }}
          </VAlert>

          <div>
            <div class="text-subtitle-2 font-weight-semibold mb-2">
              Timeline các bước ({{ selectedRun.steps?.length || 0 }})
            </div>

            <div class="d-flex flex-column gap-2">
              <VCard
                v-for="step in selectedRun.steps || []"
                :key="step.id"
                variant="outlined"
              >
                <VCardText class="pa-3">
                  <div class="d-flex align-center justify-space-between gap-2 mb-1">
                    <span class="text-body-2 font-weight-semibold">
                      #{{ step.step_no }} • {{ getWorkflowNodeMeta(step.node_type).shortLabel }}
                    </span>
                    <VChip
                      size="x-small"
                      :color="step.status === 'failed' ? 'error' : (step.status === 'paused' ? 'warning' : 'success')"
                      variant="tonal"
                    >
                      {{ getAiWorkflowStepStatusLabel(step.status) }} • {{ step.duration_ms }}ms
                    </VChip>
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    <code>{{ step.node_id }}</code>
                    <span v-if="step.edge_handle_taken"> → <strong>{{ step.edge_handle_taken }}</strong></span>
                  </div>
                  <div
                    v-if="step.error_message"
                    class="text-caption text-error mt-1"
                  >
                    {{ step.error_message }}
                  </div>
                  <pre
                    v-if="step.output_json && Object.keys(step.output_json).length"
                    class="wf-run-json mt-2 pa-2 rounded text-caption"
                  >{{ JSON.stringify(step.output_json, null, 2) }}</pre>
                </VCardText>
              </VCard>
            </div>
          </div>

          <div>
            <div class="text-subtitle-2 font-weight-semibold mb-2">
              Bộ nhớ `state_json`
            </div>
            <pre class="wf-run-json pa-3 rounded text-caption">{{ JSON.stringify(selectedRun.state_json || {}, null, 2) }}</pre>
          </div>
        </div>
      </div>
    </VNavigationDrawer>
  </div>
</template>

<style scoped>
.wf-run-json {
  overflow-x: auto;
  background-color: rgba(var(--v-theme-on-surface), 0.05);
  font-family: monospace;
  font-size: 11px;
  line-height: 1.45;
  margin-block: 0;
  white-space: pre-wrap;
}
</style>
