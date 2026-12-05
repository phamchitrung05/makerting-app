<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang danh sách & quản lý hồ sơ Writing Profile nối API thật.
  =====================================================================

  - Page Header chuẩn Vuexy với 1 nút CTA duy nhất "Tạo Writing Profile"
    dẫn vào luồng AI Agent (100% giải mã từ bài mẫu, không phân mode).
  - Hàng 4 thẻ KPI đọc từ `status_counts` server-side.
  - Bộ lọc server-side: tab trạng thái, tìm kiếm (debounce 350ms), loại nội
    dung và sắp xếp.
  - Lưới thẻ Writing Profile hiển thị tóm tắt chân dung, xưng hô, tổng từ,
    độ tin cậy, danh mục/thẻ, cùng thao tác thật: Xem & Phòng thử Văn phong,
    Chỉnh sửa (`?id=`), Bật/Tắt hoạt động, Đặt làm mặc định và Xóa mềm.
  - Tự động refresh danh sách khi `TaskCenter` hoàn tất job giải mã đang chạy.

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
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import WritingProfileDetailDialog from '../components/WritingProfileDetailDialog.vue'
import { useWritingStyleStore } from '../stores/writingStyle'
import {
  contentTypeLabel,
  profileStatusMeta,
  writingConfidenceToPercent,
} from '../utils/writingDna'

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

const sortOptions = [
  { title: 'Mặc định & Mới nhất', value: 'newest' },
  { title: 'Độ tin cậy cao nhất', value: 'confidence' },
  { title: 'Tên A–Z', value: 'name' },
]

const contentTypeOptions = computed(() => {
  const list = Array.isArray(store.options?.content_types) ? store.options.content_types : []

  return list.map(item => ({ title: item.label, value: item.value }))
})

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
  || searchQuery.value.trim()
  || selectedContentType.value
  || sortBy.value !== 'newest',
))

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
  if (searchQuery.value.trim())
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

function resetFilters() {
  selectedStatus.value = 'all'
  searchQuery.value = ''
  selectedContentType.value = null
  sortBy.value = 'newest'
  page.value = 1
}

function goToCreate(id = null) {
  if (id) {
    router.push({
      name: 'admin-writing-style-writing-profiles-create',
      query: { id },
    })

    return
  }

  router.push({
    name: 'admin-writing-style-writing-profiles-create',
  })
}

function openDetail(item) {
  activeDetailItem.value = item
  detailDialog.value = true
}

function handleEditFromDialog(item) {
  if (item?.id)
    goToCreate(item.id)
}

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

function closeDeleteDialog() {
  if (!deleting.value)
    deleteDialog.value = false
}

function resetDeleteAfterLeave() {
  if (!deleteDialog.value)
    deletingItem.value = null
}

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

function profileSelfPronouns(item) {
  const dna = item?.effective_dna_json || item?.dna_json
  const val = dna?.persona_stance?.self_pronouns?.value

  return Array.isArray(val) && val.length ? val.join(', ') : null
}

function profileAudiencePronouns(item) {
  const dna = item?.effective_dna_json || item?.dna_json
  const val = dna?.persona_stance?.audience_pronouns?.value

  return Array.isArray(val) && val.length ? val.join(', ') : null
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
          @click="goToCreate()"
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
    <VCard class="mb-6">
      <VCardText>
        <VTabs
          v-model="selectedStatus"
          show-arrows
          class="mb-4"
        >
          <VTab
            v-for="tab in statusTabs"
            :key="tab.value"
            :value="tab.value"
          >
            {{ tab.label }}
            <VChip
              size="x-small"
              variant="tonal"
              class="ms-2"
            >
              {{ tab.count }}
            </VChip>
          </VTab>
        </VTabs>

        <VRow dense>
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm theo tên, mô tả, danh mục hoặc thẻ..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppSelect
              v-model="selectedContentType"
              :items="contentTypeOptions"
              placeholder="Loại nội dung"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppSelect
              v-model="sortBy"
              :items="sortOptions"
              placeholder="Sắp xếp"
            />
          </VCol>

          <VCol
            cols="12"
            md="1"
            class="d-flex align-center"
          >
            <VBtn
              v-if="hasActiveFilters"
              variant="tonal"
              color="secondary"
              block
              icon="tabler-refresh"
              title="Xóa bộ lọc"
              @click="resetFilters"
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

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
        <VCard class="h-100 d-flex flex-column">
          <VCardItem>
            <template #title>
              <div class="d-flex align-center flex-wrap gap-2">
                <span
                  class="text-subtitle-1 font-weight-semibold cursor-pointer text-primary"
                  @click="openDetail(item)"
                >
                  {{ item.name }}
                </span>
                <VChip
                  v-if="item.is_default"
                  size="x-small"
                  color="primary"
                  variant="flat"
                  prepend-icon="tabler-star"
                >
                  Mặc định
                </VChip>
              </div>
            </template>

            <template #subtitle>
              <span>{{ contentTypeLabel(item.content_type, store.options?.content_types) }}</span>
            </template>

            <template #append>
              <VChip
                size="small"
                :color="profileStatusMeta(item.status).color"
                variant="tonal"
                :prepend-icon="profileStatusMeta(item.status).icon"
              >
                {{ profileStatusMeta(item.status).label }}
              </VChip>
            </template>
          </VCardItem>

          <VCardText class="flex-grow-1 d-flex flex-column gap-3 pt-0">
            <div
              class="text-body-2 text-medium-emphasis"
              style="display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden;"
            >
              {{ item.dna_json?.style_summary || item.description || 'Chưa có tóm tắt văn phong.' }}
            </div>

            <!-- Xưng hô & Thống kê nhanh -->
            <div class="d-flex flex-wrap gap-2 text-caption">
              <VChip
                v-if="profileSelfPronouns(item)"
                size="x-small"
                variant="tonal"
                color="primary"
              >
                Xưng: {{ profileSelfPronouns(item) }}
              </VChip>
              <VChip
                v-if="profileAudiencePronouns(item)"
                size="x-small"
                variant="tonal"
                color="info"
              >
                Gọi: {{ profileAudiencePronouns(item) }}
              </VChip>
              <VChip
                size="x-small"
                variant="tonal"
                color="secondary"
              >
                {{ item.samples_count ?? item.samples?.length ?? 0 }} mẫu • {{ item.metrics_json?.total_words || 0 }} từ
              </VChip>
              <VChip
                v-if="item.dna_json?.confidence"
                size="x-small"
                variant="tonal"
                color="success"
              >
                {{ writingConfidenceToPercent(item.dna_json.confidence) }}% tin cậy
              </VChip>
            </div>

            <!-- Danh mục / Thẻ -->
            <div
              v-if="item.categories?.length || item.tags?.length"
              class="d-flex flex-wrap gap-1"
            >
              <VChip
                v-for="cat in (item.categories || []).slice(0, 2)"
                :key="`c-${cat.id}`"
                size="x-small"
                variant="outlined"
                color="primary"
              >
                {{ cat.name }}
              </VChip>
              <VChip
                v-for="tag in (item.tags || []).slice(0, 3)"
                :key="`t-${tag.id}`"
                size="x-small"
                variant="outlined"
                color="secondary"
              >
                #{{ tag.name }}
              </VChip>
            </div>
          </VCardText>

          <VDivider />

          <VCardActions class="justify-space-between px-4 py-2">
            <div class="d-flex gap-1">
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-eye"
                @click="openDetail(item)"
              >
                Chi tiết &amp; Thử
              </VBtn>
              <VBtn
                size="small"
                variant="text"
                color="secondary"
                icon="tabler-edit"
                title="Chỉnh sửa"
                @click="goToCreate(item.id)"
              />
            </div>

            <div class="d-flex align-center gap-1">
              <VBtn
                v-if="!item.is_default"
                size="small"
                variant="text"
                color="primary"
                icon="tabler-star"
                title="Đặt làm mặc định"
                :loading="actionBusyId === item.id"
                @click="setAsDefault(item)"
              />
              <VBtn
                size="small"
                variant="text"
                :color="item.is_active ? 'success' : 'secondary'"
                :icon="item.is_active ? 'tabler-toggle-right' : 'tabler-toggle-left'"
                :title="item.is_active ? 'Đang bật (bấm để tắt)' : 'Đang tắt (bấm để bật)'"
                :loading="actionBusyId === item.id"
                @click="toggleActive(item)"
              />
              <VBtn
                size="small"
                variant="text"
                color="error"
                icon="tabler-trash"
                title="Xóa hồ sơ"
                @click="openDeleteDialog(item)"
              />
            </div>
          </VCardActions>
        </VCard>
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
            @click="goToCreate()"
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
    <VDialog
      v-model="deleteDialog"
      max-width="480"
      scrollable
      :persistent="deleting"
      @after-leave="resetDeleteAfterLeave"
    >
      <AppDialogLayout
        v-if="deletingItem"
        :close-disabled="deleting"
        close-label="Đóng hộp thoại xác nhận xóa"
        @close="closeDeleteDialog"
      >
        <template #header>
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="error"
                variant="tonal"
                rounded
              >
                <VIcon icon="tabler-trash" />
              </VAvatar>
            </template>
            <template #title>
              <span class="text-subtitle-1 font-weight-medium">
                Xác nhận xóa Writing Profile
              </span>
            </template>
          </VCardItem>
        </template>

        <div class="pa-6 text-body-1">
          Bạn có chắc muốn xóa hồ sơ <strong>"{{ deletingItem.name }}"</strong>? Hồ sơ sẽ được chuyển vào trạng thái đã xóa mềm để bảo toàn lịch sử.
        </div>

        <template #footer>
          <VCardActions class="justify-end px-6 py-3">
            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="deleting"
              @click="closeDeleteDialog"
            >
              Hủy
            </VBtn>
            <VBtn
              color="error"
              :loading="deleting"
              @click="confirmDelete"
            >
              Xóa hồ sơ
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </div>
</template>
