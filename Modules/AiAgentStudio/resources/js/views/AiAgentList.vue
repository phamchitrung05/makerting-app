<!--
  =====================================================================
  CHỨC NĂNG FILE: Danh sách AI Agent trong AiAgentStudio (`AiAgentList.vue`).
  =====================================================================

  Hiển thị danh sách Agent từ API `/api/v1/admin/ai-agent-studio/agents`,
  hiển thị chip Nhóm Tri thức được phép đọc (`allowed_knowledge_domains_json`),
  đồng bộ Preset hệ thống, nhân bản và mở nhanh Edit / Sandbox Test.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiAgentDeleteDialog from '../components/dialogs/AiAgentDeleteDialog.vue'
import { getKnowledgeDomainMeta } from '../data/aiKnowledgeStaticData'
import { useAiAgentsStore } from '../stores/aiAgents'

const router = useRouter()
const store = useAiAgentsStore()
const snackbar = useSnackbar()

const searchQuery = ref('')
const scopeFilter = ref('')
const deleteDialogOpen = ref(false)
const deletingAgent = ref(null)

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'updated_at', order: 'desc' }],
})

let searchTimer = null
let activeController = null

const headers = [
  { title: 'Tên & Mã Agent', key: 'name', sortable: true },
  { title: 'Phạm vi', key: 'module_scope', sortable: true, width: '160px' },
  { title: 'Nhóm Tri thức (Domains)', key: 'allowed_knowledge_domains_json', sortable: false },
  { title: 'Trạng thái', key: 'is_active', sortable: true, width: '130px' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end', width: '190px' },
]

async function loadAgents(optionsOverride = null) {
  if (optionsOverride)
    tableOptions.value = { ...tableOptions.value, ...optionsOverride }

  activeController?.abort()
  activeController = new AbortController()

  const sort = tableOptions.value.sortBy?.[0]

  /* eslint-disable camelcase -- query params backend AiAgentController */
  const params = {
    page: tableOptions.value.page,
    itemsPerPage: tableOptions.value.itemsPerPage,
    sortBy: sort?.key || 'updated_at',
    orderBy: sort?.order || 'desc',
    search: searchQuery.value.trim() || undefined,
    module_scope: scopeFilter.value || undefined,
  }
  /* eslint-enable camelcase */

  try {
    await store.fetchList(params, { signal: activeController.signal })
  } catch (e) {
    if (e?.name !== 'AbortError')
      snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được danh sách AI Agent')
  }
}

function reloadFromFirstPage() {
  tableOptions.value.page = 1
  loadAgents()
}

function goToCreate() {
  router.push({ name: 'admin-ai-agent-studio-agents-create' })
}

function goToEdit(id, tab = 'config') {
  router.push({
    name: 'admin-ai-agent-studio-agents-edit-id',
    params: { id },
    query: tab === 'sandbox' ? { tab: 'sandbox' } : undefined,
  })
}

async function handleSyncPresets() {
  try {
    const stats = await store.syncPresets(false)

    snackbar.success(`Đồng bộ xong ${stats.total ?? 0} Agent (mới: ${stats.created ?? 0}, cập nhật: ${stats.updated ?? 0}).`)
    loadAgents()
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Đồng bộ Preset thất bại')
  }
}

async function handleDuplicate(item) {
  try {
    const copy = await store.duplicateAgent(item.id)

    snackbar.success(`Đã nhân bản thành "${copy.name}".`)
    loadAgents()
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Nhân bản Agent thất bại')
  }
}

function openDeleteDialog(item) {
  if (item?.is_system)
    return

  deletingAgent.value = item
  deleteDialogOpen.value = true
}

function handleAgentDeleted(deletedAgent) {
  snackbar.success(`Đã xóa Agent "${deletedAgent?.name ?? ''}".`)
  deletingAgent.value = null
  loadAgents()
}

watch(searchQuery, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(reloadFromFirstPage, 300)
})

watch(scopeFilter, reloadFromFirstPage)

onMounted(() => {
  store.fetchMeta()
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  activeController?.abort()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-4">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Agent
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý cấu hình, phân quyền Nhóm Tri thức và thử nghiệm hệ thống AI Agent
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="store.syncing"
          @click="handleSyncPresets"
        >
          Đồng bộ Preset
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate"
        >
          Tạo Agent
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
              placeholder="Tìm tên, mã code hoặc mô tả Agent..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="scopeFilter"
              :items="[{ value: '', label: 'Tất cả phạm vi' }, ...store.moduleScopes]"
              item-title="label"
              item-value="value"
              placeholder="Phạm vi module"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VDataTableServer
        v-model:items-per-page="tableOptions.itemsPerPage"
        v-model:page="tableOptions.page"
        v-model:sort-by="tableOptions.sortBy"
        :headers="headers"
        :items="store.items"
        :items-length="store.total"
        :loading="store.loading"
        item-value="id"
        @update:options="loadAgents"
      >
        <template #item.name="{ item }">
          <div class="py-2">
            <div class="d-flex align-center gap-2">
              <RouterLink
                :to="{ name: 'admin-ai-agent-studio-agents-edit-id', params: { id: item.id } }"
                class="text-body-1 font-weight-medium text-high-emphasis text-decoration-none"
              >
                {{ item.name }}
              </RouterLink>
              <VChip
                v-if="item.is_system"
                size="x-small"
                color="info"
                variant="tonal"
              >
                Hệ thống
              </VChip>
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ item.code }}
            </div>
          </div>
        </template>

        <template #item.module_scope="{ item }">
          <VChip
            size="small"
            variant="tonal"
            color="secondary"
          >
            {{ item.module_scope }}
          </VChip>
        </template>

        <template #item.allowed_knowledge_domains_json="{ item }">
          <div class="d-flex flex-wrap gap-1 py-1">
            <VChip
              v-for="dom in (item.allowed_knowledge_domains_json?.length ? item.allowed_knowledge_domains_json : ['chung_toan_shop'])"
              :key="dom"
              size="x-small"
              variant="tonal"
              :color="getKnowledgeDomainMeta(dom).color"
            >
              {{ getKnowledgeDomainMeta(dom).label }}
            </VChip>
          </div>
        </template>

        <template #item.is_active="{ item }">
          <VChip
            size="small"
            rounded="pill"
            variant="tonal"
            :color="item.is_active ? 'success' : 'secondary'"
          >
            {{ item.is_active ? 'Đang bật' : 'Tạm tắt' }}
          </VChip>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              color="info"
              aria-label="Mở Sandbox Test"
              @click="goToEdit(item.id, 'sandbox')"
            >
              <VIcon icon="tabler-flask" />
              <VTooltip activator="parent">
                Sandbox Test &amp; Train
              </VTooltip>
            </IconBtn>

            <IconBtn
              size="small"
              aria-label="Chỉnh sửa Agent"
              @click="goToEdit(item.id, 'config')"
            >
              <VIcon icon="tabler-edit" />
              <VTooltip activator="parent">
                Chỉnh sửa cấu hình
              </VTooltip>
            </IconBtn>

            <IconBtn
              size="small"
              aria-label="Nhân bản Agent"
              @click="handleDuplicate(item)"
            >
              <VIcon icon="tabler-copy" />
              <VTooltip activator="parent">
                Nhân bản
              </VTooltip>
            </IconBtn>

            <IconBtn
              v-if="!item.is_system"
              size="small"
              color="error"
              aria-label="Xóa Agent"
              @click="openDeleteDialog(item)"
            >
              <VIcon icon="tabler-trash" />
              <VTooltip activator="parent">
                Xóa Agent
              </VTooltip>
            </IconBtn>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có AI Agent nào. Hãy bấm <strong>Đồng bộ Preset</strong> hoặc <strong>Tạo Agent</strong>.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <AiAgentDeleteDialog
      v-model="deleteDialogOpen"
      :agent="deletingAgent"
      @deleted="handleAgentDeleted"
    />
  </div>
</template>
