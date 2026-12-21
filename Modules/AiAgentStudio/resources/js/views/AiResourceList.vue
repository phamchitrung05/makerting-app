<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Quản lý Nguồn dữ liệu / Resources
  (`AiResourceList.vue`).
  =====================================================================

  Hiển thị tập trung toàn bộ `QueryableEntity` do các module đăng ký
  cho bộ Generic Tool (`studio.query_data`, `studio.aggregate_data`,
  `studio.list_resources`, `studio.describe_resource`), kèm KPI tổng quan,
  bộ lọc theo từ khóa / Module / hỗ trợ lọc động (`Typed / Aggregate`),
  danh sách Agent đang được cấp và dialog chạy thử chỉ đọc (`Preview`).
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiResourcePreviewDialog from '../components/dialogs/AiResourcePreviewDialog.vue'
import { aiAgentApi } from '../services/aiAgentApi'
import { useAiAgentsStore } from '../stores/aiAgents'

const router = useRouter()
const agentStore = useAiAgentsStore()
const snackbar = useSnackbar()

const searchQuery = shallowRef('')
const moduleFilter = shallowRef('')
const capabilityFilter = shallowRef('')
const previewOpen = shallowRef(false)
const selectedResource = ref(null)
const agentsList = ref([])
const loadingBindings = shallowRef(false)

const headers = [
  { title: 'Tên & Mã Resource', key: 'label', sortable: true },
  { title: 'Module', key: 'module', sortable: true, width: '130px' },
  { title: 'Năng lực Generic Tool', key: 'operations', sortable: false, width: '190px' },
  { title: 'Trường & Toán tử', key: 'fields', sortable: false },
  { title: 'Quyền Spatie', key: 'required_permission', sortable: true, width: '150px' },
  { title: 'Agent đang cấp', key: 'used_by', sortable: false, width: '200px' },
  { title: 'Thử nghiệm', key: 'actions', sortable: false, align: 'end', width: '100px' },
]

const capabilityOptions = [
  { value: '', label: 'Tất cả năng lực' },
  { value: 'typed', label: 'Hỗ trợ lọc op (Typed)' },
  { value: 'aggregate', label: 'Hỗ trợ Aggregate' },
  { value: 'legacy', label: 'Chỉ query cơ bản' },
]

const moduleFilterOptions = computed(() => {
  const uniqueModules = Array.from(
    new Set(agentStore.queryEntities.map(e => e.module).filter(Boolean)),
  ).sort()

  return [
    { value: '', label: 'Tất cả Module' },
    ...uniqueModules.map(mod => ({ value: mod, label: mod })),
  ]
})

const agentsByEntityKey = computed(() => {
  const map = {}
  for (const agent of agentsList.value) {
    const keys = Array.isArray(agent?.allowed_query_entities_json) ? agent.allowed_query_entities_json : []
    for (const entityKey of keys) {
      const clean = String(entityKey || '').trim().toLowerCase()
      if (!clean)
        continue
      if (!map[clean])
        map[clean] = []
      map[clean].push(agent)
    }
  }

  return map
})

const filteredResources = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()

  return agentStore.queryEntities.filter(res => {
    if (moduleFilter.value && res.module !== moduleFilter.value)
      return false

    if (capabilityFilter.value === 'typed' && !res.supports_typed)
      return false

    if (capabilityFilter.value === 'aggregate' && !res.supports_aggregate)
      return false

    if (capabilityFilter.value === 'legacy' && res.supports_typed)
      return false

    if (!q)
      return true

    return [res.label, res.entity, res.module, res.description, res.required_permission]
      .filter(Boolean)
      .some(val => String(val).toLowerCase().includes(q))
  })
})

const kpiSummary = computed(() => {
  const list = agentStore.queryEntities
  const total = list.length
  const typedCount = list.filter(e => Boolean(e.supports_typed)).length
  const aggregateCount = list.filter(e => Boolean(e.supports_aggregate)).length
  const modulesCount = new Set(list.map(e => e.module).filter(Boolean)).size

  return { total, typedCount, aggregateCount, modulesCount }
})

function countFields(res) {
  return res?.fields && typeof res.fields === 'object' ? Object.keys(res.fields).length : 0
}

function opCount(res) {
  if (!res?.field_definitions || typeof res.field_definitions !== 'object')
    return 0

  let total = 0
  for (const def of Object.values(res.field_definitions)) {
    if (Array.isArray(def?.filter_ops) && def.filter_ops.length)
      total++
  }

  return total
}

async function refreshAll(force = true) {
  loadingBindings.value = true
  try {
    const [, agentsRes] = await Promise.all([
      agentStore.fetchMeta(force),
      aiAgentApi.list({ itemsPerPage: 100 }),
    ])

    agentsList.value = Array.isArray(agentsRes?.items) ? agentsRes.items : []
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được danh sách Nguồn dữ liệu')
  } finally {
    loadingBindings.value = false
  }
}

function openPreview(resource) {
  selectedResource.value = resource
  previewOpen.value = true
}

function goToAgent(agentId) {
  router.push({ name: 'admin-ai-agent-studio-agents-edit-id', params: { id: agentId } })
}

onMounted(() => {
  refreshAll(true)
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-5">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Nguồn dữ liệu
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Danh mục Resource (Queryable Entities) do các module đăng ký cho bộ Generic Tool và công cụ chạy thử chỉ đọc
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="agentStore.loadingMeta || loadingBindings"
          @click="refreshAll(true)"
        >
          Làm mới
        </VBtn>
      </div>
    </div>

    <!-- KPI Cards -->
    <VRow class="mb-5">
      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Tổng Nguồn dữ liệu
              </div>
              <div class="text-h4 font-weight-semibold mt-1">
                {{ kpiSummary.total }}
              </div>
            </div>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-database" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Hỗ trợ lọc op (Typed)
              </div>
              <div class="text-h4 font-weight-semibold text-info mt-1">
                {{ kpiSummary.typedCount }}
              </div>
            </div>
            <VAvatar
              color="info"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-filter" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Hỗ trợ Aggregate SQL
              </div>
              <div class="text-h4 font-weight-semibold text-success mt-1">
                {{ kpiSummary.aggregateCount }}
              </div>
            </div>
            <VAvatar
              color="success"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-chart-bar" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Module cung cấp
              </div>
              <div class="text-h4 font-weight-semibold text-warning mt-1">
                {{ kpiSummary.modulesCount }}
              </div>
            </div>
            <VAvatar
              color="warning"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-puzzle" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <VCard>
      <VCardText>
        <VRow align="center">
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm tên nguồn dữ liệu, mã entity hoặc mô tả..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="4"
          >
            <AppSelect
              v-model="moduleFilter"
              :items="moduleFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Lọc theo Module"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppSelect
              v-model="capabilityFilter"
              :items="capabilityOptions"
              item-title="label"
              item-value="value"
              placeholder="Năng lực"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VDataTable
        :headers="headers"
        :items="filteredResources"
        :loading="agentStore.loadingMeta || loadingBindings"
        item-value="entity"
        :items-per-page="20"
      >
        <template #item.label="{ item }">
          <div class="py-2">
            <div
              class="text-body-1 font-weight-medium text-high-emphasis cursor-pointer"
              @click="openPreview(item)"
            >
              {{ item.label }}
            </div>
            <div class="text-caption text-medium-emphasis">
              <code>{{ item.entity }}</code> · Tối đa {{ item.max_page_size || 20 }} dòng/trang
            </div>
          </div>
        </template>

        <template #item.module="{ item }">
          <VChip
            size="small"
            variant="tonal"
            color="primary"
          >
            {{ item.module }}
          </VChip>
        </template>

        <template #item.operations="{ item }">
          <div class="d-flex flex-wrap gap-1 py-2">
            <VChip
              v-for="op in (item.operations || ['query'])"
              :key="op"
              size="x-small"
              variant="tonal"
              :color="op === 'query' ? 'info' : 'success'"
            >
              {{ op }}
            </VChip>
            <VChip
              v-if="item.supports_typed"
              size="x-small"
              variant="outlined"
              color="primary"
            >
              typed op
            </VChip>
          </div>
        </template>

        <template #item.fields="{ item }">
          <div class="text-body-2 py-2">
            <div class="text-high-emphasis">
              {{ item.description }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ countFields(item) }} trường
              <span v-if="item.supports_typed"> · {{ opCount(item) }} trường lọc op</span>
              <span v-if="Array.isArray(item.group_by) && item.group_by.length">
                · group_by: {{ item.group_by.join(', ') }}
              </span>
            </div>
          </div>
        </template>

        <template #item.required_permission="{ item }">
          <VChip
            v-if="item.required_permission"
            size="small"
            variant="tonal"
            color="warning"
          >
            {{ item.required_permission }}
          </VChip>
          <span
            v-else
            class="text-caption text-medium-emphasis"
          >
            Mở mặc định
          </span>
        </template>

        <template #item.used_by="{ item }">
          <div class="d-flex flex-wrap gap-1 py-1">
            <VChip
              v-for="agent in (agentsByEntityKey[item.entity] || [])"
              :key="agent.id"
              size="x-small"
              color="success"
              variant="tonal"
              class="cursor-pointer"
              @click="goToAgent(agent.id)"
            >
              {{ agent.name }}
            </VChip>
            <span
              v-if="!(agentsByEntityKey[item.entity] || []).length"
              class="text-caption text-disabled"
            >
              Chưa cấp Agent
            </span>
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end">
            <VBtn
              size="small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-player-play"
              @click="openPreview(item)"
            >
              Thử
            </VBtn>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Không tìm thấy Nguồn dữ liệu nào phù hợp bộ lọc.
          </div>
        </template>
      </VDataTable>
    </VCard>

    <AiResourcePreviewDialog
      v-model="previewOpen"
      :resource="selectedResource"
      :agents="agentsList"
    />
  </div>
</template>
