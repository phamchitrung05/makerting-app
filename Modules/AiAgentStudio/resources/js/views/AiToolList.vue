<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Danh mục Tool AI Agent (`AiToolList.vue`).
  =====================================================================

  Hiển thị toàn bộ Tools đã đăng ký trong `AgentToolRegistry` từ API
  `/api/v1/admin/ai-agent-studio/tools`, kèm 4 thẻ KPI tổng quan, bộ lọc
  theo từ khóa / Module / Quyền Spatie, danh sách Agent đang bật từng Tool
  và dialog xem chi tiết metadata gửi cho LLM.
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiToolDetailDialog from '../components/dialogs/AiToolDetailDialog.vue'
import { aiAgentApi } from '../services/aiAgentApi'
import { useAiAgentsStore } from '../stores/aiAgents'
import {
  IMPACT_LEVEL_FILTER_OPTIONS,
  TOOL_TYPE_FILTER_OPTIONS,
  getImpactLevelMeta,
  getToolTypeMeta,
} from '../utils/aiToolMeta'

const router = useRouter()
const agentStore = useAiAgentsStore()
const snackbar = useSnackbar()

const searchQuery = shallowRef('')
const moduleFilter = shallowRef('')
const typeFilter = shallowRef('')
const impactFilter = shallowRef('')
const permissionFilter = shallowRef('')
const detailOpen = shallowRef(false)
const selectedTool = ref(null)
const agentsList = ref([])
const loadingBindings = shallowRef(false)

const headers = [
  { title: 'Tên & Mã Tool', key: 'label', sortable: true },
  { title: 'Loại / Tác động', key: 'tool_type', sortable: true, width: '165px' },
  { title: 'Module', key: 'module', sortable: true, width: '130px' },
  { title: 'Mô tả chức năng (LLM Schema)', key: 'description', sortable: false },
  { title: 'Quyền Spatie', key: 'required_permission', sortable: true, width: '160px' },
  { title: 'Agent đang bật', key: 'used_by', sortable: false, width: '200px' },
  { title: 'Chi tiết', key: 'actions', sortable: false, align: 'end', width: '80px' },
]

const permissionFilterOptions = [
  { value: '', label: 'Tất cả quyền hạn' },
  { value: 'protected', label: 'Có yêu cầu quyền Spatie' },
  { value: 'open', label: 'Không khóa quyền' },
]

const moduleFilterOptions = computed(() => {
  const uniqueModules = Array.from(
    new Set(agentStore.tools.map(t => t.module).filter(Boolean)),
  ).sort()

  return [
    { value: '', label: 'Tất cả Module' },
    ...uniqueModules.map(mod => ({ value: mod, label: mod })),
  ]
})

const agentsByToolKey = computed(() => {
  const map = {}
  for (const agent of agentsList.value) {
    const keys = Array.isArray(agent?.enabled_tools_json) ? agent.enabled_tools_json : []
    for (const toolKey of keys) {
      if (!map[toolKey])
        map[toolKey] = []
      map[toolKey].push(agent)
    }
  }

  return map
})

const filteredTools = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()

  return agentStore.tools.filter(tool => {
    if (moduleFilter.value && tool.module !== moduleFilter.value)
      return false

    if (typeFilter.value && (tool.tool_type || 'unclassified') !== typeFilter.value)
      return false

    if (impactFilter.value && (tool.impact_level || 'unknown') !== impactFilter.value)
      return false

    if (permissionFilter.value === 'protected' && !tool.required_permission)
      return false

    if (permissionFilter.value === 'open' && tool.required_permission)
      return false

    if (!q)
      return true

    return [tool.label, tool.key, tool.module, tool.description, tool.required_permission]
      .filter(Boolean)
      .some(val => String(val).toLowerCase().includes(q))
  })
})

const kpiSummary = computed(() => {
  const total = agentStore.tools.length
  const modulesCount = new Set(agentStore.tools.map(t => t.module).filter(Boolean)).size
  const protectedCount = agentStore.tools.filter(t => Boolean(t.required_permission)).length
  const usedCount = agentStore.tools.filter(t => (agentsByToolKey.value[t.key] || []).length > 0).length

  const genericCount = agentStore.tools.filter(t => t.tool_type === 'generic').length
  const specificCount = agentStore.tools.filter(t => t.tool_type === 'specific').length
  const integrationCount = agentStore.tools.filter(t => t.tool_type === 'integration').length

  return {
    total,
    modulesCount,
    protectedCount,
    usedCount,
    genericCount,
    specificCount,
    integrationCount,
  }
})

async function refreshAll(force = true) {
  loadingBindings.value = true
  try {
    const [, agentsRes] = await Promise.all([
      agentStore.fetchMeta(force),
      aiAgentApi.list({ itemsPerPage: 100 }),
    ])

    agentsList.value = Array.isArray(agentsRes?.items) ? agentsRes.items : []
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được danh sách Tool')
  } finally {
    loadingBindings.value = false
  }
}

function openDetail(tool) {
  selectedTool.value = tool
  detailOpen.value = true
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
          Tool
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Danh mục công cụ hệ thống (Registry Tools) do các module đăng ký để cấp quyền thực thi cho AI Agent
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
                Tổng Tool hệ thống
              </div>
              <div class="text-h4 font-weight-semibold mt-1">
                {{ kpiSummary.total }}
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ kpiSummary.genericCount }} Generic · {{ kpiSummary.specificCount }} Specific · {{ kpiSummary.integrationCount }} Integration
              </div>
            </div>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-tools" />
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
              <div class="text-h4 font-weight-semibold text-info mt-1">
                {{ kpiSummary.modulesCount }}
              </div>
            </div>
            <VAvatar
              color="info"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-puzzle" />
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
                Đang gắn cho Agent
              </div>
              <div class="text-h4 font-weight-semibold text-success mt-1">
                {{ kpiSummary.usedCount }}
              </div>
            </div>
            <VAvatar
              color="success"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-robot" />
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
                Khóa quyền Spatie
              </div>
              <div class="text-h4 font-weight-semibold text-warning mt-1">
                {{ kpiSummary.protectedCount }}
              </div>
            </div>
            <VAvatar
              color="warning"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-shield-lock" />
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
            md="4"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm tên Tool, mã key hoặc mô tả..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="typeFilter"
              :items="TOOL_TYPE_FILTER_OPTIONS"
              item-title="label"
              item-value="value"
              placeholder="Loại Tool"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="impactFilter"
              :items="IMPACT_LEVEL_FILTER_OPTIONS"
              item-title="label"
              item-value="value"
              placeholder="Tác động"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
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
            md="2"
          >
            <AppSelect
              v-model="permissionFilter"
              :items="permissionFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Quyền hạn"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VDataTable
        :headers="headers"
        :items="filteredTools"
        :loading="agentStore.loadingMeta || loadingBindings"
        item-value="key"
        :items-per-page="20"
      >
        <template #item.label="{ item }">
          <div class="py-2">
            <div
              class="text-body-1 font-weight-medium text-high-emphasis cursor-pointer"
              @click="openDetail(item)"
            >
              {{ item.label }}
            </div>
            <div class="text-caption text-medium-emphasis">
              <code>{{ item.key }}</code>
            </div>
          </div>
        </template>

        <template #item.tool_type="{ item }">
          <div class="d-flex flex-column gap-1 py-2">
            <VChip
              size="x-small"
              variant="tonal"
              :color="getToolTypeMeta(item.tool_type).color"
              :prepend-icon="getToolTypeMeta(item.tool_type).icon"
              class="align-self-start"
            >
              {{ getToolTypeMeta(item.tool_type).label }}
            </VChip>
            <VChip
              size="x-small"
              variant="outlined"
              :color="getImpactLevelMeta(item.impact_level).color"
              :prepend-icon="getImpactLevelMeta(item.impact_level).icon"
              class="align-self-start"
            >
              {{ getImpactLevelMeta(item.impact_level).label }}
            </VChip>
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

        <template #item.description="{ item }">
          <div class="text-body-2 text-high-emphasis py-2">
            {{ item.description }}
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
              v-for="agent in (agentsByToolKey[item.key] || [])"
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
              v-if="!(agentsByToolKey[item.key] || []).length"
              class="text-caption text-disabled"
            >
              Chưa gắn Agent
            </span>
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end">
            <IconBtn
              size="small"
              aria-label="Xem chi tiết Tool"
              @click="openDetail(item)"
            >
              <VIcon icon="tabler-eye" />
              <VTooltip activator="parent">
                Xem chi tiết
              </VTooltip>
            </IconBtn>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Không tìm thấy Tool nào phù hợp bộ lọc.
          </div>
        </template>
      </VDataTable>
    </VCard>

    <AiToolDetailDialog
      v-model="detailOpen"
      :tool="selectedTool"
      :agents="selectedTool ? (agentsByToolKey[selectedTool.key] || []) : []"
      :query-entities="selectedTool?.key === 'studio.query_data' ? agentStore.queryEntities : []"
      @open-agent="goToAgent"
    />
  </div>
</template>
