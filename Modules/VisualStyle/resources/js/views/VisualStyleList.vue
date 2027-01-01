<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chính trang danh sách Visual Style (DNA ảnh) nối API thật.
  =====================================================================

  Hiển thị và quản lý danh sách hồ sơ Visual Style nạp trực tiếp từ Backend
  `/v1/admin/visual-style/styles` & `/v1/admin/visual-style/styles/options`:
  - Page Header chuẩn Vuexy kèm nút CTA Tạo Visual Style.
  - Truyền danh mục màu và nhãn vai trò cho hai form phối.
  - Hàng 4 thẻ KPI tổng quan và số lượng từng tab trạng thái từ `status_counts` server.
  - Thanh lọc server-side `VisualStyleFilterToolbar` (tab trạng thái, tìm kiếm debounce
  350ms, tỷ lệ khung hình, nhóm ánh sáng, sắp xếp).
  - Lưới 6 cột thẻ `VisualDnaCard` kèm skeleton, trạng thái lỗi/rỗng và `TablePagination`.
  - Hộp thoại chi tiết `VisualStyleDetailDialog` và hộp thoại xác nhận xóa
  `VisualStyleDeleteDialog` trong `components/dialogs/`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - buildQueryParams(): Dựng query params gửi GET /styles.
  - loadStyles(): Gọi API danh sách có AbortController hủy request cũ.
  - resetFilters(): Đưa toàn bộ bộ lọc và trang hiện tại về mặc định.
  - openPreview(), handleDuplicate(), handleToggleArchive(), openDeleteDialog(),
  resetDeleteAfterLeave(), confirmDelete(), goToCreate(), handleEditStyle().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/visual-style/list`, state `useVisualStyleStore`.
  - OUTPUT: Render hoàn chỉnh trang quản lý Visual Styles nối API thật.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import VisualDnaCard from '../components/VisualDnaCard.vue'
import VisualStyleFilterToolbar from '../components/VisualStyleFilterToolbar.vue'
import VisualStyleDeleteDialog from '../components/dialogs/VisualStyleDeleteDialog.vue'
import VisualStyleDetailDialog from '../components/dialogs/VisualStyleDetailDialog.vue'
import VisualExplorationPackTab from '../components/tabs/VisualExplorationPackTab.vue'
import VisualStyleGovernancePanel from '../components/v2/VisualStyleGovernancePanel.vue'
import VisualStylePlaygroundPanel from '../components/v2/VisualStylePlaygroundPanel.vue'
import {
  VISUAL_STYLE_ASPECT_RATIO_LABELS,
  VISUAL_STYLE_SORT_OPTIONS,
} from '../data/visualStyleStaticData'
import { useVisualStyleStore } from '../stores/visualStyle'
import { dnaFieldOptions, hasCoreDnaValues } from '../utils/visualDna'
import { buildDuplicateStylePayload, mapStyleToCard } from '../utils/visualStyleMapper'

const router = useRouter()
const snackbar = useSnackbar()
const store = useVisualStyleStore()
const workspaceTab = shallowRef('library')

const selectedStatus = ref('all')
const searchQuery = ref('')
const selectedRatio = ref(null)
const selectedLighting = ref(null)
const sortBy = ref('newest')
const page = ref(1)
const itemsPerPage = ref(12)

const initialLoaded = ref(false)
const loadError = ref('')
const actionBusyId = ref(null)

const previewDialog = ref(false)
const activePreviewItem = ref(null)

const deleteDialog = ref(false)
const deletingItem = ref(null)
const deleting = ref(false)

let listController = null
let searchDebounceTimer = null

const dnaFields = computed(() => store.options?.dna_fields_v2 || store.options?.dna_fields || {})

const rawAspectRatios = computed(() => {
  const fromMedia = store.options?.image_aspect_ratios
  if (Array.isArray(fromMedia) && fromMedia.length)
    return fromMedia.map(item => item.value).filter(Boolean)

  return Array.isArray(store.options?.aspect_ratios) && store.options.aspect_ratios.length
    ? store.options.aspect_ratios
    : ['1:1', '4:3', '3:4', '16:9', '9:16']
})

const aspectRatioOptions = computed(() => {
  const fromMedia = store.options?.image_aspect_ratios
  if (Array.isArray(fromMedia) && fromMedia.length) {
    return fromMedia.map(item => ({
      title: `${item.value} — ${item.label || VISUAL_STYLE_ASPECT_RATIO_LABELS[item.value] || item.value}`,
      value: item.value,
    }))
  }

  return rawAspectRatios.value.map(ratio => ({
    title: VISUAL_STYLE_ASPECT_RATIO_LABELS[ratio] || ratio,
    value: ratio,
  }))
})

const lightingOptions = computed(() => dnaFieldOptions(dnaFields.value, 'lighting', 'tone'))

const styleCards = computed(() => store.items.map(raw => mapStyleToCard(raw, dnaFields.value)))

const statusCounts = computed(() => store.statusCounts)

const hasActiveFilters = computed(() => Boolean(
  selectedStatus.value !== 'all'
  || (searchQuery.value || '').trim()
  || selectedRatio.value
  || selectedLighting.value
  || sortBy.value !== 'newest',
))

const kpiCards = computed(() => [
  {
    label: 'Tổng hồ sơ DNA',
    value: statusCounts.value.all,
    color: 'primary',
    icon: 'tabler-photo-spark',
  },
  {
    label: 'Đang hoạt động',
    value: statusCounts.value.active,
    color: 'success',
    icon: 'tabler-circle-check',
  },
  {
    label: 'Chờ duyệt & Nháp',
    value: statusCounts.value.analyzed + statusCounts.value.pending,
    color: 'warning',
    icon: 'tabler-clock',
  },
  {
    label: 'Đã lưu trữ',
    value: statusCounts.value.archived,
    color: 'secondary',
    icon: 'tabler-archive',
  },
])

const statusTabs = computed(() => [
  { value: 'all', title: 'Tất cả', count: statusCounts.value.all, color: 'primary' },
  { value: 'active', title: 'Hoạt động', count: statusCounts.value.active, color: 'success' },
  { value: 'analyzed', title: 'Đã giải mã', count: statusCounts.value.analyzed, color: 'info' },
  { value: 'pending', title: 'Nháp & Xử lý', count: statusCounts.value.pending, color: 'warning' },
  { value: 'archived', title: 'Lưu trữ', count: statusCounts.value.archived, color: 'secondary' },
])

/**
 * CHỨC NĂNG: Dựng query params sạch để gửi tới GET /v1/admin/visual-style/styles.
 */
function buildQueryParams() {
  const params = {
    page: page.value,
    per_page: itemsPerPage.value,
    sort: sortBy.value,
  }

  if (selectedStatus.value && selectedStatus.value !== 'all')
    params.status = selectedStatus.value
  if ((searchQuery.value || '').trim())
    params.search = searchQuery.value.trim()
  if (selectedRatio.value)
    params.aspect_ratio = selectedRatio.value
  if (selectedLighting.value)
    params.lighting_tone = selectedLighting.value

  return params
}

/**
 * CHỨC NĂNG: Gọi API lấy danh sách Visual Style từ Backend, tự hủy request cũ nếu người dùng đổi filter nhanh.
 */
async function loadStyles() {
  if (listController)
    listController.abort()

  listController = new AbortController()
  loadError.value = ''

  try {
    await store.fetchStyles(buildQueryParams(), { signal: listController.signal })
    initialLoaded.value = true
  } catch (err) {
    if (err?.name === 'AbortError' || listController?.signal.aborted)
      return

    loadError.value = firstErrorMessage(err) || 'Không thể tải danh sách Visual Style. Vui lòng thử lại.'
    initialLoaded.value = true
  }
}

watch([selectedStatus, selectedRatio, selectedLighting, sortBy], () => {
  if (page.value !== 1)
    page.value = 1
  else
    loadStyles()
})

watch(page, () => {
  loadStyles()
})

watch(searchQuery, () => {
  if (searchDebounceTimer)
    clearTimeout(searchDebounceTimer)

  searchDebounceTimer = setTimeout(() => {
    if (page.value !== 1)
      page.value = 1
    else
      loadStyles()
  }, 350)
})

/**
 * CHỨC NĂNG: Đặt lại toàn bộ bộ lọc tìm kiếm về trạng thái mặc định.
 */
function resetFilters() {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
    searchDebounceTimer = null
  }
  selectedStatus.value = 'all'
  searchQuery.value = ''
  selectedRatio.value = null
  selectedLighting.value = null
  sortBy.value = 'newest'
  page.value = 1
  loadStyles()
}

/**
 * CHỨC NĂNG: Mở hộp thoại xem trước chi tiết 5 phân vùng DNA của thẻ được chọn.
 */
function openPreview(item) {
  activePreviewItem.value = item
  previewDialog.value = true
}

/**
 * CHỨC NĂNG: Nhân bản một hồ sơ Visual Style thật vào DB (trạng thái Nháp, slug tự sinh mới).
 */
async function handleDuplicate(item) {
  if (actionBusyId.value)
    return

  const raw = item?._raw
  if (!raw)
    return

  actionBusyId.value = item.id
  try {
    await store.createStyle(buildDuplicateStylePayload(raw))
    snackbar.success(`Đã nhân bản hồ sơ "${raw.name}" ở trạng thái Nháp.`)
    await loadStyles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể nhân bản hồ sơ "${raw.name}".`)
  } finally {
    actionBusyId.value = null
  }
}

/**
 * CHỨC NĂNG: Chuyển đổi trạng thái giữa Lưu trữ và Hoạt động/Nháp qua API PUT /styles/{id}.
 */
async function handleToggleArchive(item) {
  if (actionBusyId.value)
    return

  const raw = item?._raw
  if (!raw)
    return

  const isRestoring = raw.status === 'archived'
  const restoredStatus = hasCoreDnaValues(raw.dna_json) ? 'active' : 'draft'
  const nextStatus = isRestoring ? restoredStatus : 'archived'

  actionBusyId.value = item.id
  try {
    await store.updateStyle(item.id, { status: nextStatus })
    snackbar.info(
      nextStatus === 'archived'
        ? `Đã chuyển "${item.name}" vào kho lưu trữ.`
        : (nextStatus === 'active'
          ? `Đã khôi phục "${item.name}" về trạng thái Hoạt động.`
          : `Đã khôi phục "${item.name}" về trạng thái Nháp (hồ sơ chưa có thông số DNA để kích hoạt).`),
    )
    if (activePreviewItem.value?.id === item.id)
      previewDialog.value = false
    await loadStyles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể cập nhật trạng thái cho "${item.name}".`)
  } finally {
    actionBusyId.value = null
  }
}

/**
 * CHỨC NĂNG: Mở hộp thoại xác nhận trước khi xóa vĩnh viễn hồ sơ Visual Style.
 */
function openDeleteDialog(item) {
  deletingItem.value = item
  deleteDialog.value = true
}

/**
 * CHỨC NĂNG: Dọn dữ liệu mục đang xóa sau khi hiệu ứng đóng dialog hoàn tất.
 */
function resetDeleteAfterLeave() {
  if (!deleteDialog.value)
    deletingItem.value = null
}

/**
 * CHỨC NĂNG: Gọi API DELETE /styles/{id} sau khi người dùng xác nhận xóa.
 */
async function confirmDelete() {
  const target = deletingItem.value
  if (!target || deleting.value)
    return

  deleting.value = true
  try {
    await store.deleteStyle(target.id)
    deleteDialog.value = false

    if (activePreviewItem.value?.id === target.id)
      previewDialog.value = false

    snackbar.success(`Đã xóa hồ sơ "${target.name}".`)

    if (store.items.length === 0 && page.value > 1)
      page.value -= 1
    else
      await loadStyles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể xóa hồ sơ "${target.name}".`)
  } finally {
    deleting.value = false
  }
}

/**
 * CHỨC NĂNG: Điều hướng tới trang tạo mới Visual Style.
 */
function goToCreate() {
  router.push({ name: 'admin-visual-style-create' })
}

/**
 * CHỨC NĂNG: Điều hướng tới trang chỉnh sửa hồ sơ Visual Style theo ID.
 */
function handleEditStyle(item) {
  const id = item?.id || item?._raw?.id
  if (!id)
    return

  previewDialog.value = false
  router.push({
    name: 'admin-visual-style-edit-id',
    params: { id: String(id) },
  })
}

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions(),
    loadStyles(),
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
          Visual Styles
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý hồ sơ 8 nhóm DNA phong cách thị giác (2D in ấn &amp; nhiếp ảnh) phục vụ tìm kiếm, phối trộn và sinh ảnh qua AI Agent
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="store.loading && initialLoaded"
          @click="loadStyles"
        >
          Làm mới
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate"
        >
          Tạo Visual Style
        </VBtn>
      </div>
    </div>

    <!-- Chuyển giữa Thư viện Visual Styles và Playground (0 tốn tiền tạo ảnh) -->
    <VTabs
      v-model="workspaceTab"
      class="mb-6"
    >
      <VTab
        value="library"
        prepend-icon="tabler-photo-spark"
      >
        Thư viện Visual Styles
      </VTab>
      <VTab
        value="exploration"
        prepend-icon="tabler-layout-grid-add"
      >
        Phối nhiều mẫu &amp; chốt gu
      </VTab>
      <VTab
        value="playground"
        prepend-icon="tabler-flask-2"
      >
        Playground Tìm &amp; Phối Style (0đ)
      </VTab>
      <VTab
        value="governance"
        prepend-icon="tabler-adjustments-check"
      >
        Vận hành &amp; Tự chọn
      </VTab>
    </VTabs>

    <VisualStylePlaygroundPanel
      v-if="workspaceTab === 'playground'"
      :brief-colors="store.options?.brief_colors"
      :color-role-labels="store.options?.color_role_labels"
      :design-type-presets="store.options?.design_type_presets || {}"
    />

    <VisualExplorationPackTab
      v-else-if="workspaceTab === 'exploration'"
      :brief-colors="store.options?.brief_colors"
      :color-role-labels="store.options?.color_role_labels"
      :design-type-presets="store.options?.design_type_presets || {}"
      :image-models="store.options?.image_models || []"
      :aspect-ratios="store.options?.image_aspect_ratios || []"
    />

    <VisualStyleGovernancePanel
      v-else-if="workspaceTab === 'governance'"
      @open-style="id => handleEditStyle({ id })"
    />

    <template v-else>
      <!-- 4 KPI Cards -->
      <VRow class="mb-6">
        <VCol
          v-for="kpi in kpiCards"
          :key="kpi.label"
          cols="12"
          sm="6"
          md="3"
        >
          <VCard class="h-100">
            <VCardText class="d-flex align-center">
              <VAvatar
                :color="kpi.color"
                variant="tonal"
                size="44"
                rounded
                class="me-3"
              >
                <VIcon
                  :icon="kpi.icon"
                  size="24"
                />
              </VAvatar>

              <div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ kpi.label }}
                </div>
                <div class="text-h4 font-weight-medium">
                  {{ kpi.value }}
                </div>
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <!-- Bộ lọc trạng thái & thanh tìm kiếm -->
      <VisualStyleFilterToolbar
        v-model:status="selectedStatus"
        v-model:search="searchQuery"
        v-model:ratio="selectedRatio"
        v-model:lighting="selectedLighting"
        v-model:sort="sortBy"
        :loading="store.loading && initialLoaded"
        :status-tabs="statusTabs"
        :aspect-ratio-options="aspectRatioOptions"
        :lighting-options="lightingOptions"
        :sort-options="VISUAL_STYLE_SORT_OPTIONS"
      />

      <!-- Trạng thái lỗi kết nối API -->
      <VAlert
        v-if="loadError"
        type="error"
        variant="tonal"
        class="mb-6"
      >
        <div class="d-flex align-center justify-space-between flex-wrap gap-3">
          <span>{{ loadError }}</span>
          <VBtn
            size="small"
            color="error"
            variant="flat"
            prepend-icon="tabler-refresh"
            @click="loadStyles"
          >
            Thử lại
          </VBtn>
        </div>
      </VAlert>

      <!-- Skeleton khi tải dữ liệu lần đầu -->
      <div
        v-if="store.loading && !initialLoaded"
        class="visual-style-grid"
      >
        <VCard
          v-for="n in 6"
          :key="`skeleton-${n}`"
          class="overflow-hidden"
        >
          <VSkeletonLoader type="image, article" />
        </VCard>
      </div>

      <!-- Lưới thẻ Visual Style -->
      <div
        v-else-if="styleCards.length"
        class="visual-style-grid"
      >
        <VisualDnaCard
          v-for="item in styleCards"
          :key="item.id"
          :style-item="item"
          @preview="openPreview"
          @edit="handleEditStyle"
          @duplicate="handleDuplicate"
          @toggle-archive="handleToggleArchive"
          @delete="openDeleteDialog"
        />
      </div>

      <!-- Trạng thái rỗng: chưa có bản ghi nào hoặc không khớp bộ lọc -->
      <VCard v-else-if="!loadError">
        <VCardText class="text-center py-12">
          <VAvatar
            color="primary"
            variant="tonal"
            size="64"
            class="mb-4"
          >
            <VIcon
              icon="tabler-photo-spark"
              size="32"
            />
          </VAvatar>

          <template v-if="statusCounts.all === 0 && !hasActiveFilters">
            <div class="text-subtitle-1 font-weight-medium mb-2">
              Chưa có hồ sơ Visual Style nào
            </div>
            <div class="text-body-2 text-medium-emphasis mb-6">
              Hãy tải lên một ảnh mẫu để Vision AI giải mã 8 nhóm DNA hoặc tự thiết lập phong cách đầu tiên của bạn.
            </div>

            <VBtn
              color="primary"
              prepend-icon="tabler-plus"
              @click="goToCreate"
            >
              Tạo Visual Style đầu tiên
            </VBtn>
          </template>

          <template v-else>
            <div class="text-subtitle-1 font-weight-medium mb-2">
              Không tìm thấy hồ sơ Visual Style phù hợp
            </div>
            <div class="text-body-2 text-medium-emphasis mb-6">
              Hãy thử thay đổi từ khóa tìm kiếm, tab trạng thái hoặc bỏ lọc tỷ lệ khung hình / ánh sáng.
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

      <!-- Hộp thoại xem chi tiết Visual Style (chuẩn AppDialogLayout) -->
      <VisualStyleDetailDialog
        v-model="previewDialog"
        :style-item="activePreviewItem"
        :dna-fields="dnaFields"
        @edit="handleEditStyle"
      />

      <!-- Hộp thoại xác nhận xóa hồ sơ (chuẩn AppDialogLayout 3 vùng) -->
      <VisualStyleDeleteDialog
        v-model="deleteDialog"
        :item="deletingItem"
        :deleting="deleting"
        @confirm="confirmDelete"
        @after-leave="resetDeleteAfterLeave"
      />
    </template>
  </div>
</template>

<style scoped>
.visual-style-grid {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 16px;
}

@media (max-width: 1199px) {
  .visual-style-grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (max-width: 959px) {
  .visual-style-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 767px) {
  .visual-style-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 479px) {
  .visual-style-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
