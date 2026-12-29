<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang danh sách tiến trình nền (system_task_runs).
  =====================================================================
  - DataTable phân trang + filter status/module/task_type + search.
  - Dùng từ điển tĩnh trong utils/taskRunUi.js và mở TaskRunDetailDialog.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import TaskRunDetailDialog from '../../components/dialogs/TaskRunDetailDialog.vue'
import { taskCenterApi } from '../../services/taskCenterApi'
import {
  TASK_STATUS_OPTIONS,
  canCancelTask,
  formatTaskTime,
  getTaskStatusMeta,
} from '../../utils/taskRunUi'

definePage({ meta: { layout: 'default' } })

const loading = ref(false)
const items = ref([])
const total = ref(0)
const options = ref({ page: 1, itemsPerPage: 15 })
// eslint-disable-next-line camelcase
const filters = ref({ status: '', module: '', task_type: '', search: '' })

const detailOpen = ref(false)
const selectedTaskId = ref(null)
const selectedTask = ref(null)

const headers = [
  { title: 'Tiêu đề', key: 'title' },
  { title: 'Module', key: 'module' },
  { title: 'Loại', key: 'task_type' },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Tiến độ', key: 'progress', sortable: false },
  { title: 'Thời gian', key: 'created_at', sortable: false },
  { title: '', key: 'actions', sortable: false, align: 'end' },
]

async function load() {
  loading.value = true
  try {
    const res = await taskCenterApi.tasks({
      ...filters.value,
      page: options.value.page,
      per_page: options.value.itemsPerPage, // eslint-disable-line camelcase
    })

    items.value = res.items || []
    total.value = res.itemsLength || 0
  } finally {
    loading.value = false
  }
}

function openDetail(item) {
  selectedTask.value = item
  selectedTaskId.value = item.id
  detailOpen.value = true
}

function handleSyncedTask(updated) {
  if (!updated?.id)
    return

  const idx = items.value.findIndex(item => item.id === updated.id)
  if (idx === -1)
    return

  const next = [...items.value]

  next[idx] = {
    ...next[idx],
    status: updated.status ?? next[idx].status,
    progress: updated.progress ?? next[idx].progress,
    meta: updated.meta ?? next[idx].meta,
    error_code: updated.error_code ?? next[idx].error_code,
    error_message: updated.error_message ?? next[idx].error_message,
    started_at: updated.started_at ?? next[idx].started_at,
    completed_at: updated.completed_at ?? next[idx].completed_at,
  }
  items.value = next
}

async function cancel(t) {
  await taskCenterApi.cancelTask(t.id)
  load()
}

load()
</script>

<template>
  <div>
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Tiến trình nền
        </h4>
        <div class="text-body-1">
          Theo dõi mọi tác vụ chạy ngầm của hệ thống
        </div>
      </div>
    </div>

    <VCard class="mb-6">
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            sm="3"
          >
            <AppTextField
              v-model="filters.search"
              placeholder="Tìm theo tiêu đề..."
              clearable
              @update:model-value="load"
            />
          </VCol>
          <VCol
            cols="12"
            sm="3"
          >
            <AppSelect
              v-model="filters.status"
              :items="TASK_STATUS_OPTIONS"
              label="Trạng thái"
              clearable
              @update:model-value="load"
            />
          </VCol>
          <VCol
            cols="12"
            sm="3"
          >
            <AppTextField
              v-model="filters.module"
              label="Module"
              clearable
              @update:model-value="load"
            />
          </VCol>
          <VCol
            cols="12"
            sm="3"
          >
            <AppTextField
              v-model="filters.task_type"
              label="Loại tác vụ"
              clearable
              @update:model-value="load"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDataTableServer
        v-model:options="options"
        :headers="headers"
        :items="items"
        :items-length="total"
        :loading="loading"
        @update:options="load"
      >
        <template #item.progress="{ item }">
          <div
            class="d-flex align-center gap-2"
            style="min-width:120px;"
          >
            <VProgressLinear
              :model-value="item.progress"
              :color="getTaskStatusMeta(item.status).color"
              height="6"
              rounded
              class="flex-1"
            />
            <span class="text-caption">{{ item.progress }}%</span>
          </div>
        </template>
        <template #item.status="{ item }">
          <VChip
            size="small"
            :color="getTaskStatusMeta(item.status).color"
            variant="tonal"
            label
          >
            {{ getTaskStatusMeta(item.status).label }}
          </VChip>
        </template>
        <template #item.created_at="{ item }">
          <span class="text-caption">{{ formatTaskTime(item.created_at) }}</span>
        </template>
        <template #item.actions="{ item }">
          <div class="d-flex align-center justify-end gap-1">
            <VBtn
              icon
              size="x-small"
              variant="text"
              color="primary"
              aria-label="Xem chi tiết"
              @click="openDetail(item)"
            >
              <VIcon
                icon="tabler-eye"
                size="16"
              />
            </VBtn>
            <VBtn
              v-if="canCancelTask(item)"
              icon
              size="x-small"
              variant="text"
              color="error"
              aria-label="Hủy tiến trình"
              @click="cancel(item)"
            >
              <VIcon
                icon="tabler-x"
                size="16"
              />
            </VBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <TaskRunDetailDialog
      v-model="detailOpen"
      :task-id="selectedTaskId"
      :initial-task="selectedTask"
      @cancelled="load"
      @synced="handleSyncedTask"
    />
  </div>
</template>
