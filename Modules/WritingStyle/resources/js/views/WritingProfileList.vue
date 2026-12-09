<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang danh sách & quản lý hồ sơ Writing Profile nối API thật.
  =====================================================================

  - Page Header chuẩn Vuexy với nút CTA "Tạo Writing Profile".
  - Hàng 4 thẻ KPI đọc từ `status_counts` server-side.
  - Thanh lọc `WritingProfileFilterToolbar` (tab trạng thái, tìm kiếm debounce
  350ms, loại nội dung, sắp xếp).
  - Lưới thẻ `WritingProfileCard` kèm skeleton, trạng thái lỗi/rỗng và
  `TablePagination` server-side.
  - Hộp thoại chi tiết `WritingProfileDetailDialog` và hộp thoại xác nhận xóa
  `WritingProfileDeleteDialog` trong `components/dialogs/`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadProfiles(), resetFilters(), goToCreate(), goToEdit(), openDetail(),
  handleEditFromDialog(), toggleActive(), setAsDefault(), openDeleteDialog(),
  resetDeleteAfterLeave(), confirmDelete().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/writing-style/writing-profiles/list`, `useWritingStyleStore`.
  - OUTPUT: Render trang danh sách & điều phối Dialog chi tiết / Phòng thử.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import WritingProfileCard from '../components/WritingProfileCard.vue'
import WritingProfileFilterToolbar from '../components/WritingProfileFilterToolbar.vue'
import WritingProfileDeleteDialog from '../components/dialogs/WritingProfileDeleteDialog.vue'
import WritingProfileDetailDialog from '../components/dialogs/WritingProfileDetailDialog.vue'
import { WRITING_LIST_SORT_OPTIONS } from '../data/writingStyleStaticData'
import { useWritingStyleStore } from '../stores/writingStyle'

const router = useRouter()
const snackbar = useSnackbar()
const store = useWritingStyleStore()
const taskCenterStore = useTaskCenterStore()

const selectedStatus = ref('all')
const searchQuery = ref('')
const selectedContentType = ref(null)
const sortBy = ref('newest')
const page = ref(1)
const itemsPerPage = ref(12)

const initialLoaded = ref(false)
const loadError = ref('')
const actionBusyId = ref(null)

const detailDialog = ref(false)
const activeDetailItem = ref(null)

const deleteDialog = ref(false)
const deletingItem = ref(null)
const deleting = ref(false)

let listController = null
let searchDebounceTimer = null

const contentTypes = computed(() => (Array.isArray(store.options?.content_types) ? store.options.content_types : []))

const contentTypeOptions = computed(() => contentTypes.value.map(item => ({ title: item.label, value: item.value })))

const statusTabs = computed(() => [
  { value: 'all', label: 'Tất cả', count: store.statusCounts.all || 0 },
  { value: 'active', label: 'Hoạt động', count: store.statusCounts.active || 0 },
  { value: 'analyzed', label: 'Đã giải mã', count: store.statusCounts.analyzed || 0 },
  { value: 'pending', label: 'Nháp / Chờ', count: store.statusCounts.pending || 0 },
  { value: 'archived', label: 'Lưu trữ', count: store.statusCounts.archived || 0 },
])

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng hồ sơ',
    value: store.statusCounts.all || 0,
    icon: 'tabler-dna',
    color: 'primary',
  },
  {
    key: 'active',
    label: 'Đang hoạt động',
    value: store.statusCounts.active || 0,
    icon: 'tabler-circle-check',
    color: 'success',
  },
  {
    key: 'analyzed',
    label: 'Đã giải mã DNA',
    value: store.statusCounts.analyzed || 0,
    icon: 'tabler-sparkles',
    color: 'info',
  },
  {
    key: 'pending',
    label: 'Nháp / Chờ / Lỗi',
    value: store.statusCounts.pending || 0,
    icon: 'tabler-clock',
    color: 'warning',
  },
])

const hasActiveFilters = computed(() => Boolean(
  selectedStatus.value !== 'all'
  || (searchQuery.value || '').trim()
  || selectedContentType.value
  || sortBy.value !== 'newest',
))

/**
 * CHỨC NĂNG: Gọi API lấy danh sách Writing Profile theo bộ lọc, tự hủy request cũ.
 */
async function loadProfiles() {
  if (listController)
    listController.abort()

  listController = new AbortController()
  loadError.value = ''

  const params = {
    page: page.value,
    per_page: itemsPerPage.value,
    sort: sortBy.value,
  }

  if (selectedStatus.value && selectedStatus.value !== 'all')
    params.status = selectedStatus.value
  if ((searchQuery.value || '').trim())
    params.search = searchQuery.value.trim()
  if (selectedContentType.value)
    params.content_type = selectedContentType.value

  try {
    await store.fetchProfiles(params, { signal: listController.signal })
    initialLoaded.value = true
  } catch (err) {
    if (err?.name === 'AbortError')
      return

    loadError.value = firstErrorMessage(err) || 'Không thể tải danh sách Writing Profile.'
  }
}

/**
 * CHỨC NĂNG: Đặt lại toàn bộ bộ lọc tìm kiếm về mặc định.
 */
function resetFilters() {
  selectedStatus.value = 'all'
  searchQuery.value = ''
  selectedContentType.value = null
  sortBy.value = 'newest'
  page.value = 1
}

function goToCreate() {
  router.push({
    name: 'admin-writing-style-writing-profiles-create',
  })
}

function goToEdit(id) {
  if (!id)
    return

  router.push({
    name: 'admin-writing-style-writing-profiles-edit-id',
    params: { id },
  })
}

function openDetail(item) {
  activeDetailItem.value = item
  detailDialog.value = true
}

function handleEditFromDialog(item) {
  if (item?.id)
    goToEdit(item.id)
}

/**
 * CHỨC NĂNG: Bật/tắt sử dụng cho 1 hồ sơ Writing Profile qua API PUT /profiles/{id}.
 */
async function toggleActive(item) {
  if (!item?.id || actionBusyId.value)
    return

  actionBusyId.value = item.id
  try {
    const nextActive = !item.is_active
    const payload = { is_active: nextActive }
    if (nextActive && item.status === 'analyzed')
      payload.status = 'active'

    await store.updateProfile(item.id, payload)
    snackbar.success(nextActive ? `Đã bật "${item.name}".` : `Đã tạm tắt "${item.name}".`)
    await loadProfiles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể cập nhật trạng thái hồ sơ.')
  } finally {
    actionBusyId.value = null
  }
}

/**
 * CHỨC NĂNG: Đặt hồ sơ làm văn phong mặc định.
 */
async function setAsDefault(item) {
  if (!item?.id || actionBusyId.value || item.is_default)
    return

  actionBusyId.value = item.id
  try {
    await store.updateProfile(item.id, { is_default: true })
    snackbar.success(`Đã đặt "${item.name}" làm văn phong mặc định.`)
    await loadProfiles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể đặt làm mặc định.')
  } finally {
    actionBusyId.value = null
  }
}

function openDeleteDialog(item) {
  deletingItem.value = item
  deleteDialog.value = true
}

function resetDeleteAfterLeave() {
  if (!deleteDialog.value)
    deletingItem.value = null
}

/**
 * CHỨC NĂNG: Xác nhận và gọi API xóa mềm hồ sơ Writing Profile.
 */
async function confirmDelete() {
  const target = deletingItem.value
  if (!target || deleting.value)
    return

  deleting.value = true
  try {
    await store.deleteProfile(target.id)
    deleteDialog.value = false
    if (activeDetailItem.value?.id === target.id)
      detailDialog.value = false

    snackbar.success(`Đã xóa hồ sơ "${target.name}".`)

    if (store.items.length === 0 && page.value > 1)
      page.value -= 1
    else
      await loadProfiles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể xóa hồ sơ "${target.name}".`)
  } finally {
    deleting.value = false
  }
}

watch([selectedStatus, selectedContentType, sortBy], () => {
  page.value = 1
  loadProfiles()
})

watch(page, () => {
  loadProfiles()
})

watch(searchQuery, () => {
  if (searchDebounceTimer)
    clearTimeout(searchDebounceTimer)

  searchDebounceTimer = setTimeout(() => {
    page.value = 1
    loadProfiles()
  }, 350)
})

watch(
  () => taskCenterStore.tasks?.length,
  () => {
    if (store.analyzingIds.length > 0)
      loadProfiles()
  },
)

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions(),
    loadProfiles(),
  ])
})

onBeforeUnmount(() => {
  if (listController)
    listController.abort()
  if (searchDebounceTimer)
    clearTimeout(searchDebounceTimer)
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Writing Profile
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý hồ sơ 7 DNA văn phong, chỉ số định lượng và Phòng thử Văn phong qua AI Agent
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          color="primary"
          prepend-icon="tabler-sparkles"
          @click="goToCreate"
        >
          Tạo Writing Profile
        </VBtn>
      </div>
    </div>

    <!-- Hàng KPI -->
    <VRow class="mb-6">
      <VCol
        v-for="kpi in kpiCards"
        :key="kpi.key"
        cols="12"
        sm="6"
        lg="3"
      >
        <VCard
          class="cursor-pointer"
          @click="selectedStatus = kpi.key"
        >
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-body-2 text-medium-emphasis mb-1">
                {{ kpi.label }}
              </div>
              <h4 class="text-h4 font-weight-semibold mb-0">
                {{ kpi.value }}
              </h4>
            </div>
            <VAvatar
              :color="kpi.color"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon
                :icon="kpi.icon"
                size="22"
              />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Bộ lọc -->
    <WritingProfileFilterToolbar
      v-model:status="selectedStatus"
      v-model:search="searchQuery"
      v-model:content-type="selectedContentType"
      v-model:sort="sortBy"
      :status-tabs="statusTabs"
      :content-type-options="contentTypeOptions"
      :sort-options="WRITING_LIST_SORT_OPTIONS"
      :has-active-filters="hasActiveFilters"
      @reset="resetFilters"
    />

    <!-- Lỗi tải dữ liệu -->
    <VAlert
      v-if="loadError"
      type="error"
      variant="tonal"
      class="mb-6"
    >
      <div class="d-flex justify-space-between align-center flex-wrap gap-2">
        <span>{{ loadError }}</span>
        <VBtn
          size="small"
          variant="tonal"
          color="error"
          @click="loadProfiles"
        >
          Thử lại
        </VBtn>
      </div>
    </VAlert>

    <!-- Skeleton Loading -->
    <VRow v-if="store.loading && !initialLoaded">
      <VCol
        v-for="n in 6"
        :key="n"
        cols="12"
        md="6"
        lg="4"
      >
        <VCard>
          <VCardText>
            <VSkeletonLoader type="article, actions" />
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Lưới hồ sơ Writing Profile -->
    <VRow v-else-if="store.items.length">
      <VCol
        v-for="item in store.items"
        :key="item.id"
        cols="12"
        md="6"
        lg="4"
      >
        <WritingProfileCard
          :item="item"
          :content-types="contentTypes"
          :busy="actionBusyId === item.id"
          @open-detail="openDetail"
          @edit="goToEdit"
          @set-default="setAsDefault"
          @toggle-active="toggleActive"
          @delete="openDeleteDialog"
        />
      </VCol>
    </VRow>

    <!-- Trạng thái rỗng -->
    <VCard v-else>
      <VCardText class="text-center py-12">
        <VAvatar
          color="primary"
          variant="tonal"
          size="64"
          rounded
          class="mb-4"
        >
          <VIcon
            icon="tabler-dna"
            size="32"
          />
        </VAvatar>

        <template v-if="!hasActiveFilters">
          <div class="text-subtitle-1 font-weight-medium mb-2">
            Chưa có hồ sơ Writing Profile nào
          </div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            Nạp 1–5 bài viết mẫu để AI Agent phân tích 7 trục DNA và tái sử dụng cho Blog, Mạng xã hội, Kịch bản Video.
          </div>
          <VBtn
            color="primary"
            prepend-icon="tabler-sparkles"
            @click="goToCreate"
          >
            Tạo Writing Profile đầu tiên
          </VBtn>
        </template>

        <template v-else>
          <div class="text-subtitle-1 font-weight-medium mb-2">
            Không tìm thấy Writing Profile phù hợp
          </div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            Hãy thử thay đổi từ khóa, loại nội dung hoặc xóa bộ lọc đang áp dụng.
          </div>
          <VBtn
            variant="tonal"
            color="primary"
            prepend-icon="tabler-refresh"
            @click="resetFilters"
          >
            Xóa bộ lọc
          </VBtn>
        </template>
      </VCardText>
    </VCard>

    <!-- Phân trang server-side -->
    <VCard
      v-if="store.total > itemsPerPage"
      class="mt-6"
    >
      <TablePagination
        v-model:page="page"
        :items-per-page="itemsPerPage"
        :total-items="store.total"
      />
    </VCard>

    <!-- Dialog chi tiết 7 DNA & Phòng thử Văn phong (AppDialogLayout 3 vùng) -->
    <WritingProfileDetailDialog
      v-model="detailDialog"
      :profile-item="activeDetailItem"
      @edit="handleEditFromDialog"
    />

    <!-- Dialog xác nhận xóa hồ sơ -->
    <WritingProfileDeleteDialog
      v-model="deleteDialog"
      :item="deletingItem"
      :deleting="deleting"
      @confirm="confirmDelete"
      @after-leave="resetDeleteAfterLeave"
    />
  </div>
</template>
