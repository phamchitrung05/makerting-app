<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Quản lý Thư viện Media — bố cục 3 cột cố định viewport.
  =====================================================================

  Chuẩn hoá theo trang `resources/js/pages/apps/email` (Vuexy fixed-height):
  - `VLayout.media-app-layout` nhận đổ bóng + bo góc qua
  `mixins.elevation(vuetify.$card-elevation)` (KHÔNG prop elevation).
  - `VMain` > `VCard flat h-100 d-flex flex-column` chứa 1 `VRow no-gutters`
  3 `VCol` (hệ col-md-2/8/2) — dùng grid chuẩn project, không tự dựng flex.
  - Mỗi `VCol` là `d-flex flex-column` + `min-block-size:0`; vùng cuộn `PerfectScrollbar`
  chỉ áp dụng cho danh sách điều hướng (cột trái, khối dung lượng ghim đáy), lưới (cột giữa,
  toolbar + action bar + `TablePagination` ghim cố định) và nội dung từng tab trong
  `MediaDetailSidebar` (cột phải, xem trước + tabs ghim cố định).
  - Toàn trang KHÔNG cuộn; mỗi cột chỉ cuộn đúng vùng nội dung co giãn.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - selectQuickFilter(id)  : đổi bộ lọc nhanh cột trái -> store.setQuickFilter.
  - selectFolder(name)     : lọc theo folder (bật/tắt) -> store.setFilter.
  - onSelectFile(asset)    : chọn 1 asset trên lưới & mở lại cột chi tiết phải.
  - toggleSelected(asset)  : checkbox đa chọn trên thumbnail.
  - onUploadClick/onFilesChosen : mở input file -> uploadFiles (hỗ trợ cả kéo-thả vào cột giữa).
  - uploadFiles(fileList)  : upload 1/nhiều file, đưa ngay vào đầu cột giữa & chọn xem chi tiết.
  - onDeleteSelected       : xóa nhiều asset (soft-delete).
  - syncScrollbarObservers : gắn ResizeObserver cập nhật PerfectScrollbar khi nội dung đổi.
  - pagedItems             : computed dùng trực tiếp store.items (server đã phân trang).
  - thumbOf(asset)         : lấy url thumbnail/conversions/url cho item.
  - fmtSize(fmtDate/fmtDuration): định dạng bytes/ngày/thời lượng cho UI.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : useMediaAssetStore (items/filters/folders/pagination).
  - OUTPUT: UI 3 cột (2/8/2); cột trái/giữa/phải đều nối store & API MediaAsset (riêng field chưa có API ở cột phải giữ tĩnh).
  =====================================================================
-->
<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import AiGenerateImageDialog from '../components/AiGenerateImageDialog.vue'
import GoogleDriveLogo from '../components/GoogleDriveLogo.vue'
import MediaConfirmDialog from '../components/MediaConfirmDialog.vue'
import MediaMoveFolderDialog from '../components/MediaMoveFolderDialog.vue'
import { useMediaAssetStore } from '../stores/mediaAsset'
import { extOf, fmtDate, fmtDuration, fmtSize, kindMeta, thumbOf } from '../utils/mediaFormat'
import MediaDetailSidebar from '../views/MediaDetailSidebar.vue'

definePage({
  meta: {
    layout: 'default',
    layoutWrapperClasses: 'layout-content-height-fixed',
  },
})

const store = useMediaAssetStore()
const snackbar = useSnackbar()

const isRightSidebarOpen = ref(true)

const activeQuickFilter = ref('all')
const activeFolder = ref('')
const viewMode = ref('grid')
const searchQuery = ref('')
const kindFilter = ref('')
const sortFilter = ref('newest')
const expandedFolders = ref({})

/* Phân trang cột giữa — hai chiều với store.pagination. */
const page = computed({
  get: () => store.pagination.page,
  set: v => store.setPage(v),
})

const itemsPerPage = ref(18)

/* Bộ lọc nhanh cột trái — count bind từ store.stats & store.total. */
const quickFilters = computed(() => [
  { id: 'all',     name: 'Tất cả tệp tin', icon: 'tabler-folders', count: store.stats.totalFiles || store.total },
  { id: 'recent',  name: 'Gần đây',        icon: 'tabler-clock',   count: null },
  { id: 'shared',  name: 'Đã chia sẻ',     icon: 'tabler-share',   count: null },
  { id: 'ai',      name: 'Ảnh AI',          icon: 'tabler-wand',    count: null },
  { id: 'trash',   name: 'Thùng rác',       icon: 'tabler-trash',   count: store.stats.trashedFiles > 0 ? store.stats.trashedFiles : null },
])

/* Khối dung lượng ở đáy cột trái (toàn thư viện hoặc thùng rác). */
const footerStats = computed(() => (
  activeQuickFilter.value === 'trash'
    ? {
      label: 'Dung lượng thùng rác',
      sizeBytes: store.stats.trashedSizeBytes,
      filesCount: store.stats.trashedFiles,
    }
    : {
      label: 'Dung lượng thư viện',
      sizeBytes: store.stats.totalSizeBytes,
      filesCount: store.stats.totalFiles,
    }
))

const kindOptions = [
  { title: 'Mọi loại', value: '' },
  { title: 'Hình ảnh', value: 'image' },
  { title: 'Video', value: 'video' },
  { title: 'Âm thanh', value: 'audio' },
  { title: 'Tài liệu', value: 'document' },
]

const sortOptions = [
  { title: 'Mới nhất', value: 'newest' },
  { title: 'Cũ nhất', value: 'oldest' },
  { title: 'Tên A–Z', value: 'name' },
]

/* Cây thư mục từ API (mỗi node {id,name,count,children?}). */
const folderTree = computed(() => store.folderTree)

/* Lưới media — items server-side đã lọc + phân trang. */
const pagedItems = computed(() => store.items)

/* File đang chọn xem chi tiết. */
const selectedFile = ref(null)

/* Checkbox đa chọn (Set id) — dùng cho action bar + chọn/xóa hàng loạt. */
const selectedIds = ref(new Set())

/* Đang upload/xóa — disable nút + spinner + placeholder card ở cột giữa. */
const MAX_UPLOAD_BYTES = 50 * 1024 * 1024
const uploading = ref(false)
const uploadingFiles = ref([])
const deleting = ref(false)
const restoring = ref(false)
const movingFolder = ref(false)
const isForceDeleteConfirmOpen = ref(false)
const isMoveFolderOpen = ref(false)
const isAiGenerateDialogOpen = ref(false)
const aiInitialPrompt = ref('')
const aiInitialStyle = ref('')
const aiInitialAspectRatio = ref('')
const fileInput = ref(null)
const isDraggingOver = ref(false)
let dragCounter = 0

let suppressFilterWatch = false

/* Ref tới vùng PerfectScrollbar của cột trái và lưới giữa để đồng bộ thanh cuộn. */
const leftScrollRef = ref(null)
const gridScrollRef = ref(null)
let scrollbarResizeObserver = null

/*
 * CHỨC NĂNG: Cập nhật kích thước thanh cuộn cho cột trái và vùng lưới giữa.
 */
function updateAllScrollbars() {
  leftScrollRef.value?.ps?.update()
  gridScrollRef.value?.ps?.update()
}

/*
 * CHỨC NĂNG: Gắn ResizeObserver lên container và phần tử con trong PerfectScrollbar
 * để tự cập nhật rail cuộn khi thay đổi thư mục, nạp dữ liệu hoặc đóng/mở cột phải.
 */
function syncScrollbarObservers() {
  if (typeof ResizeObserver === 'undefined') return

  if (!scrollbarResizeObserver) {
    scrollbarResizeObserver = new ResizeObserver(() => {
      updateAllScrollbars()
    })
  } else {
    scrollbarResizeObserver.disconnect()
  }

  for (const scrollRef of [leftScrollRef, gridScrollRef]) {
    const el = scrollRef.value?.$el
    if (!el) continue

    scrollbarResizeObserver.observe(el)
    for (const child of el.children) {
      if (!child.classList.contains('ps__rail-x') && !child.classList.contains('ps__rail-y'))
        scrollbarResizeObserver.observe(child)
    }
  }

  updateAllScrollbars()
}

/* Debounce search -> store.filters.search. */
let searchTimer = null
watch(searchQuery, v => {
  clearTimeout(searchTimer)
  if (suppressFilterWatch) return
  searchTimer = setTimeout(() => store.setFilter('search', v || ''), 350)
})
watch(kindFilter, v => {
  if (suppressFilterWatch) return
  store.setFilter('kind', v || '')
})
watch(sortFilter, v => {
  if (suppressFilterWatch) return
  const map = { newest: ['id', 'desc'], oldest: ['id', 'asc'], name: ['title', 'asc'] }
  const [sortBy, orderBy] = map[v] || map.newest

  store.pagination.sortBy = sortBy
  store.pagination.orderBy = orderBy
  store.pagination.page = 1
  store.refresh()
})

watch([() => store.items.length, () => store.loading, isRightSidebarOpen, viewMode], () => {
  nextTick(syncScrollbarObservers)
})

watch(isAiGenerateDialogOpen, open => {
  if (!open) {
    aiInitialPrompt.value = ''
    aiInitialStyle.value = ''
    aiInitialAspectRatio.value = ''
  }
})

/* Giữ selectedFile đồng bộ với danh sách trang hiện tại (tự chọn mục đầu nếu chưa chọn hoặc vừa đổi trang/lọc). */
watch(pagedItems, items => {
  if (!items.length) {
    selectedFile.value = null

    return
  }

  const currentId = selectedFile.value?.id
  const matched = currentId ? items.find(f => f.id === currentId) : null

  selectedFile.value = matched || items[0]
})

onMounted(async () => {
  store.pagination.itemsPerPage = itemsPerPage.value
  await Promise.all([store.refresh(), store.loadFolders(), store.loadSlots(), store.loadStats()])
  await nextTick()
  syncScrollbarObservers()
})

onBeforeUnmount(() => {
  scrollbarResizeObserver?.disconnect()
  scrollbarResizeObserver = null
})

/* ============ ĐIỀU HƯỚNG CỘT TRÁI ============ */
function selectQuickFilter(id) {
  selectedIds.value = new Set()
  activeQuickFilter.value = id
  store.setQuickFilter(id)
}

/* Chọn folder (click lần 2 = bỏ lọc). Node con cũng đi qua cùng hàm. */
function selectFolder(node) {
  activeFolder.value = activeFolder.value === node.id ? '' : node.id
  store.setFilter('folder', activeFolder.value)
}

function toggleFolderExpand(node) {
  expandedFolders.value = { ...expandedFolders.value, [node.id]: !expandedFolders.value[node.id] }
}

/* ============ LƯỚI GIỮA & PANEL PHẢI ============ */
const selectedIndex = computed(() => {
  if (!selectedFile.value) return -1

  return pagedItems.value.findIndex(f => f.id === selectedFile.value.id)
})

const canSelectPrev = computed(() => pagedItems.value.length > 1 && selectedIndex.value >= 0)
const canSelectNext = computed(() => pagedItems.value.length > 1 && selectedIndex.value >= 0)

function onSelectFile(file) {
  selectedFile.value = file
  isRightSidebarOpen.value = true
}

function stepSelectedFile(offset) {
  const len = pagedItems.value.length
  if (len <= 1) return

  const cur = selectedIndex.value >= 0 ? selectedIndex.value : 0

  selectedFile.value = pagedItems.value[(cur + offset + len) % len]
}

async function onAssetUpdated(updatedAsset) {
  if (updatedAsset)
    selectedFile.value = updatedAsset

  await Promise.all([store.loadFolders(), store.loadStats()])
}

function clearSelectionId(id) {
  if (!selectedIds.value.has(id))
    return

  const next = new Set(selectedIds.value)

  next.delete(id)
  selectedIds.value = next
}

async function onAssetDeleted(deletedId) {
  clearSelectionId(deletedId)
  await syncPaginationAfterRemoval()
}

async function onAssetRestored(restoredAsset) {
  if (restoredAsset?.id)
    clearSelectionId(restoredAsset.id)

  await syncPaginationAfterRemoval()
}

function toggleSelected(file) {
  const s = new Set(selectedIds.value)

  s.has(file.id) ? s.delete(file.id) : s.add(file.id)
  selectedIds.value = s
}

const allPageSelected = computed(() => (
  pagedItems.value.length > 0 && pagedItems.value.every(f => selectedIds.value.has(f.id))
))

const somePageSelected = computed(() => (
  pagedItems.value.some(f => selectedIds.value.has(f.id)) && !allPageSelected.value
))

function toggleSelectAllOnPage() {
  const next = new Set(selectedIds.value)
  if (allPageSelected.value) {
    for (const item of pagedItems.value)
      next.delete(item.id)
  } else {
    for (const item of pagedItems.value)
      next.add(item.id)
  }
  selectedIds.value = next
}

const selectedAssets = computed(() => pagedItems.value.filter(f => selectedIds.value.has(f.id)))
const selectedSizeText = computed(() => fmtSize(store.selectedSizeBytes(selectedAssets.value)))

/* ============ ACTION: UPLOAD / DELETE / RESTORE / MOVE / AI ============ */
function showNotice(text, color = 'success') {
  snackbar.show(text, { color })
}

/* Kiểm tra sự kiện kéo-thả có mang file thật từ máy người dùng không. */
function hasDragFiles(event) {
  return Array.from(event?.dataTransfer?.types || []).includes('Files')
}

/* Đảm bảo bộ lọc & trang hiện tại cho phép asset vừa upload hiển thị ở đầu cột giữa. */
async function syncViewAfterUpload(uploaded) {
  if (!uploaded.length) {
    uploadingFiles.value = []

    return
  }

  const hasOnlyAiAssets = uploaded.every(a => Boolean(a?.ai_generation))

  const incompatQuick = activeQuickFilter.value === 'trash'
    || activeQuickFilter.value === 'shared'
    || (activeQuickFilter.value === 'ai' && !hasOnlyAiAssets)

  const incompatKind = Boolean(kindFilter.value && uploaded.some(a => a.kind !== kindFilter.value))
  const incompatFolder = Boolean(activeFolder.value && uploaded.every(a => a.folder !== activeFolder.value))
  const needsReset = incompatQuick || Boolean(searchQuery.value) || incompatKind || sortFilter.value !== 'newest' || store.pagination.page !== 1 || incompatFolder

  if (needsReset) {
    suppressFilterWatch = true
    if (incompatQuick) {
      activeQuickFilter.value = 'all'
      store.filters.quick = ''
      store.filters.trashed = ''
    }
    if (searchQuery.value) {
      searchQuery.value = ''
      store.filters.search = ''
    }
    if (incompatKind) {
      kindFilter.value = ''
      store.filters.kind = ''
    }
    if (sortFilter.value !== 'newest') {
      sortFilter.value = 'newest'
      store.pagination.sortBy = 'id'
      store.pagination.orderBy = 'desc'
    }
    if (incompatFolder) {
      activeFolder.value = ''
      store.filters.folder = ''
    }
    store.pagination.page = 1
    await nextTick()
    suppressFilterWatch = false
    await store.refresh()
  }

  // Hoán đổi đồng thời card loading -> card asset thật trong 1 tick render
  // để không bao giờ hiện song song cả ô loading lẫn ô ảnh vừa tải lên.
  store.prependUploaded(uploaded)
  uploadingFiles.value = []
  selectedFile.value = uploaded[0]
  isRightSidebarOpen.value = true

  await nextTick()
  if (gridScrollRef.value?.$el)
    gridScrollRef.value.$el.scrollTop = 0
  gridScrollRef.value?.ps?.update()
}

/* Upload 1 hoặc nhiều file -> đưa ngay vào cột giữa và mở panel chi tiết. */
async function uploadFiles(fileList) {
  const files = Array.from(fileList || [])
  if (!files.length || uploading.value)
    return

  const invalid = files.find(f => f.size <= 0 || f.size > MAX_UPLOAD_BYTES)
  if (invalid) {
    showNotice(
      invalid.size <= 0
        ? `Tệp "${invalid.name}" rỗng (0 byte), không thể tải lên.`
        : `Tệp "${invalid.name}" vượt quá giới hạn 50 MB.`,
      'error',
    )

    return
  }

  const targetFolder = activeFolder.value || 'root'

  uploading.value = true
  uploadingFiles.value = files.map((f, idx) => ({
    key: `uploading-${Date.now()}-${idx}`,
    name: f.name,
    size: f.size,
  }))

  try {
    let uploaded = []
    if (files.length === 1) {
      const asset = await store.upload(files[0], { folder: targetFolder }, { prepend: false })
      if (asset)
        uploaded = [asset]
    } else {
      uploaded = await store.uploadMany(files, { folder: targetFolder }, { prepend: false }) || []
    }

    await syncViewAfterUpload(uploaded)
    uploading.value = false
    await Promise.all([store.loadFolders(), store.loadStats()])

    if (uploaded.length === 1)
      showNotice(`Đã tải lên "${uploaded[0].title}" và đưa vào cột giữa.`)
    else if (uploaded.length > 1)
      showNotice(`Đã tải lên ${uploaded.length} tệp tin vào cột giữa.`)
  } catch (err) {
    const message = err?.status === 413
      ? 'Tệp vượt quá giới hạn dung lượng upload của máy chủ.'
      : firstErrorMessage(err)

    showNotice(message, 'error')
  } finally {
    uploading.value = false
    uploadingFiles.value = []
  }
}

function openAiGenerateDialog() {
  aiInitialPrompt.value = ''
  aiInitialStyle.value = ''
  aiInitialAspectRatio.value = ''
  isAiGenerateDialogOpen.value = true
}

function onGenerateFromPrompt({ prompt, style, aspectRatio }) {
  aiInitialPrompt.value = prompt || ''
  aiInitialStyle.value = style || ''
  aiInitialAspectRatio.value = aspectRatio || ''
  isAiGenerateDialogOpen.value = true
}

/* Đưa ảnh AI vừa lưu từ dialog vào đầu cột giữa, cập nhật cây thư mục và chọn xem chi tiết. */
async function onAiImageSaved(asset) {
  if (!asset?.id)
    return

  await syncViewAfterUpload([asset])
  await Promise.all([store.loadFolders(), store.loadStats()])
  showNotice(`Đã lưu ảnh AI "${asset.title}" vào thư viện.`)
}

function onUploadClick() {
  fileInput.value?.click()
}

async function onFilesChosen(event) {
  const files = Array.from(event.target.files || [])

  event.target.value = ''        // cho phép chọn lại cùng file
  await uploadFiles(files)
}

function onGridDragEnter(event) {
  if (!hasDragFiles(event))
    return

  dragCounter++
  isDraggingOver.value = true
}

function onGridDragOver(event) {
  if (hasDragFiles(event))
    isDraggingOver.value = true
}

function onGridDragLeave() {
  dragCounter = Math.max(0, dragCounter - 1)
  if (dragCounter === 0)
    isDraggingOver.value = false
}

async function onGridDrop(event) {
  dragCounter = 0
  isDraggingOver.value = false
  if (!hasDragFiles(event))
    return

  await uploadFiles(event.dataTransfer?.files)
}

async function syncPaginationAfterRemoval() {
  if (!pagedItems.value.length && store.pagination.page > 1)
    store.pagination.page -= 1

  await Promise.all([store.refresh(), store.loadFolders(), store.loadStats()])
}

async function runBulkAssetMutation({ loadingRef, requireTrash, mutate, formatMessage, closeConfirm = false }) {
  const isTrash = activeQuickFilter.value === 'trash'
  if (!selectedIds.value.size || isTrash !== requireTrash)
    return

  const ids = [...selectedIds.value]

  loadingRef.value = true
  try {
    await Promise.all(ids.map(mutate))
    if (closeConfirm)
      isForceDeleteConfirmOpen.value = false
    selectedIds.value = new Set()
    await syncPaginationAfterRemoval()
    selectedFile.value = pagedItems.value[0] || null
    showNotice(formatMessage(ids.length))
  } catch (err) {
    showNotice(firstErrorMessage(err), 'error')
  } finally {
    loadingRef.value = false
  }
}

const onDeleteSelected = () => runBulkAssetMutation({
  loadingRef: deleting,
  requireTrash: false,
  mutate: id => store.deleteAsset(id),
  formatMessage: n => `Đã chuyển ${n} tệp tin vào thùng rác.`,
})

const onRestoreSelected = () => runBulkAssetMutation({
  loadingRef: restoring,
  requireTrash: true,
  mutate: id => store.restoreAsset(id),
  formatMessage: n => `Đã khôi phục ${n} tệp tin từ thùng rác.`,
})

const onForceDeleteSelected = () => runBulkAssetMutation({
  loadingRef: deleting,
  requireTrash: true,
  mutate: id => store.forceDeleteAsset(id),
  formatMessage: n => `Đã xóa vĩnh viễn ${n} tệp tin.`,
  closeConfirm: true,
})

async function onBulkMoveFolder(folder) {
  if (!selectedIds.value.size) return

  movingFolder.value = true
  try {
    const res = await store.bulkMoveFolder([...selectedIds.value], folder)

    isMoveFolderOpen.value = false
    selectedIds.value = new Set()
    await store.loadStats()
    showNotice(`Đã chuyển ${res?.updated ?? 0} tệp tin sang thư mục "${res?.folder || folder}".`)
  } catch (err) {
    showNotice(firstErrorMessage(err), 'error')
  } finally {
    movingFolder.value = false
  }
}
</script>

<template>
  <VLayout
    class="media-app-layout"
    style="z-index: 0"
  >
    <VMain class="media-main">
      <VCard
        flat
        class="media-content h-100 d-flex flex-column"
      >
        <VRow
          no-gutters
          class="media-row flex-grow-1"
        >
          <!-- ============ CỘT TRÁI: ĐIỀU HƯỚNG (col-md-2) ============ -->
          <VCol
            cols="12"
            md="2"
            class="border-e d-flex flex-column media-col"
          >
            <PerfectScrollbar
              ref="leftScrollRef"
              :options="{ wheelPropagation: false, suppressScrollX: true }"
              class="media-left-scroll pa-4"
            >
              <!-- Bộ lọc nhanh -->
              <div class="d-flex flex-column gap-2">
                <div
                  v-for="item in quickFilters"
                  :key="item.id"
                  class="nav-item rounded pa-2 d-flex align-center justify-space-between gap-2 cursor-pointer"
                  :class="{ 'nav-item--active': activeQuickFilter === item.id }"
                  @click="selectQuickFilter(item.id)"
                >
                  <div class="d-flex align-center flex-grow-1 media-truncate-wrap">
                    <VIcon
                      :icon="item.icon"
                      size="18"
                      :color="activeQuickFilter === item.id ? 'white' : undefined"
                      class="me-2 flex-shrink-0"
                    />
                    <span
                      class="text-body-1 font-weight-medium text-truncate"
                      :class="activeQuickFilter === item.id ? 'text-white' : 'text-high-emphasis'"
                    >
                      {{ item.name }}
                    </span>
                  </div>
                  <VChip
                    v-if="item.count !== null && item.count !== undefined"
                    size="x-small"
                    :variant="activeQuickFilter === item.id ? 'flat' : 'tonal'"
                    :color="activeQuickFilter === item.id ? undefined : 'secondary'"
                    :class="activeQuickFilter === item.id ? 'nav-count--active flex-shrink-0' : 'flex-shrink-0'"
                    label
                  >
                    {{ item.count }}
                  </VChip>
                </div>
              </div>

              <VDivider class="my-4" />

              <!-- Cây thư mục -->
              <div class="d-flex justify-space-between align-center mb-2">
                <span class="text-caption font-weight-medium text-medium-emphasis text-uppercase">
                  Thư mục
                </span>
                <VBtn
                  v-if="activeFolder"
                  variant="text"
                  size="x-small"
                  color="secondary"
                  @click="selectFolder({ id: '' })"
                >
                  Bỏ lọc
                </VBtn>
              </div>

              <div class="d-flex flex-column gap-2 media-folder-tree">
                <MediaFolderTreeItem
                  v-for="folder in folderTree"
                  :key="folder.id"
                  :node="folder"
                  :active-folder="activeFolder"
                  :expanded-folders="expandedFolders"
                  @select="selectFolder"
                  @toggle="toggleFolderExpand"
                />
                <p
                  v-if="!folderTree.length"
                  class="text-caption text-medium-emphasis px-2 py-1"
                >
                  Chưa có thư mục nào
                </p>
              </div>
            </PerfectScrollbar>

            <!-- Dung lượng lưu trữ cố định dưới cùng cột trái (tổng toàn thư viện hoặc thùng rác) -->
            <VDivider class="flex-shrink-0" />
            <div class="pa-4 flex-shrink-0">
              <div class="text-body-1 font-weight-medium text-high-emphasis mb-2">
                {{ footerStats.label }}
              </div>
              <div class="d-flex justify-space-between align-center text-caption text-medium-emphasis">
                <span>{{ fmtSize(footerStats.sizeBytes) }}</span>
                <span class="font-weight-medium text-high-emphasis">{{ footerStats.filesCount }} tệp</span>
              </div>
            </div>
          </VCol>

          <!-- ============ CỘT GIỮA: LƯỚI MEDIA (col-md-8) ============ -->
          <VCol
            cols="12"
            :md="isRightSidebarOpen ? 8 : 10"
            class="d-flex flex-column media-col"
          >
            <!-- Header trang + nút -->
            <div class="d-flex flex-wrap justify-start justify-sm-space-between align-center gap-y-4 gap-x-6 pa-4 flex-shrink-0">
              <h4 class="text-h4 font-weight-medium">
                Thư viện media
              </h4>
              <div class="d-flex gap-3 align-center flex-wrap">
                <input
                  ref="fileInput"
                  type="file"
                  multiple
                  class="d-none"
                  @change="onFilesChosen"
                >
                <VBtn
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-wand"
                  @click="openAiGenerateDialog"
                >
                  Tạo ảnh bằng AI
                </VBtn>
                <VBtn
                  color="primary"
                  prepend-icon="tabler-upload"
                  :loading="uploading"
                  @click="onUploadClick"
                >
                  Tải lên
                </VBtn>
              </div>
            </div>
            <VDivider class="flex-shrink-0" />

            <!-- Toolbar tìm kiếm + lọc + view (đứng yên) -->
            <div class="d-flex align-center flex-wrap gap-3 pa-4 flex-shrink-0">
              <AppTextField
                v-model="searchQuery"
                placeholder="Tìm kiếm tệp tin..."
                prepend-inner-icon="tabler-search"
                clearable
                density="compact"
                style="min-inline-size: 200px"
                class="flex-grow-1"
              />
              <AppSelect
                v-model="kindFilter"
                :items="kindOptions"
                density="compact"
                style="inline-size: 140px"
              />
              <AppSelect
                v-model="sortFilter"
                :items="sortOptions"
                density="compact"
                style="inline-size: 130px"
              />
              <div class="d-flex align-center border rounded">
                <VBtn
                  :variant="viewMode === 'grid' ? 'flat' : 'text'"
                  :color="viewMode === 'grid' ? 'primary' : 'secondary'"
                  icon="tabler-layout-grid"
                  size="small"
                  class="rounded-0"
                  @click="viewMode = 'grid'"
                />
                <VBtn
                  :variant="viewMode === 'list' ? 'flat' : 'text'"
                  :color="viewMode === 'list' ? 'primary' : 'secondary'"
                  icon="tabler-list"
                  size="small"
                  class="rounded-0"
                  @click="viewMode = 'list'"
                />
              </div>
            </div>
            <VDivider class="flex-shrink-0" />

            <!-- Vùng lưới media: skeleton card khi nạp lần đầu, progress bar mỏng khi lọc/upload, kéo-thả trực tiếp vào cột giữa -->
            <div
              class="media-grid-body d-flex flex-column position-relative"
              @dragenter.prevent="onGridDragEnter"
              @dragover.prevent="onGridDragOver"
              @dragleave.prevent="onGridDragLeave"
              @drop.prevent="onGridDrop"
            >
              <VProgressLinear
                v-if="(store.loading || uploading) && (pagedItems.length || uploadingFiles.length)"
                indeterminate
                color="primary"
                height="3"
                class="media-grid-progress"
              />

              <div
                v-if="isDraggingOver"
                class="media-drop-overlay d-flex flex-column align-center justify-center text-center pa-6"
              >
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="56"
                  class="mb-3"
                >
                  <VIcon
                    icon="tabler-cloud-upload"
                    size="28"
                  />
                </VAvatar>
                <div class="text-h6 font-weight-medium text-primary mb-1">
                  Thả tệp tin vào đây để tải lên
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ activeFolder ? `Lưu vào thư mục "${activeFolder}" và đưa ngay vào cột giữa` : 'Tệp tải lên sẽ đưa ngay vào đầu cột giữa' }}
                </div>
              </div>

              <PerfectScrollbar
                ref="gridScrollRef"
                :options="{ wheelPropagation: false, suppressScrollX: true }"
                class="media-grid-scroll pa-5"
              >
                <!-- Loading lần đầu: Skeleton theo chế độ xem Grid hoặc List -->
                <template v-if="store.loading && !pagedItems.length && !uploadingFiles.length">
                  <div
                    v-if="viewMode === 'list'"
                    class="border rounded overflow-hidden"
                  >
                    <div
                      v-for="n in 8"
                      :key="`list-skeleton-${n}`"
                      class="d-flex align-center gap-3 px-4 py-3 border-b"
                    >
                      <VSkeletonLoader
                        type="avatar"
                        class="bg-transparent"
                      />
                      <VSkeletonLoader
                        type="text"
                        class="flex-grow-1 bg-transparent"
                      />
                    </div>
                  </div>
                  <div
                    v-else
                    class="media-grid"
                  >
                    <div
                      v-for="n in 12"
                      :key="`skeleton-${n}`"
                      class="media-card rounded border pa-2"
                    >
                      <div class="rounded overflow-hidden mb-2 thumb-wrap thumb-square">
                        <VSkeletonLoader
                          type="image"
                          class="media-skeleton-thumb h-100 w-100 bg-transparent"
                        />
                      </div>
                      <VSkeletonLoader
                        type="text"
                        class="media-skeleton-line bg-transparent mb-1"
                      />
                      <VSkeletonLoader
                        type="text"
                        class="media-skeleton-line media-skeleton-line--short bg-transparent"
                      />
                    </div>
                  </div>
                </template>

                <!-- Empty state -->
                <div
                  v-else-if="!pagedItems.length && !uploadingFiles.length"
                  class="d-flex flex-column align-center justify-center pa-12 text-center"
                >
                  <VAvatar
                    color="secondary"
                    variant="tonal"
                    size="56"
                    class="mb-4"
                  >
                    <VIcon
                      icon="tabler-photo-off"
                      size="28"
                    />
                  </VAvatar>
                  <h6 class="text-h6 mb-1">
                    Chưa có tệp tin nào
                  </h6>
                  <p class="text-body-2 text-medium-emphasis mb-4">
                    {{ activeQuickFilter === 'trash'
                      ? 'Thùng rác trống — các asset đã xóa sẽ hiện ở đây.'
                      : 'Kéo thả tệp vào đây hoặc bấm Tải lên để đưa ngay vào thư viện.' }}
                  </p>
                  <VBtn
                    v-if="activeQuickFilter !== 'trash'"
                    color="primary"
                    prepend-icon="tabler-upload"
                    :loading="uploading"
                    @click="onUploadClick"
                  >
                    Tải lên
                  </VBtn>
                </div>

                <!-- Chế độ xem Danh sách (List view) -->
                <div
                  v-else-if="viewMode === 'list'"
                  class="media-list-wrap border rounded overflow-hidden"
                  :class="{ 'media-grid--loading': store.loading }"
                >
                  <VTable class="media-list-table text-no-wrap">
                    <thead>
                      <tr>
                        <th style="inline-size: 44px;">
                          <VCheckboxBtn
                            :model-value="allPageSelected"
                            :indeterminate="somePageSelected"
                            color="primary"
                            density="compact"
                            aria-label="Chọn tất cả tệp trên trang"
                            @click.stop="toggleSelectAllOnPage"
                          />
                        </th>
                        <th>Tệp tin</th>
                        <th>Thư mục</th>
                        <th>Loại</th>
                        <th>Quyền</th>
                        <th>Dung lượng</th>
                        <th>Ngày tạo</th>
                        <th class="text-end">
                          Thao tác
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr
                        v-for="item in uploadingFiles"
                        :key="item.key"
                        class="media-list-row media-card--uploading"
                      >
                        <td>
                          <VProgressCircular
                            indeterminate
                            color="primary"
                            size="18"
                            width="2"
                          />
                        </td>
                        <td colspan="4">
                          <div class="d-flex align-center gap-3">
                            <span class="text-body-2 font-weight-medium text-primary">
                              Đang tải lên: {{ item.name }}
                            </span>
                          </div>
                        </td>
                        <td class="text-caption text-medium-emphasis">
                          {{ fmtSize(item.size) }}
                        </td>
                        <td colspan="2" />
                      </tr>

                      <tr
                        v-for="file in pagedItems"
                        :key="file.id"
                        class="media-list-row cursor-pointer"
                        :class="{ 'media-list-row--selected': selectedFile && selectedFile.id === file.id }"
                        @click="onSelectFile(file)"
                      >
                        <td>
                          <VCheckboxBtn
                            :model-value="selectedIds.has(file.id)"
                            color="primary"
                            density="compact"
                            @click.stop="toggleSelected(file)"
                          />
                        </td>
                        <td>
                          <div class="d-flex align-center gap-3 py-1">
                            <div class="media-list-thumb rounded overflow-hidden flex-shrink-0">
                              <VImg
                                v-if="file.kind === 'image' && thumbOf(file)"
                                :src="thumbOf(file)"
                                cover
                                class="h-100 w-100"
                              />
                              <div
                                v-else
                                class="d-flex align-center justify-center h-100 w-100"
                                :class="kindMeta(file.kind).bgClass || 'bg-secondary'"
                              >
                                <VIcon
                                  :icon="kindMeta(file.kind).icon"
                                  size="18"
                                  color="white"
                                />
                              </div>
                            </div>
                            <div class="media-list-title">
                              <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate">
                                {{ file.title }}
                              </div>
                              <div class="text-caption text-medium-emphasis text-truncate">
                                {{ extOf(file) || file.mime || kindMeta(file.kind).label }}
                                <template v-if="file.width && file.height">
                                  • {{ file.width }}×{{ file.height }}
                                </template>
                              </div>
                            </div>
                          </div>
                        </td>
                        <td class="text-body-2 text-medium-emphasis">
                          <VChip
                            size="x-small"
                            variant="tonal"
                            color="secondary"
                            prepend-icon="tabler-folder"
                          >
                            {{ file.folder || 'root' }}
                          </VChip>
                        </td>
                        <td class="text-caption text-medium-emphasis">
                          {{ kindMeta(file.kind).label }}
                        </td>
                        <td>
                          <VChip
                            size="x-small"
                            :color="file.visibility === 'private' ? 'warning' : 'success'"
                            variant="tonal"
                          >
                            {{ file.visibility === 'private' ? 'Riêng tư' : 'Công khai' }}
                          </VChip>
                        </td>
                        <td class="text-caption text-medium-emphasis">
                          {{ fmtSize(file.size) }}
                        </td>
                        <td class="text-caption text-medium-emphasis">
                          <div class="d-flex align-center flex-wrap gap-1">
                            <span>{{ fmtDate(file.created_at) }}</span>
                            <VChip
                              v-if="file.google_drive?.file_id"
                              size="x-small"
                              color="#1A73E8"
                              variant="tonal"
                            >
                              <template #prepend>
                                <GoogleDriveLogo
                                  :size="13"
                                  class="me-1"
                                />
                              </template>
                              Google Drive
                            </VChip>
                          </div>
                        </td>
                        <td class="text-end">
                          <IconBtn
                            size="small"
                            aria-label="Xem chi tiết"
                            @click.stop="onSelectFile(file)"
                          >
                            <VIcon icon="tabler-eye" />
                          </IconBtn>
                        </td>
                      </tr>
                    </tbody>
                  </VTable>
                </div>

                <!-- Chế độ xem Lưới (Grid view) -->
                <div
                  v-else
                  class="media-grid"
                  :class="{ 'media-grid--loading': store.loading }"
                >
                  <!-- Card tạm trong lúc file đang tải lên cột giữa -->
                  <div
                    v-for="item in uploadingFiles"
                    :key="item.key"
                    class="media-card media-card--uploading rounded border pa-2"
                  >
                    <div class="rounded overflow-hidden mb-2 thumb-wrap thumb-square d-flex flex-column align-center justify-center pa-2 text-center">
                      <VProgressCircular
                        indeterminate
                        color="primary"
                        size="28"
                        width="3"
                        class="mb-2"
                      />
                      <span class="text-caption text-primary font-weight-medium">
                        Đang tải lên...
                      </span>
                    </div>
                    <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate mb-1">
                      {{ item.name }}
                    </div>
                    <div class="text-caption text-medium-emphasis text-truncate">
                      {{ fmtSize(item.size) }}
                    </div>
                  </div>

                  <div
                    v-for="file in pagedItems"
                    :key="file.id"
                    class="media-card rounded border pa-2 cursor-pointer"
                    :class="{ 'media-card--selected': selectedFile && selectedFile.id === file.id }"
                    @click="onSelectFile(file)"
                  >
                    <div class="media-card-body">
                      <!-- Thumbnail (vuông) — checkbox + menu phủ lên góc ảnh -->
                      <div class="position-relative rounded overflow-hidden mb-2 thumb-wrap thumb-square">
                        <VImg
                          v-if="file.kind === 'image' && thumbOf(file)"
                          :src="thumbOf(file)"
                          aspect-ratio="1"
                          class="h-100 w-100"
                        />
                        <div
                          v-else-if="file.kind === 'image'"
                          class="thumb-fallback d-flex align-center justify-center text-medium-emphasis"
                        >
                          <VIcon
                            icon="tabler-photo-off"
                            size="32"
                          />
                        </div>
                        <div
                          v-else
                          class="thumb-fallback d-flex align-center justify-center"
                          :class="kindMeta(file.kind).bgClass"
                        >
                          <VIcon
                            :icon="kindMeta(file.kind).icon"
                            size="32"
                            color="white"
                          />
                        </div>

                        <!-- Checkbox góc trên-trái -->
                        <div class="thumb-corner thumb-corner--tl">
                          <VCheckboxBtn
                            :model-value="selectedIds.has(file.id)"
                            color="primary"
                            density="compact"
                            class="ma-0 pa-0 bg-surface rounded"
                            @click.stop="toggleSelected(file)"
                          />
                        </div>
                        <!-- Menu góc trên-phải -->
                        <div class="thumb-corner thumb-corner--tr">
                          <IconBtn
                            size="x-small"
                            class="bg-surface"
                            @click.stop="onSelectFile(file)"
                          >
                            <VIcon icon="tabler-dots-vertical" />
                          </IconBtn>
                        </div>

                        <span
                          v-if="file.kind !== 'image' && extOf(file)"
                          class="media-badge"
                        >
                          {{ extOf(file) }}
                        </span>
                        <span
                          v-if="file.kind === 'video' && fmtDuration(file.duration_ms)"
                          class="media-badge media-badge--dur d-flex align-center"
                        >
                          <VIcon
                            icon="tabler-player-play"
                            size="10"
                            color="white"
                            class="me-1"
                          />
                          {{ fmtDuration(file.duration_ms) }}
                        </span>
                      </div>

                      <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate mb-1">
                        {{ file.title }}
                      </div>
                      <div class="d-flex align-center flex-wrap gap-1 text-caption text-medium-emphasis">
                        <span class="text-truncate">
                          {{ fmtSize(file.size) }} • {{ fmtDate(file.created_at) }}
                        </span>
                        <VChip
                          v-if="file.google_drive?.file_id"
                          size="x-small"
                          color="#1A73E8"
                          variant="tonal"
                          class="flex-shrink-0"
                        >
                          <template #prepend>
                            <GoogleDriveLogo
                              :size="13"
                              class="me-1"
                            />
                          </template>
                          Google Drive
                        </VChip>
                      </div>
                    </div>
                  </div>
                </div>
              </PerfectScrollbar>
            </div>

            <VDivider
              v-if="selectedIds.size"
              class="flex-shrink-0"
            />

            <!-- Thanh thao tác trên item đã chọn (đứng yên) -->
            <div
              v-if="selectedIds.size"
              class="d-flex align-center flex-wrap gap-2 px-4 py-2 flex-shrink-0"
            >
              <span class="text-body-2 font-weight-medium text-high-emphasis me-1">
                {{ selectedIds.size }} tệp tin đã chọn
              </span>
              <span class="text-caption text-medium-emphasis me-2">({{ selectedSizeText }})</span>

              <template v-if="activeQuickFilter === 'trash'">
                <VBtn
                  variant="tonal"
                  color="success"
                  size="small"
                  prepend-icon="tabler-restore"
                  :loading="restoring"
                  :disabled="deleting"
                  @click="onRestoreSelected"
                >
                  Khôi phục
                </VBtn>
                <VBtn
                  variant="tonal"
                  color="error"
                  size="small"
                  prepend-icon="tabler-trash-x"
                  :loading="deleting"
                  :disabled="restoring"
                  @click="isForceDeleteConfirmOpen = true"
                >
                  Xóa vĩnh viễn
                </VBtn>
              </template>

              <template v-else>
                <VBtn
                  variant="tonal"
                  color="primary"
                  size="small"
                  prepend-icon="tabler-folder-share"
                  :disabled="deleting"
                  @click="isMoveFolderOpen = true"
                >
                  Chuyển thư mục
                </VBtn>
                <VBtn
                  variant="tonal"
                  color="error"
                  size="small"
                  prepend-icon="tabler-trash"
                  :loading="deleting"
                  @click="onDeleteSelected"
                >
                  Xóa
                </VBtn>
              </template>

              <VBtn
                variant="tonal"
                color="secondary"
                size="small"
                :disabled="deleting || restoring"
                @click="selectedIds = new Set()"
              >
                Bỏ chọn
              </VBtn>
            </div>

            <TablePagination
              v-model:page="page"
              :items-per-page="store.pagination.itemsPerPage"
              :total-items="store.total"
              class="flex-shrink-0"
            />
          </VCol>

          <!-- ============ CỘT PHẢI: CHI TIẾT (col-md-2) ============ -->
          <VCol
            v-if="isRightSidebarOpen"
            cols="12"
            md="2"
            class="border-s d-flex flex-column media-col"
          >
            <MediaDetailSidebar
              :asset="selectedFile"
              :can-prev="canSelectPrev"
              :can-next="canSelectNext"
              :trashed="activeQuickFilter === 'trash'"
              @prev="stepSelectedFile(-1)"
              @next="stepSelectedFile(1)"
              @updated="onAssetUpdated"
              @deleted="onAssetDeleted"
              @restored="onAssetRestored"
              @generate-from-prompt="onGenerateFromPrompt"
              @close="isRightSidebarOpen = false"
            />
          </VCol>
        </VRow>
      </VCard>
    </VMain>

    <AiGenerateImageDialog
      v-model="isAiGenerateDialogOpen"
      :folder="activeFolder || 'root'"
      :initial-prompt="aiInitialPrompt"
      :initial-style="aiInitialStyle"
      :initial-aspect-ratio="aiInitialAspectRatio"
      @saved="onAiImageSaved"
    />

    <MediaConfirmDialog
      v-model="isForceDeleteConfirmOpen"
      title="Xóa vĩnh viễn tệp tin"
      :message="`Bạn chắc chắn muốn xóa vĩnh viễn ${selectedIds.size} tệp tin đã chọn? File vật lý và dữ liệu liên kết sẽ bị xóa hoàn toàn, không thể khôi phục.`"
      confirm-text="Xóa vĩnh viễn"
      :loading="deleting"
      @confirm="onForceDeleteSelected"
    />

    <MediaMoveFolderDialog
      v-model="isMoveFolderOpen"
      :folders="store.folders"
      :selected-count="selectedIds.size"
      :initial-folder="activeFolder || 'root'"
      :loading="movingFolder"
      @submit="onBulkMoveFolder"
    />
  </VLayout>
</template>

<style scoped lang="scss">
@use "@styles/variables/vuetify";
@use "@core-scss/base/mixins";

/* Khung app media: đổ bóng + bo góc theo biến card chuẩn Vuexy (giống email-app-layout). */
.media-app-layout {
  border-radius: vuetify.$card-border-radius;
  min-block-size: 100%;

  @include mixins.elevation(vuetify.$card-elevation);
}

/* Card nội dung: flat + bo góc mép tiếp giáp = 0. */
.media-content {
  border-end-start-radius: 0;
  border-start-start-radius: 0;
  border-end-end-radius: 0;
}

/* Cố định chiều cao 100% khung viewport trên desktop (md >= 960px) để 3 cột
   giữ đúng chiều cao khung nhìn, cột giữa ghim phân trang và 2 cột bên cuộn độc lập. */
@media (min-width: 960px) {
  .media-app-layout {
    block-size: 100%;
    max-block-size: 100%;
    overflow: hidden !important;
  }

  .media-main {
    display: flex;
    flex: 1 1 0;
    flex-direction: column;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
    overflow: hidden;
  }

  .media-content,
  .media-row {
    flex: 1 1 0;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
    overflow: hidden;
  }

  .media-col {
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
    overflow: hidden;
  }
}

/* Mỗi VCol: flex-column + min-height:0 để PerfectScrollbar bên trong bound được. */
.media-col {
  min-block-size: 0;
  overflow: hidden;
}

/* Giữ vùng chữ cắt ngắn đúng chiều rộng trong flex container cột trái. */
.media-truncate-wrap {
  min-inline-size: 0;
}

/* Khung bọc lưới giữa: giữ min-height:0 để thanh progress mỏng ghim trên đỉnh không đẩy bố cục. */
.media-grid-body {
  flex: 1 1 0;
  min-block-size: 0;
  overflow: hidden;
}

.media-grid-progress {
  position: absolute;
  z-index: 3;
  inset-block-start: 0;
  inset-inline: 0;
}

.media-drop-overlay {
  position: absolute;
  z-index: 4;
  border: 2px dashed rgb(var(--v-theme-primary));
  border-radius: 8px;
  background: rgba(var(--v-theme-surface), 0.92);
  inset: 12px;
  pointer-events: none;
}

.media-card--uploading {
  border-style: dashed !important;
  border-color: rgba(var(--v-theme-primary), 0.5) !important;
  background: rgba(var(--v-theme-primary), 0.03);
}

/* Vùng cuộn co giãn của cột trái và lưới giữa (nhường phần cố định đầu/cuối cột). */
.media-left-scroll,
.media-grid-scroll {
  position: relative;
  flex: 1 1 0;
  min-block-size: 0;
}

/* Lưới media: 6 cột bằng nhau tuyệt đối (minmax(0,1fr) ngăn tên dài kéo giãn cột), mọi hàng cao đều nhau. */
.media-grid {
  display: grid;
  gap: 12px;
  grid-auto-rows: 1fr;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  transition: opacity 0.15s ease;
}

.media-grid--loading {
  opacity: 0.55;
  pointer-events: none;
}

.media-skeleton-thumb :deep(.v-skeleton-loader__image) {
  block-size: 100%;
  inline-size: 100%;
}

.media-skeleton-line :deep(.v-skeleton-loader__text) {
  margin-block: 4px;
  margin-inline: 0;
}

.media-skeleton-line--short :deep(.v-skeleton-loader__text) {
  inline-size: 65%;
  max-inline-size: 65%;
}
@media (max-width: 1280px) {
  .media-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}
@media (max-width: 900px) {
  .media-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 600px) {
  .media-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

/* Điều hướng trái (dùng chung cho quick-filter và MediaFolderTreeItem đệ quy). */
.nav-item,
.media-folder-tree :deep(.nav-item) {
  transition: background 0.15s ease;
}

/* Hover chỉ áp cho item CHƯA active — item đang active giữ nguyên màu primary. */
.nav-item:hover:not(.nav-item--active):not(.nav-item--parent):not(.nav-item--sub),
.media-folder-tree :deep(.nav-item:hover:not(.nav-item--active):not(.nav-item--parent):not(.nav-item--sub)) {
  background: rgba(var(--v-theme-primary), 0.06);
}
.nav-item--active {
  background: rgb(var(--v-theme-primary));
}
/* Item đang active khi hover: đậm hơn chút, không bị trắng bệt. */
.nav-item--active:hover {
  background: rgba(var(--v-theme-primary), 0.85);
}
.nav-item--parent:hover,
.media-folder-tree :deep(.nav-item--parent:hover) {
  background: rgba(var(--v-theme-primary), 0.16);
}
.nav-item--sub:hover,
.media-folder-tree :deep(.nav-item--sub:hover) {
  background: rgba(var(--v-theme-primary), 0.2);
}
.nav-item--parent,
.media-folder-tree :deep(.nav-item--parent) {
  background: rgba(var(--v-theme-primary), 0.08);
}
.nav-item--sub,
.media-folder-tree :deep(.nav-item--sub) {
  background: rgba(var(--v-theme-primary), 0.12);
}

/* Chip số lượng khi item active: nền trắng, chữ primary nổi trên nền tím. */
.nav-count--active {
  background: #fff !important;
  color: rgb(var(--v-theme-primary)) !important;
}

.media-card {
  display: flex;
  flex-direction: column;
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  block-size: 100%;
  min-inline-size: 0;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.media-card-body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-inline-size: 0;
}
.media-card:hover {
  border-color: rgb(var(--v-theme-primary));
  box-shadow: 0 4px 14px rgba(var(--v-theme-primary), 0.14);
}
.media-card--selected {
  border-color: rgb(var(--v-theme-primary)) !important;
  background: rgba(var(--v-theme-primary), 0.04);
  /* Viền chọn bằng box-shadow (không đổi border-width) -> item không co/nhảy chữ. */
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
}
/* Khi đã chọn + hover: giữ nguyên vòng xanh 1px + thêm glow — không đổi độ dày viền. */
.media-card--selected:hover {
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary)), 0 4px 14px rgba(var(--v-theme-primary), 0.18);
}

/* Khung thumbnail: nền xám sáng lộ ra ở phần dư khi ảnh không vuông. */
.thumb-wrap {
  background: rgba(var(--v-theme-on-surface), 0.08);
}

/* Ô thumbnail vuông: khung 1:1 + object-fit: contain -> cạnh dài nhất chiếm 100%, cạnh kia tự co theo tỷ lệ. */
.thumb-square {
  flex-shrink: 0;
  aspect-ratio: 1;
  inline-size: 100%;
}
.thumb-square :deep(.v-img__img) {
  object-fit: contain;
}

/* Hiệu ứng zoom nhẹ khi hover vào thumbnail. */
.thumb-square :deep(.v-img) {
  block-size: 100%;
  inline-size: 100%;
  transition: transform 0.3s ease;
  will-change: transform;
}
.thumb-square:hover :deep(.v-img) {
  transform: scale(1.08);
}
.thumb-fallback {
  inline-size: 100%;
  block-size: 100%;
  transition: transform 0.3s ease;
}
.thumb-square:hover .thumb-fallback {
  transform: scale(1.08);
}

/* Checkbox + menu phủ lên 2 góc trên của thumbnail vuông. */
.thumb-corner {
  position: absolute;
  z-index: 2;
}
.thumb-corner--tl { inset-block-start: 4px; inset-inline-start: 4px; }
.thumb-corner--tr { inset-block-start: 4px; inset-inline-end: 4px; }

.media-badge {
  position: absolute;
  inset-block-end: 6px;
  inset-inline-end: 6px;
  background: rgba(0, 0, 0, 0.65);
  color: #fff;
  font-size: 10px;
  font-weight: 500;
  padding: 1px 5px;
  border-radius: 4px;
}

.media-list-wrap {
  background: rgb(var(--v-theme-surface));
  transition: opacity 0.15s ease;
}

.media-list-table :deep(th) {
  font-size: 12px;
  text-transform: uppercase;
  letter-spacing: 0.4px;
}

.media-list-row {
  transition: background 0.12s ease;
}

.media-list-row:hover {
  background: rgba(var(--v-theme-primary), 0.04);
}

.media-list-row--selected {
  background: rgba(var(--v-theme-primary), 0.08);
}

.media-list-thumb {
  inline-size: 40px;
  block-size: 40px;
  background: rgba(var(--v-theme-on-surface), 0.08);
}

.media-list-title {
  max-inline-size: 260px;
  min-inline-size: 0;
}
</style>
