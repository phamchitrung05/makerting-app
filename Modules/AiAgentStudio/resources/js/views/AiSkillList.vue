<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Quản lý Skill AI Agent (`AiSkillList.vue`).
  =====================================================================

  Hiển thị danh sách Skill từ API `/api/v1/admin/ai-agent-studio/skills`,
  cho phép đồng bộ Skill hệ thống từ Registry, tìm kiếm & lọc theo phạm
  vi/trạng thái, xem Agent nào đang dùng, bật/tắt 1 chạm, tạo mới, sửa
  instructions Markdown và xóa Skill tùy chỉnh.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiSkillDeleteDialog from '../components/dialogs/AiSkillDeleteDialog.vue'
import AiSkillImpactDialog from '../components/dialogs/AiSkillImpactDialog.vue'
import { aiAgentApi } from '../services/aiAgentApi'
import { aiSkillApi } from '../services/aiSkillApi'
import { useAiAgentsStore } from '../stores/aiAgents'
import { useAiSkillsStore } from '../stores/aiSkills'
import { getMappingModeMeta, summarizeDependencies } from '../utils/aiSkillMeta'
import { countSkillFiles } from '../utils/skillFiles'

const router = useRouter()
const skillStore = useAiSkillsStore()
const agentStore = useAiAgentsStore()
const snackbar = useSnackbar()

const searchQuery = shallowRef('')
const scopeFilter = shallowRef('')
const activeFilter = shallowRef('')

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'updated_at', order: 'desc' }],
})

const deleteOpen = shallowRef(false)
const deletingSkill = ref(null)
const impactOpen = shallowRef(false)
const impactData = ref(null)
const pendingDisableSkill = ref(null)
const agentsList = ref([])

let searchTimer = null
let activeController = null

const headers = [
  { title: 'Tên & Mã Skill', key: 'name', sortable: false },
  { title: 'Phạm vi', key: 'module_scope', sortable: false, width: '140px' },
  { title: 'Phụ thuộc', key: 'dependencies', sortable: false, width: '185px' },
  { title: 'Mô tả & Phiên bản', key: 'description', sortable: false },
  { title: 'Agent đang dùng', key: 'used_by', sortable: false, width: '200px' },
  { title: 'Trạng thái', key: 'is_active', sortable: false, width: '140px' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end', width: '120px' },
]

const scopeFilterOptions = computed(() => [
  { value: '', label: 'Tất cả phạm vi' },
  ...agentStore.moduleScopes,
])

const statusFilterOptions = [
  { value: '', label: 'Tất cả trạng thái' },
  { value: '1', label: 'Đang kích hoạt' },
  { value: '0', label: 'Tạm tắt' },
]

const agentsBySkillCode = computed(() => {
  const map = {}
  for (const agent of agentsList.value) {
    const codes = Array.isArray(agent?.enabled_skills_json) ? agent.enabled_skills_json : []
    for (const code of codes) {
      if (!map[code])
        map[code] = []
      map[code].push(agent)
    }
  }

  return map
})

const scopeLabelMap = computed(() => {
  const map = {}
  for (const opt of agentStore.moduleScopes)
    map[opt.value] = opt.label

  return map
})

async function loadAgentBindings() {
  try {
    const res = await aiAgentApi.list({ itemsPerPage: 100 })

    agentsList.value = Array.isArray(res?.items) ? res.items : []
  } catch {
    agentsList.value = []
  }
}

async function loadSkills(optionsOverride = null) {
  if (optionsOverride) {
    tableOptions.value = {
      ...tableOptions.value,
      ...optionsOverride,
    }
  }

  activeController?.abort()
  activeController = new AbortController()

  /* eslint-disable camelcase -- query params backend AiAgentSkillController */
  const params = {
    page: tableOptions.value.page,
    itemsPerPage: tableOptions.value.itemsPerPage,
    search: searchQuery.value.trim() || undefined,
    module_scope: scopeFilter.value || undefined,
    is_active: activeFilter.value !== '' ? activeFilter.value : undefined,
  }
  /* eslint-enable camelcase */

  try {
    await skillStore.fetchList(params, { signal: activeController.signal })
  } catch (e) {
    if (e?.name !== 'AbortError')
      snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được danh sách Skill AI Agent')
  }
}

function reloadFromFirstPage() {
  tableOptions.value.page = 1
  loadSkills()
}

function openCreatePage() {
  router.push({ name: 'admin-ai-agent-studio-skills-create' })
}

function openEditPage(item) {
  router.push({ name: 'admin-ai-agent-studio-skills-edit-id', params: { id: item.id } })
}

function openDeleteDialog(item) {
  deletingSkill.value = item
  deleteOpen.value = true
}

function goToAgent(agentId) {
  router.push({ name: 'admin-ai-agent-studio-agents-edit-id', params: { id: agentId } })
}

async function handleSyncSkills() {
  try {
    const stats = await skillStore.syncSkills(false)

    snackbar.success(`Đồng bộ xong ${stats?.total ?? 0} Skill (mới: ${stats?.created ?? 0}, cập nhật: ${stats?.updated ?? 0}).`)
    loadSkills()
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Đồng bộ Skill thất bại')
  }
}

async function executeToggleActive(item) {
  try {
    const updated = await skillStore.toggleActive(item)

    snackbar.success(updated?.is_active ? `Đã bật Skill "${item.name}".` : `Đã tạm tắt Skill "${item.name}".`)
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không đổi được trạng thái Skill.')
  }
}

async function handleToggleActive(item) {
  if (item.is_active) {
    try {
      /* eslint-disable camelcase -- payload backend AiSkillReadinessController */
      const impact = await aiSkillApi.previewImpact({ skill_code: item.code })
      /* eslint-enable camelcase */

      if (impact?.impacts?.length) {
        impactData.value = impact
        pendingDisableSkill.value = item
        impactOpen.value = true

        return
      }
    } catch {
      // Nếu API impact lỗi mạng tạm thời, vẫn cho phép fallback đổi trạng thái.
    }
  }

  await executeToggleActive(item)
}

async function confirmDisableSkill() {
  const target = pendingDisableSkill.value

  pendingDisableSkill.value = null
  if (target)
    await executeToggleActive(target)
}

function formatDependencyHint(item) {
  const stats = summarizeDependencies(item?.dependencies_json)
  if (stats.total === 0)
    return ''

  const parts = []
  if (stats.required)
    parts.push(`${stats.required} bắt buộc`)
  if (stats.optional)
    parts.push(`${stats.optional} phụ`)
  if (stats.conditional)
    parts.push(`${stats.conditional} điều kiện`)
  if (stats.resources)
    parts.push(`${stats.resources} bảng`)
  if (stats.skills)
    parts.push(`${stats.skills} skill`)

  return parts.join(' · ')
}

function onSkillDeleted() {
  snackbar.success('Đã xóa Skill tùy chỉnh.')
}

watch(searchQuery, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(reloadFromFirstPage, 300)
})

watch([scopeFilter, activeFilter], reloadFromFirstPage)

onMounted(() => {
  agentStore.fetchMeta()
  loadAgentBindings()
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  activeController?.abort()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-5">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Skill
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý tài liệu kỹ năng chuyên môn (Markdown Instructions) nạp động cho các AI Agent khi suy luận
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="skillStore.syncing"
          @click="handleSyncSkills"
        >
          Đồng bộ Skill hệ thống
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreatePage"
        >
          Tạo Skill
        </VBtn>
      </div>
    </div>

    <VCard>
      <VCardText>
        <VRow align="center">
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm tên, mã code hoặc mô tả Skill..."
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
              v-model="scopeFilter"
              :items="scopeFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Phạm vi module"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppSelect
              v-model="activeFilter"
              :items="statusFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Trạng thái"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VDataTableServer
        v-model:items-per-page="tableOptions.itemsPerPage"
        v-model:page="tableOptions.page"
        :headers="headers"
        :items="skillStore.items"
        :items-length="skillStore.total"
        :loading="skillStore.loading"
        item-value="id"
        @update:options="loadSkills"
      >
        <template #item.name="{ item }">
          <div class="py-2">
            <div class="d-flex align-center gap-2 flex-wrap">
              <span
                class="text-body-1 font-weight-medium text-high-emphasis cursor-pointer"
                @click="openEditPage(item)"
              >
                {{ item.name }}
              </span>
              <VChip
                size="x-small"
                variant="tonal"
                :color="item.is_system ? 'info' : 'primary'"
              >
                {{ item.is_system ? 'Hệ thống' : 'Tùy chỉnh' }}
              </VChip>
            </div>
            <div class="text-caption text-medium-emphasis">
              <code>{{ item.code }}</code>
            </div>
          </div>
        </template>

        <template #item.module_scope="{ item }">
          <VChip
            size="small"
            variant="tonal"
            color="secondary"
          >
            {{ scopeLabelMap[item.module_scope] || item.module_scope }}
          </VChip>
        </template>

        <template #item.dependencies="{ item }">
          <div class="py-1 d-flex flex-column gap-1">
            <VChip
              size="x-small"
              variant="tonal"
              :color="getMappingModeMeta(item.mapping_mode).color"
              :prepend-icon="getMappingModeMeta(item.mapping_mode).icon"
              class="align-self-start"
            >
              {{ getMappingModeMeta(item.mapping_mode).label }}
            </VChip>
            <div
              v-if="formatDependencyHint(item)"
              class="text-caption text-medium-emphasis"
            >
              {{ formatDependencyHint(item) }}
            </div>
          </div>
        </template>

        <template #item.description="{ item }">
          <div class="py-2">
            <div class="text-body-2 text-high-emphasis line-clamp-2">
              {{ item.description }}
            </div>
            <div class="d-flex align-center flex-wrap gap-2 text-caption text-medium-emphasis mt-1">
              <span>
                Phiên bản v{{ item.version ?? 1 }} · {{ (item.instructions || '').length.toLocaleString('vi-VN') }} ký tự hướng dẫn
              </span>
              <VChip
                v-if="countSkillFiles(item.files_json) > 0"
                size="x-small"
                variant="tonal"
                color="info"
                prepend-icon="tabler-paperclip"
              >
                {{ countSkillFiles(item.files_json) }} file
              </VChip>
            </div>
          </div>
        </template>

        <template #item.used_by="{ item }">
          <div class="d-flex flex-wrap gap-1 py-1">
            <VChip
              v-for="agent in (agentsBySkillCode[item.code] || [])"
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
              v-if="!(agentsBySkillCode[item.code] || []).length"
              class="text-caption text-disabled"
            >
              Chưa gắn Agent
            </span>
          </div>
        </template>

        <template #item.is_active="{ item }">
          <VSwitch
            :model-value="Boolean(item.is_active)"
            :loading="skillStore.mutatingId === item.id"
            :disabled="skillStore.mutatingId === item.id"
            color="primary"
            inset
            hide-details
            :label="item.is_active ? 'Đang bật' : 'Tạm tắt'"
            @update:model-value="handleToggleActive(item)"
          />
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              aria-label="Chỉnh sửa Skill"
              @click="openEditPage(item)"
            >
              <VIcon icon="tabler-edit" />
              <VTooltip activator="parent">
                Xem &amp; chỉnh sửa hướng dẫn
              </VTooltip>
            </IconBtn>

            <IconBtn
              v-if="!item.is_system"
              size="small"
              color="error"
              aria-label="Xóa Skill"
              @click="openDeleteDialog(item)"
            >
              <VIcon icon="tabler-trash" />
              <VTooltip activator="parent">
                Xóa Skill tùy chỉnh
              </VTooltip>
            </IconBtn>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có Skill nào. Hãy bấm <strong>Đồng bộ Skill hệ thống</strong> hoặc <strong>Tạo Skill</strong>.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <AiSkillDeleteDialog
      v-model="deleteOpen"
      :skill="deletingSkill"
      @deleted="onSkillDeleted"
    />

    <AiSkillImpactDialog
      v-model="impactOpen"
      :impact="impactData"
      :title="`Tạm tắt Skill &quot;${pendingDisableSkill?.name || ''}&quot;?`"
      confirm-label="Vẫn tạm tắt"
      confirm-color="error"
      @confirm="confirmDisableSkill"
      @cancel="pendingDisableSkill = null"
    />
  </div>
</template>
