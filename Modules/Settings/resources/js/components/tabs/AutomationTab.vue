<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Tự động hóa" trong Cài đặt chung.
  =====================================================================
  - Tự động đọc danh mục Artisan Command, Queue Job/Worker, Scheduler và
  TaskRunAdapterContract theo từng Module qua API:
  GET /api/v1/admin/settings/automation/catalog
  - Hiển thị mỗi Module thành 1 panel riêng kèm toàn bộ Command & Job.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref } from 'vue'
import { $api, firstErrorMessage } from '@/utils/api'

const loading = ref(false)
const errorMessage = ref('')
const search = ref('')
const copiedText = ref('')
const showCopySnack = ref(false)

const catalog = ref({
  summary: {
    total_modules: 0,
    total_commands: 0,
    total_jobs: 0,
    queue_connection: 'database',
    pending_queue_jobs: 0,
    failed_queue_jobs: 0,
    queue_breakdown: {},
  },
  architecture: {
    has_shared_worker_contract: false,
    has_task_ui_contract: true,
    summary: '',
  },
  modules: [],
})

const filteredModules = computed(() => {
  const q = search.value.trim().toLowerCase()
  const modules = Array.isArray(catalog.value?.modules) ? catalog.value.modules : []
  if (!q)
    return modules

  return modules
    .map(mod => {
      const moduleMatch = mod.module.toLowerCase().includes(q)
        || (mod.label || '').toLowerCase().includes(q)

      if (moduleMatch)
        return mod

      const commands = (mod.commands || []).filter(cmd =>
        cmd.name.toLowerCase().includes(q)
        || (cmd.cli || '').toLowerCase().includes(q)
        || (cmd.description || '').toLowerCase().includes(q),
      )

      const jobs = (mod.jobs || []).filter(job =>
        job.short_name.toLowerCase().includes(q)
        || (job.queue || '').toLowerCase().includes(q)
        || (job.description || '').toLowerCase().includes(q),
      )

      if (commands.length === 0 && jobs.length === 0)
        return null

      return {
        ...mod,
        commands,
        jobs,
      }
    })
    .filter(Boolean)
})

async function loadCatalog() {
  loading.value = true
  errorMessage.value = ''

  try {
    const res = await $api('/v1/admin/settings/automation/catalog')
    if (res)
      catalog.value = res
  }
  catch (error) {
    errorMessage.value = firstErrorMessage(error) || 'Không tải được danh sách tác vụ tự động hóa.'
  }
  finally {
    loading.value = false
  }
}

async function copyCommand(text) {
  try {
    await navigator.clipboard.writeText(text)
    copiedText.value = text
    showCopySnack.value = true
  }
  catch {
    copiedText.value = text
  }
}

onMounted(() => {
  loadCatalog()
})
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <VCard
      title="Tổng quan Worker, Job & Cron Command"
      subtitle="Quét trực tiếp các Artisan Command, Queue Job (ShouldQueue) và lịch chạy của từng module trong hệ thống."
      :loading="loading"
    >
      <VCardText class="d-flex flex-column gap-4">
        <VRow>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border text-center">
              <div class="text-caption text-medium-emphasis">
                Module có tác vụ
              </div>
              <div class="text-h5 font-weight-bold mt-1">
                {{ catalog.summary.total_modules }}
              </div>
            </div>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border text-center">
              <div class="text-caption text-medium-emphasis">
                Artisan Commands
              </div>
              <div class="text-h5 font-weight-bold text-primary mt-1">
                {{ catalog.summary.total_commands }}
              </div>
            </div>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border text-center">
              <div class="text-caption text-medium-emphasis">
                Queue Jobs / Workers
              </div>
              <div class="text-h5 font-weight-bold text-info mt-1">
                {{ catalog.summary.total_jobs }}
              </div>
            </div>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border text-center">
              <div class="text-caption text-medium-emphasis">
                Queue ({{ catalog.summary.queue_connection }})
              </div>
              <div class="text-body-1 font-weight-bold mt-2">
                <span>{{ catalog.summary.pending_queue_jobs }} chờ</span>
                <span class="mx-1">·</span>
                <span :class="catalog.summary.failed_queue_jobs > 0 ? 'text-error' : 'text-success'">
                  {{ catalog.summary.failed_queue_jobs }} lỗi
                </span>
              </div>
            </div>
          </VCol>
        </VRow>

        <VAlert
          v-if="catalog.architecture.summary"
          type="info"
          variant="tonal"
          icon="tabler-hierarchy-2"
        >
          <div class="font-weight-medium mb-1">
            Kiến trúc đăng ký Worker hiện tại
          </div>
          <div class="text-body-2">
            {{ catalog.architecture.summary }}
          </div>
        </VAlert>

        <VAlert
          v-if="errorMessage"
          type="error"
          variant="tonal"
          closable
          @click:close="errorMessage = ''"
        >
          {{ errorMessage }}
        </VAlert>

        <div class="d-flex align-center flex-wrap gap-3">
          <AppTextField
            v-model="search"
            placeholder="Tìm theo tên module, command, job hoặc queue..."
            prepend-inner-icon="tabler-search"
            hide-details
            class="flex-grow-1"
          />
          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-refresh"
            :loading="loading"
            @click="loadCatalog"
          >
            Quét lại
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <VAlert
      v-if="!loading && filteredModules.length === 0"
      type="info"
      variant="tonal"
    >
      Không tìm thấy module hoặc command/worker phù hợp với từ khóa lọc.
    </VAlert>

    <VCard
      v-for="mod in filteredModules"
      :key="mod.module"
    >
      <VCardItem>
        <template #prepend>
          <VAvatar
            :color="mod.has_task_center_contract ? 'primary' : 'secondary'"
            variant="tonal"
            rounded
          >
            <VIcon icon="tabler-box" />
          </VAvatar>
        </template>

        <VCardTitle class="d-flex align-center flex-wrap gap-2">
          <span>Module {{ mod.module }}</span>
          <span class="text-body-2 text-medium-emphasis font-weight-regular">
            ({{ mod.label }})
          </span>
          <VChip
            size="x-small"
            color="primary"
            variant="tonal"
          >
            {{ mod.commands_count }} Command
          </VChip>
          <VChip
            size="x-small"
            color="info"
            variant="tonal"
          >
            {{ mod.jobs_count }} Worker / Job
          </VChip>
          <VChip
            size="x-small"
            :color="mod.has_task_center_contract ? 'success' : 'warning'"
            variant="tonal"
          >
            {{ mod.has_task_center_contract ? 'Có TaskRunAdapterContract' : 'Đăng ký độc lập' }}
          </VChip>
        </VCardTitle>

        <VCardSubtitle>
          {{ mod.registration_note }}
        </VCardSubtitle>
      </VCardItem>

      <VDivider />

      <VCardText class="d-flex flex-column gap-5">
        <div v-if="mod.commands?.length">
          <div class="text-subtitle-2 font-weight-medium mb-2 d-flex align-center gap-2">
            <VIcon
              icon="tabler-terminal-2"
              size="18"
            />
            <span>Artisan Commands & Cron ({{ mod.commands.length }})</span>
          </div>

          <VTable
            density="comfortable"
            class="border rounded"
          >
            <thead>
              <tr>
                <th>Lệnh Artisan</th>
                <th>Mô tả & File</th>
                <th>Lịch chạy</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="cmd in mod.commands"
                :key="cmd.class"
              >
                <td class="py-3">
                  <div class="d-flex align-center gap-2">
                    <code class="text-primary font-weight-medium">{{ cmd.cli }}</code>
                    <VBtn
                      icon="tabler-copy"
                      size="x-small"
                      variant="text"
                      title="Sao chép lệnh"
                      @click="copyCommand(cmd.cli)"
                    />
                  </div>
                  <div class="text-caption text-medium-emphasis mt-1">
                    {{ cmd.signature }}
                  </div>
                </td>
                <td class="py-3">
                  <div class="text-body-2">
                    {{ cmd.description || '—' }}
                  </div>
                  <div class="text-caption text-disabled mt-1">
                    <code>{{ cmd.source_path }}</code>
                  </div>
                </td>
                <td class="py-3">
                  <VChip
                    v-if="cmd.schedule_expression"
                    size="small"
                    color="success"
                    variant="tonal"
                  >
                    Scheduler: {{ cmd.schedule_expression }}
                  </VChip>
                  <VChip
                    v-else
                    size="small"
                    color="secondary"
                    variant="tonal"
                  >
                    Thủ công / Cron VPS
                  </VChip>
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>

        <div v-if="mod.jobs?.length">
          <div class="text-subtitle-2 font-weight-medium mb-2 d-flex align-center gap-2">
            <VIcon
              icon="tabler-cpu"
              size="18"
            />
            <span>Queue Jobs / Workers ({{ mod.jobs.length }})</span>
          </div>

          <VTable
            density="comfortable"
            class="border rounded"
          >
            <thead>
              <tr>
                <th>Job / Worker Class</th>
                <th>Queue & Cấu hình</th>
                <th>Mô tả & Kích hoạt</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="job in mod.jobs"
                :key="job.class"
              >
                <td class="py-3">
                  <div class="font-weight-medium text-body-2">
                    {{ job.short_name }}
                  </div>
                  <div class="text-caption text-disabled mt-1">
                    <code>{{ job.source_path }}</code>
                  </div>
                </td>
                <td class="py-3">
                  <div class="d-flex flex-wrap gap-1 align-center">
                    <VChip
                      size="x-small"
                      color="info"
                      variant="tonal"
                    >
                      queue: {{ job.queue }}
                    </VChip>
                    <VChip
                      size="x-small"
                      color="secondary"
                      variant="tonal"
                    >
                      tries: {{ job.tries }}
                    </VChip>
                    <VChip
                      v-if="job.timeout"
                      size="x-small"
                      color="secondary"
                      variant="tonal"
                    >
                      timeout: {{ job.timeout }}s
                    </VChip>
                  </div>
                </td>
                <td class="py-3">
                  <div class="text-body-2">
                    {{ job.description || '—' }}
                  </div>
                  <div class="mt-1">
                    <VChip
                      v-if="job.schedule_expression"
                      size="x-small"
                      color="success"
                      variant="tonal"
                    >
                      Scheduler: {{ job.schedule_expression }}
                    </VChip>
                    <span
                      v-else
                      class="text-caption text-medium-emphasis"
                    >
                      Dispatch theo sự kiện / API / Command
                    </span>
                  </div>
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>

        <div
          v-if="mod.task_adapters?.length"
          class="d-flex align-center flex-wrap gap-2"
        >
          <span class="text-caption text-medium-emphasis">TaskRunAdapterContract đã đăng ký:</span>
          <VChip
            v-for="adapter in mod.task_adapters"
            :key="adapter.task_type"
            size="x-small"
            color="primary"
            variant="outlined"
          >
            {{ adapter.task_type }} — {{ adapter.label }}
          </VChip>
        </div>
      </VCardText>
    </VCard>

    <VSnackbar
      v-model="showCopySnack"
      color="success"
      location="bottom end"
      timeout="2000"
    >
      Đã sao chép: {{ copiedText }}
    </VSnackbar>
  </div>
</template>
