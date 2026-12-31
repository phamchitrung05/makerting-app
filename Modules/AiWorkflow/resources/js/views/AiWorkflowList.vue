<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình danh sách & quản trị Quy trình Workflow (`AiWorkflowList`).
  =====================================================================
  Gồm:
  - Hàng thẻ thống kê `CoreMetricRow` (Tổng quy trình, Đã xuất bản, Bản nháp, Phiên đang chờ khách).
  - Bộ lọc đa tiêu chí & ẩn/hiện cột qua `useCoreTable` + `CoreTableToolbar`.
  - Bảng `VDataTableServer` hỗ trợ bật/tắt 1 chạm, mở Canvas, nhân bản,
  xem lịch sử phiên bản / rollback, lưu trữ và xóa quy trình.
  - Khởi tạo quy trình từ kho 3 mẫu Malibu Print trong 2 cú click.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import CoreMetricRow from '@modules/Core/resources/js/components/CoreMetricRow.vue'
import CoreTableToolbar from '@modules/Core/resources/js/components/CoreTableToolbar.vue'
import { useCoreTable } from '@modules/Core/resources/js/composables/useCoreTable'
import AiWorkflowDeleteDialog from '../components/dialogs/AiWorkflowDeleteDialog.vue'
import AiWorkflowTemplatePickerDialog from '../components/dialogs/AiWorkflowTemplatePickerDialog.vue'
import AiWorkflowVersionsDialog from '../components/dialogs/AiWorkflowVersionsDialog.vue'
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import {
  AI_WORKFLOW_LIST_HEADERS,
  getWorkflowScopeMeta,
  getWorkflowStatusMeta,
  getWorkflowTriggerMeta,
  summarizeWorkflowGraph,
} from '../utils/aiWorkflowMeta'

defineOptions({ name: 'AiWorkflowList' })

const router = useRouter()
const snackbar = useSnackbar()
const store = useAiWorkflowStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const {
  searchQuery,
  filters,
  schemaFilters,
  bulkActions,
  selectedIds,
  bulkRunning,
  allColumns,
  visibleColumnKeys,
  visibleHeaders,
  activeFilterCount,
  clearSelection,
  executeBulkAction,
  applyFilters,
  setFilter,
  resetFilters: resetCoreFilters,
  buildFilterParams,
  toggleColumn,
  resetColumns,
} = useCoreTable({
  scope: 'ai_workflow',
  defaultHeaders: AI_WORKFLOW_LIST_HEADERS,
})

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'updated_at', order: 'desc' }],
})

const templateDialogOpen = shallowRef(false)
const versionsDialogOpen = shallowRef(false)
const targetVersionWorkflow = ref(null)
const deleteDialogOpen = shallowRef(false)
const deleteDialogMode = shallowRef('delete')
const targetDeleteWorkflow = ref(null)

let listController = null
let searchTimer = null

const activeMetricKey = computed(() => filters.value.status || 'all')

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng quy trình',
    value: store.statusCounts.all,
    caption: 'Toàn bộ quy trình trong xưởng',
    icon: 'tabler-binary-tree-2',
    color: 'primary',
  },
  {
    key: 'published',
    label: 'Đang chạy (Published)',
    value: store.statusCounts.published,
    caption: 'Đã khóa snapshot phiên bản',
    icon: 'tabler-circle-check',
    color: 'success',
  },
  {
    key: 'draft',
    label: 'Bản nháp',
    value: store.statusCounts.draft,
    caption: 'Đang thiết kế trên Canvas',
    icon: 'tabler-file-pencil',
    color: 'warning',
  },
  {
    key: 'waiting_runs',
    label: 'Phiên đang chờ khách',
    value: store.statusCounts.waiting_runs,
    caption: 'Đang neo chờ thông số / duyệt',
    icon: 'tabler-clock-pause',
    color: 'info',
    clickable: false,
  },
])

async function loadWorkflows() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const sort = tableOptions.value.sortBy?.[0]

  const params = {
    page: tableOptions.value.page,
    itemsPerPage: tableOptions.value.itemsPerPage,
    sortBy: sort?.key || 'updated_at',
    sortDesc: sort ? sort.order === 'desc' : true,
    ...buildFilterParams(),
  }

  try {
    await store.fetchWorkflows(params, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  }
}

function selectMetricCard(cardKey) {
  if (cardKey === 'waiting_runs')
    return

  if (cardKey === 'all') {
    setFilter('status', null)

    return
  }

  setFilter('status', filters.value.status === cardKey ? null : cardKey)
}

function resetFilters() {
  resetCoreFilters()
}

function openTemplatePicker() {
  templateDialogOpen.value = true
}

function goCreatePage() {
  router.push({ name: 'admin-ai-workflow-workflows-create' })
}

function goCanvas(item) {
  if (!item?.id)
    return

  router.push({ name: 'admin-ai-workflow-workflows-id-canvas', params: { id: item.id } })
}

function goRuns(item) {
  if (!item?.id)
    return

  router.push({ name: 'admin-ai-workflow-workflows-id-runs', params: { id: item.id } })
}

function onWorkflowCreated(created) {
  snackbar.success(`Đã khởi tạo quy trình "${created.name}".`)

  if (created?.id)
    goCanvas(created)
  else
    loadWorkflows()
}

async function handleToggleActive(item, nextVal) {
  if (!item?.id || store.mutatingId === item.id)
    return

  try {
    await store.toggleActive(item, nextVal)
    snackbar.success(nextVal ? `Đã bật kích hoạt "${item.name}".` : `Đã tạm tắt "${item.name}".`)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

async function handleDuplicate(item) {
  if (!item?.id || store.mutatingId === item.id)
    return

  try {
    const copy = await store.duplicateWorkflow(item.id)

    snackbar.success(`Đã nhân bản thành "${copy.name}".`)
    await loadWorkflows()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

function openVersionsDialog(item) {
  targetVersionWorkflow.value = item
  versionsDialogOpen.value = true
}

function onVersionsUpdated(updatedWorkflow) {
  if (updatedWorkflow)
    targetVersionWorkflow.value = updatedWorkflow

  loadWorkflows()
}

function openArchiveDialog(item) {
  targetDeleteWorkflow.value = item
  deleteDialogMode.value = 'archive'
  deleteDialogOpen.value = true
}

function openDeleteDialog(item) {
  targetDeleteWorkflow.value = item
  deleteDialogMode.value = 'delete'
  deleteDialogOpen.value = true
}

function onDeleteOrArchiveCompleted({ mode }) {
  snackbar.success(mode === 'archive' ? 'Đã chuyển quy trình vào Lưu trữ.' : 'Đã xóa quy trình Workflow.')
  loadWorkflows()
}

watch(searchQuery, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    tableOptions.value.page = 1
    loadWorkflows()
  }, 320)
})

watch(filters, () => {
  tableOptions.value.page = 1
  loadWorkflows()
}, { deep: true })

onMounted(() => {
  ensureSiteDateFormat()
  store.fetchCatalog().catch(() => null)
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  if (listController)
    listController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-space-between align-center gap-4 mb-6">
      <div>
        <h4 class="text-h4 font-weight-medium mb-1">
          Quy trình Workflow (AI Canvas)
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Điều phối AI Agent trên đường ray PHP kỷ luật: gom thông số, khóa giá DB, tự nhắc khách và né khung giờ đêm
        </div>
      </div>

      <div class="d-flex flex-wrap align-center gap-3">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-layout-grid"
          @click="goCreatePage"
        >
          Kho mẫu quy trình
        </VBtn>

        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openTemplatePicker"
        >
          Tạo quy trình mới
        </VBtn>
      </div>
    </div>

    <!-- Hàng thẻ KPI -->
    <CoreMetricRow
      :cards="kpiCards"
      :active-key="activeMetricKey"
      @select="selectMetricCard"
    />

    <!-- Bảng danh sách chuẩn CoreTable -->
    <VCard>
      <CoreTableToolbar
        v-model:search="searchQuery"
        search-placeholder="Tìm tên quy trình, mã code hoặc mô tả..."
        search-min-width="280px"
        search-max-width="460px"
        :filters="filters"
        :filter-schemas="schemaFilters"
        :active-filter-count="activeFilterCount"
        :columns="allColumns"
        :visible-column-keys="visibleColumnKeys"
        :selected-ids="selectedIds"
        :bulk-actions="bulkActions"
        :bulk-running="bulkRunning"
        :bulk-execute="executeBulkAction"
        @apply-filters="applyFilters"
        @reset-filters="resetFilters"
        @toggle-column="toggleColumn"
        @reset-columns="resetColumns"
        @clear-selection="clearSelection"
      />

      <VDivider />

      <VDataTableServer
        v-model:items-per-page="tableOptions.itemsPerPage"
        v-model:page="tableOptions.page"
        v-model:sort-by="tableOptions.sortBy"
        :headers="visibleHeaders"
        :items="store.items"
        :items-length="store.total"
        :loading="store.loading"
        item-value="id"
        class="text-no-wrap"
        @update:options="() => loadWorkflows()"
      >
        <template #item.name="{ item }">
          <div class="py-2">
            <div class="d-flex align-center gap-2">
              <a
                href="javascript:void(0)"
                class="text-body-1 font-weight-semibold text-primary text-decoration-none"
                @click="goCanvas(item)"
              >
                {{ item.name }}
              </a>

              <VChip
                v-if="item.is_system"
                size="x-small"
                color="info"
                variant="tonal"
              >
                Hệ thống
              </VChip>
            </div>

            <div class="d-flex align-center gap-2 mt-1">
              <code class="text-caption text-medium-emphasis">{{ item.code }}</code>
              <span
                v-if="item.description"
                class="text-caption text-disabled text-truncate"
                style="max-inline-size: 280px;"
              >
                • {{ item.description }}
              </span>
            </div>
          </div>
        </template>

        <template #item.module_scope="{ item }">
          <VChip
            size="small"
            :color="getWorkflowScopeMeta(item.module_scope).color"
            variant="tonal"
          >
            <VIcon
              :icon="getWorkflowScopeMeta(item.module_scope).icon"
              size="15"
              start
            />
            {{ getWorkflowScopeMeta(item.module_scope).label }}
          </VChip>
        </template>

        <template #item.trigger_type="{ item }">
          <VChip
            size="small"
            :color="getWorkflowTriggerMeta(item.trigger_type, store.catalog.triggers).color"
            variant="tonal"
          >
            <VIcon
              :icon="getWorkflowTriggerMeta(item.trigger_type, store.catalog.triggers).icon"
              size="15"
              start
            />
            {{ getWorkflowTriggerMeta(item.trigger_type, store.catalog.triggers).label }}
          </VChip>
        </template>

        <template #item.schedule_summary="{ item }">
          <div
            v-if="item.schedule_summary"
            class="py-2 text-body-2"
          >
            <div class="text-high-emphasis">
              {{ item.schedule_summary.label }}
            </div>
            <div
              v-if="item.schedule_summary.next_run_at"
              class="text-caption text-medium-emphasis"
            >
              Lần tới: {{ formatDateTime(item.schedule_summary.next_run_at, '—') }}
            </div>
            <VChip
              v-if="item.schedule_summary.last_slot"
              size="x-small"
              variant="tonal"
              :color="item.schedule_summary.last_slot.status_color"
              :title="item.schedule_summary.last_slot.error || undefined"
            >
              Lần trước: {{ item.schedule_summary.last_slot.status_label }}
            </VChip>
          </div>
          <span
            v-else
            class="text-disabled"
          >—</span>
        </template>

        <template #item.graph_summary="{ item }">
          <div class="d-flex align-center gap-2">
            <span class="text-body-2 font-weight-medium text-high-emphasis">
              {{ summarizeWorkflowGraph(item.graph_json).nodesCount }} node
            </span>
            <span class="text-caption text-medium-emphasis">
              ({{ summarizeWorkflowGraph(item.graph_json).edgesCount }} dây)
            </span>
            <VChip
              v-if="summarizeWorkflowGraph(item.graph_json).aiNodes > 0"
              size="x-small"
              color="success"
              variant="tonal"
            >
              {{ summarizeWorkflowGraph(item.graph_json).aiNodes }} AI
            </VChip>
            <VChip
              v-if="summarizeWorkflowGraph(item.graph_json).pauseNodes > 0"
              size="x-small"
              color="warning"
              variant="tonal"
            >
              {{ summarizeWorkflowGraph(item.graph_json).pauseNodes }} Chờ
            </VChip>
          </div>
        </template>

        <template #item.status="{ item }">
          <div class="d-flex align-center gap-2">
            <VChip
              size="small"
              :color="getWorkflowStatusMeta(item.status).color"
              variant="tonal"
            >
              <VIcon
                :icon="getWorkflowStatusMeta(item.status).icon"
                size="14"
                start
              />
              {{ item.status_label || getWorkflowStatusMeta(item.status).label }}
            </VChip>

            <VChip
              v-if="item.published_version"
              size="x-small"
              color="primary"
              variant="outlined"
              class="cursor-pointer"
              title="Xem lịch sử phiên bản"
              @click="openVersionsDialog(item)"
            >
              v{{ item.published_version }}
            </VChip>
          </div>
        </template>

        <template #item.waiting_runs_count="{ item }">
          <VChip
            size="small"
            :color="Number(item.waiting_runs_count || 0) > 0 ? 'warning' : 'secondary'"
            variant="tonal"
            class="cursor-pointer"
            title="Xem các phiên chạy"
            @click="goRuns(item)"
          >
            {{ item.waiting_runs_count || 0 }} chờ / {{ item.runs_count || 0 }} phiên
          </VChip>
        </template>

        <template #item.is_active="{ item }">
          <div class="d-flex justify-center">
            <VSwitch
              :model-value="Boolean(item.is_active)"
              color="success"
              density="compact"
              hide-details
              :loading="store.mutatingId === item.id"
              :disabled="store.mutatingId === item.id"
              @update:model-value="val => handleToggleActive(item, val)"
            />
          </div>
        </template>

        <template #item.updated_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDateTime(item.updated_at, '—') }}
          </span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex align-center justify-end gap-1">
            <VBtn
              icon="tabler-sitemap"
              variant="text"
              color="primary"
              size="small"
              title="Mở bảng vẽ Canvas"
              @click="goCanvas(item)"
            />

            <VBtn
              icon="tabler-history"
              variant="text"
              color="secondary"
              size="small"
              title="Phiên bản & Xuất bản"
              @click="openVersionsDialog(item)"
            />

            <VBtn
              icon="tabler-copy"
              variant="text"
              color="secondary"
              size="small"
              :loading="store.mutatingId === item.id"
              title="Nhân bản quy trình"
              @click="handleDuplicate(item)"
            />

            <VMenu location="bottom end">
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  icon="tabler-dots-vertical"
                  variant="text"
                  color="secondary"
                  size="small"
                />
              </template>

              <VList density="compact">
                <VListItem
                  prepend-icon="tabler-player-play"
                  title="Giám sát phiên chạy"
                  @click="goRuns(item)"
                />

                <VListItem
                  v-if="item.status !== 'archived'"
                  prepend-icon="tabler-archive"
                  title="Chuyển vào Lưu trữ"
                  @click="openArchiveDialog(item)"
                />

                <VListItem
                  prepend-icon="tabler-trash"
                  title="Xóa quy trình"
                  :disabled="Boolean(item.is_system)"
                  class="text-error"
                  @click="openDeleteDialog(item)"
                />
              </VList>
            </VMenu>
          </div>
        </template>

        <template #no-data>
          <div class="py-10 text-center">
            <VAvatar
              color="primary"
              variant="tonal"
              size="52"
              class="mb-3"
            >
              <VIcon
                icon="tabler-binary-tree-2"
                size="26"
              />
            </VAvatar>
            <div class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-1">
              Chưa có quy trình Workflow nào
            </div>
            <p class="text-body-2 text-medium-emphasis mb-4">
              Khởi tạo ngay từ mẫu Tư vấn Tem Nhãn, Ly Nhựa hoặc Bảng vẽ trống chỉ với 2 cú click.
            </p>
            <VBtn
              color="primary"
              prepend-icon="tabler-rocket"
              @click="openTemplatePicker"
            >
              Chọn mẫu khởi tạo ngay
            </VBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <AiWorkflowTemplatePickerDialog
      v-model="templateDialogOpen"
      @created="onWorkflowCreated"
    />

    <AiWorkflowVersionsDialog
      v-model="versionsDialogOpen"
      :workflow="targetVersionWorkflow"
      @updated="onVersionsUpdated"
    />

    <AiWorkflowDeleteDialog
      v-model="deleteDialogOpen"
      :workflow="targetDeleteWorkflow"
      :mode="deleteDialogMode"
      @completed="onDeleteOrArchiveCompleted"
    />
  </div>
</template>
