<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Quản lý Kho Tri thức chung `AiKnowledgeList.vue`.
  =====================================================================

  Hiển thị & quản trị toàn bộ tri thức `qa`, `guideline`, `rule` dùng chung
  giữa các AI Agent trong `AiAgentStudio`:
  - 4 thẻ KPI tổng quan (Tổng mục, Đã duyệt, Chờ duyệt, Phân bổ theo loại).
  - Bộ lọc đa chiều: từ khóa, Domain, Loại tri thức, Trạng thái duyệt, Nguồn tạo.
  - Bảng `VDataTableServer` hỗ trợ duyệt / bỏ duyệt 1 chạm, chỉnh sửa & xóa.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiKnowledgeDeleteDialog from '../components/dialogs/AiKnowledgeDeleteDialog.vue'
import AiKnowledgeEditorDialog from '../components/dialogs/AiKnowledgeEditorDialog.vue'
import AiKnowledgeCandidatesTab from '../components/knowledge/AiKnowledgeCandidatesTab.vue'
import AiLearningEvalTab from '../components/knowledge/AiLearningEvalTab.vue'
import AiScenariosTab from '../components/knowledge/AiScenariosTab.vue'
import { listKnowledgeCandidates } from '../services/aiKnowledgeCandidateApi'
import { listScenarios } from '../services/aiScenarioApi'
import {
  APPROVAL_STATUS_OPTIONS,
  getKnowledgeDomainMeta,
  getKnowledgeSourceMeta,
  getKnowledgeTypeMeta,
} from '../data/aiKnowledgeStaticData'
import { useAiKnowledgeStore } from '../stores/aiKnowledge'

const store = useAiKnowledgeStore()
const snackbar = useSnackbar()

const activeTab = shallowRef('approved')
const pendingCandidatesCount = shallowRef(0)
const draftScenariosCount = shallowRef(0)
const candidatesTabRef = ref(null)

const searchQuery = ref('')
const domainFilter = ref('')
const typeFilter = ref('')
const approvedFilter = ref('')
const sourceFilter = ref('')

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'updated_at', order: 'desc' }],
})

const editorOpen = ref(false)
const editingItem = ref(null)
const deleteOpen = ref(false)
const deletingItem = ref(null)

let searchTimer = null
let activeController = null

const headers = [
  { title: 'Tiêu đề / Câu hỏi & Nội dung', key: 'title_or_question', sortable: false },
  { title: 'Nhóm Domain', key: 'knowledge_domain', sortable: true, width: '190px' },
  { title: 'Loại', key: 'knowledge_type', sortable: true, width: '140px' },
  { title: 'Nguồn', key: 'source_type', sortable: true, width: '170px' },
  { title: 'Lượt dùng', key: 'usage_count', sortable: true, align: 'center', width: '105px' },
  { title: 'Trạng thái', key: 'is_approved', sortable: true, width: '140px' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end', width: '130px' },
]

const domainFilterOptions = computed(() => [
  { value: '', label: 'Tất cả nhóm Domain' },
  ...store.domains,
])

const typeFilterOptions = computed(() => [
  { value: '', label: 'Tất cả loại tri thức' },
  ...store.types,
])

const sourceFilterOptions = computed(() => [
  { value: '', label: 'Tất cả nguồn tạo' },
  ...store.sourceTypes,
])

const hasFilters = computed(() =>
  Boolean(
    searchQuery.value.trim()
    || domainFilter.value
    || typeFilter.value
    || approvedFilter.value !== ''
    || sourceFilter.value,
  ),
)

/**
 * CHỨC NĂNG: Nạp danh sách tri thức từ API theo trạng thái phân trang & bộ lọc.
 */
async function loadItems(optionsOverride = null) {
  if (optionsOverride) {
    tableOptions.value = {
      ...tableOptions.value,
      ...optionsOverride,
    }
  }

  activeController?.abort()
  activeController = new AbortController()

  const sort = tableOptions.value.sortBy?.[0]

  /* eslint-disable camelcase -- query params backend AiAgentKnowledgeController */
  const params = {
    page: tableOptions.value.page,
    itemsPerPage: tableOptions.value.itemsPerPage,
    sortBy: sort?.key || 'updated_at',
    orderBy: sort?.order || 'desc',
    search: searchQuery.value.trim() || undefined,
    knowledge_domain: domainFilter.value || undefined,
    knowledge_type: typeFilter.value || undefined,
    source_type: sourceFilter.value || undefined,
    is_approved: approvedFilter.value !== '' ? approvedFilter.value : undefined,
  }
  /* eslint-enable camelcase */

  try {
    await store.fetchItems(params, { signal: activeController.signal })
  } catch (e) {
    if (e?.name !== 'AbortError')
      snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được danh sách Kho Tri thức')
  }
}

function reloadFromFirstPage() {
  tableOptions.value.page = 1
  loadItems()
}

function resetFilters() {
  searchQuery.value = ''
  domainFilter.value = ''
  typeFilter.value = ''
  approvedFilter.value = ''
  sourceFilter.value = ''
  reloadFromFirstPage()
}

function openCreateDialog() {
  editingItem.value = null
  editorOpen.value = true
}

function openEditDialog(item) {
  editingItem.value = item
  editorOpen.value = true
}

function openDeleteDialog(item) {
  deletingItem.value = item
  deleteOpen.value = true
}

/**
 * CHỨC NĂNG: Đổi trạng thái duyệt / bỏ duyệt 1 chạm.
 */
async function handleToggleApprove(item) {
  try {
    const updated = await store.toggleApprove(item)

    snackbar.success(updated?.is_approved ? 'Đã duyệt tri thức cho AI sử dụng.' : 'Đã chuyển tri thức về chờ duyệt.')
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không đổi được trạng thái duyệt.')
  }
}

function onSavedKnowledge(saved) {
  snackbar.success(editingItem.value?.id ? `Đã cập nhật tri thức #${saved.id}` : `Đã thêm tri thức #${saved.id}`)
  loadItems()
}

function onDeletedKnowledge({ soft }) {
  snackbar.success(soft ? 'Đã tạm tắt duyệt mục tri thức.' : 'Đã xóa vĩnh viễn mục tri thức.')
}

watch(searchQuery, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(reloadFromFirstPage, 300)
})

watch([domainFilter, typeFilter, approvedFilter, sourceFilter], reloadFromFirstPage)

async function fetchPendingCandidatesCount() {
  try {
    const res = await listKnowledgeCandidates({ status: 'pending', per_page: 1 })
    pendingCandidatesCount.value = Number(res?.summary?.pending_total ?? 0)
  } catch {
    // Bỏ qua nếu chưa có quyền hoặc bảng chưa sẵn sàng
  }
}

async function fetchDraftScenariosCount() {
  try {
    const res = await listScenarios({ status: 'draft', per_page: 1 })
    draftScenariosCount.value = Number(res?.summary?.draft ?? 0)
  } catch {
    // Bỏ qua nếu chưa có quyền hoặc bảng chưa sẵn sàng
  }
}

onMounted(() => {
  store.fetchOptions()
  fetchPendingCandidatesCount()
  fetchDraftScenariosCount()
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  activeController?.abort()
})
</script>

<template>
  <div>
    <!-- Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-5">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Kho Tri thức chung
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý tập trung Q&A, Quy chuẩn (Guideline) và Nguyên tắc (Rule) phân vùng theo Domain cho mọi AI Agent
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="store.loading"
          @click="() => { store.fetchOptions(true); loadItems() }"
        >
          Làm mới
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreateDialog"
        >
          Thêm tri thức
        </VBtn>
      </div>
    </div>

    <!-- Tab chuyển đổi: Kho Tri thức chuẩn vs Phòng chờ duyệt Q&A -->
    <VTabs
      v-model="activeTab"
      class="mb-5"
    >
      <VTab
        value="approved"
        prepend-icon="tabler-book-2"
      >
        Kho Tri thức chuẩn ({{ store.summary.total ?? 0 }})
      </VTab>
      <VTab
        value="candidates"
        prepend-icon="tabler-inbox"
      >
        <span>Phòng chờ duyệt Q&amp;A</span>
        <VChip
          v-if="pendingCandidatesCount > 0"
          size="x-small"
          color="warning"
          variant="flat"
          class="ms-2"
        >
          {{ pendingCandidatesCount }}
        </VChip>
      </VTab>
      <VTab
        value="scenarios"
        prepend-icon="tabler-compass"
      >
        <span>Tình huống (Scenarios)</span>
        <VChip
          v-if="draftScenariosCount > 0"
          size="x-small"
          color="info"
          variant="flat"
          class="ms-2"
        >
          {{ draftScenariosCount }}
        </VChip>
      </VTab>
      <VTab
        value="eval"
        prepend-icon="tabler-flask-2"
      >
        <span>Kiểm chứng A/B &amp; Sức khỏe</span>
      </VTab>
    </VTabs>

    <AiKnowledgeCandidatesTab
      v-if="activeTab === 'candidates'"
      ref="candidatesTabRef"
      @published="() => { store.fetchOptions(true); loadItems() }"
      @summary-updated="s => { pendingCandidatesCount = Number(s?.pending_total ?? 0) }"
    />

    <AiScenariosTab
      v-else-if="activeTab === 'scenarios'"
      @summary-updated="s => { draftScenariosCount = Number(s?.draft ?? 0) }"
    />

    <AiLearningEvalTab
      v-else-if="activeTab === 'eval'"
    />

    <template v-else>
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
                Tổng mục tri thức
              </div>
              <div class="text-h4 font-weight-semibold mt-1">
                {{ store.summary.total ?? 0 }}
              </div>
            </div>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-book-2" />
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
                Đã duyệt (AI đang dùng)
              </div>
              <div class="text-h4 font-weight-semibold text-success mt-1">
                {{ store.summary.approved ?? 0 }}
              </div>
            </div>
            <VAvatar
              color="success"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-circle-check" />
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
                Chờ duyệt / Tạm tắt
              </div>
              <div class="text-h4 font-weight-semibold text-warning mt-1">
                {{ store.summary.pending ?? 0 }}
              </div>
            </div>
            <VAvatar
              color="warning"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-clock-pause" />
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
                Q&A / Guideline / Rule
              </div>
              <div class="text-h6 font-weight-semibold mt-1">
                {{ store.summary.by_type?.qa ?? 0 }} / {{ store.summary.by_type?.guideline ?? 0 }} / {{ store.summary.by_type?.rule ?? 0 }}
              </div>
            </div>
            <VAvatar
              color="info"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-hierarchy-2" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Bộ lọc + Bảng dữ liệu -->
    <VCard>
      <VCardText>
        <VRow align="center">
          <VCol
            cols="12"
            md="3"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm câu hỏi, nội dung, tag..."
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
              v-model="domainFilter"
              :items="domainFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Nhóm Domain"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="typeFilter"
              :items="typeFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Loại tri thức"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="approvedFilter"
              :items="APPROVAL_STATUS_OPTIONS"
              item-title="label"
              item-value="value"
              placeholder="Trạng thái"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="sourceFilter"
              :items="sourceFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Nguồn tạo"
            />
          </VCol>

          <VCol
            cols="12"
            md="1"
            class="d-flex justify-end"
          >
            <VBtn
              v-if="hasFilters"
              variant="text"
              color="secondary"
              size="small"
              @click="resetFilters"
            >
              Đặt lại
            </VBtn>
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
        @update:options="loadItems"
      >
        <template #item.title_or_question="{ item }">
          <div class="py-2">
            <div class="d-flex align-center gap-2 mb-1">
              <span class="text-caption text-medium-emphasis font-weight-medium">#{{ item.id }}</span>
              <span class="text-body-1 font-weight-medium text-high-emphasis">
                {{ item.title_or_question }}
              </span>
            </div>

            <div
              v-if="item.condition_text"
              class="text-caption text-warning mb-1"
            >
              Điều kiện: {{ item.condition_text }}
            </div>

            <div class="text-body-2 text-medium-emphasis knowledge-preview-clamp">
              {{ item.content_or_answer }}
            </div>

            <div
              v-if="item.tags_json?.length"
              class="d-flex flex-wrap gap-1 mt-1"
            >
              <VChip
                v-for="tag in item.tags_json.slice(0, 4)"
                :key="tag"
                size="x-small"
                variant="tonal"
                color="secondary"
              >
                {{ tag }}
              </VChip>
            </div>
          </div>
        </template>

        <template #item.knowledge_domain="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="getKnowledgeDomainMeta(item.knowledge_domain).color"
            :prepend-icon="getKnowledgeDomainMeta(item.knowledge_domain).icon"
          >
            {{ item.domain_label || getKnowledgeDomainMeta(item.knowledge_domain).label }}
          </VChip>
        </template>

        <template #item.knowledge_type="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="getKnowledgeTypeMeta(item.knowledge_type).color"
            :prepend-icon="getKnowledgeTypeMeta(item.knowledge_type).icon"
          >
            {{ getKnowledgeTypeMeta(item.knowledge_type).shortLabel }}
          </VChip>
        </template>

        <template #item.source_type="{ item }">
          <VChip
            size="small"
            variant="outlined"
            :color="getKnowledgeSourceMeta(item.source_type).color"
          >
            {{ item.source_label || getKnowledgeSourceMeta(item.source_type).label }}
          </VChip>
        </template>

        <template #item.usage_count="{ item }">
          <span class="text-body-2 font-weight-medium">{{ item.usage_count ?? 0 }}</span>
        </template>

        <template #item.is_approved="{ item }">
          <VChip
            size="small"
            rounded="pill"
            variant="tonal"
            :color="item.is_approved ? 'success' : 'warning'"
            :prepend-icon="item.is_approved ? 'tabler-circle-check' : 'tabler-clock'"
            :disabled="store.mutatingId === item.id"
            class="cursor-pointer"
            @click="handleToggleApprove(item)"
          >
            {{ item.is_approved ? 'Đã duyệt' : 'Chờ duyệt' }}
          </VChip>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              aria-label="Chỉnh sửa tri thức"
              @click="openEditDialog(item)"
            >
              <VIcon icon="tabler-edit" />
              <VTooltip activator="parent">
                Chỉnh sửa
              </VTooltip>
            </IconBtn>

            <IconBtn
              size="small"
              :color="item.is_approved ? 'warning' : 'success'"
              :disabled="store.mutatingId === item.id"
              :aria-label="item.is_approved ? 'Bỏ duyệt' : 'Duyệt ngay'"
              @click="handleToggleApprove(item)"
            >
              <VIcon :icon="item.is_approved ? 'tabler-circle-x' : 'tabler-check'" />
              <VTooltip activator="parent">
                {{ item.is_approved ? 'Bỏ duyệt' : 'Duyệt cho AI dùng' }}
              </VTooltip>
            </IconBtn>

            <IconBtn
              size="small"
              color="error"
              aria-label="Xóa mục tri thức"
              @click="openDeleteDialog(item)"
            >
              <VIcon icon="tabler-trash" />
              <VTooltip activator="parent">
                Xóa / Tạm tắt
              </VTooltip>
            </IconBtn>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có mục tri thức nào khớp bộ lọc hiện tại.
          </div>
        </template>
      </VDataTableServer>
    </VCard>
    </template>

    <AiKnowledgeEditorDialog
      v-model="editorOpen"
      :editing-item="editingItem"
      @saved="onSavedKnowledge"
    />

    <AiKnowledgeDeleteDialog
      v-model="deleteOpen"
      :item="deletingItem"
      @deleted="onDeletedKnowledge"
    />
  </div>
</template>

<style scoped>
.knowledge-preview-clamp {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}
</style>
