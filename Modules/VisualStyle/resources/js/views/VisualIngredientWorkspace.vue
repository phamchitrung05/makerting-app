<!--
  =====================================================================
  CHỨC NĂNG FILE: Workspace chính của trang Kho Chất liệu & Pinterest
  (`/admin/visual-style/ingredients` -> `VisualIngredientWorkspace`).
  =====================================================================
  Điều phối 3 khu vực chuyển mượt qua `useVisualIngredientStore`:
  1. Kho Chất liệu đã lưu (dán nhanh Ctrl+V, cắt ảnh, xem DNA, sửa thông tin, tạo và sửa bảng màu)
  2. Pinterest của tôi (Boards cá nhân & Secret Boards + Google Lens)
  3. Tìm & Khám phá mới (Serper Image Search + Google Lens)
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - switchArea, onSelectCategory, useVisualIngredientPaste, handleUploadFiles: nạp và lọc kho.
  - openPaletteDialog, handlePaletteSaved: nối thao tác bảng màu và thông báo kết quả.
  - Các hàm handle, open, toggle: điều phối chọn, giải mã, sửa, tìm ảnh và đồng bộ.
  - scheduleVectorRefresh, clearVectorRefreshTimer: cập nhật trạng thái tìm theo nghĩa.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): route, store và sự kiện → kho, dialog và thông báo.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase -- tên trường theo API backend */
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import VisualApprovedOrderIngestDialog from '../components/dialogs/VisualApprovedOrderIngestDialog.vue'
import VisualColorPaletteDialog from '../components/dialogs/VisualColorPaletteDialog.vue'
import VisualIngredientDnaDialog from '../components/dialogs/VisualIngredientDnaDialog.vue'
import VisualIngredientMetaDialog from '../components/dialogs/VisualIngredientMetaDialog.vue'
import VisualReferenceCropDialog from '../components/dialogs/VisualReferenceCropDialog.vue'
import VisualIngredientDiscoverSection from '../components/ingredients/VisualIngredientDiscoverSection.vue'
import VisualIngredientLibrarySection from '../components/ingredients/VisualIngredientLibrarySection.vue'
import VisualIngredientPinterestSection from '../components/ingredients/VisualIngredientPinterestSection.vue'
import { useVisualIngredientPaste } from '../composables/useVisualIngredientPaste'
import { visualIngredientApi } from '../services/visualIngredientApi'
import { visualStyleV2Api } from '../services/visualStyleV2Api'
import { useVisualIngredientStore } from '../stores/visualIngredient'

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()
const store = useVisualIngredientStore()
const taskCenterStore = useTaskCenterStore()

const approvedDialogOpen = shallowRef(false)
const paletteDialogOpen = shallowRef(false)
const paletteIngredient = shallowRef(null)
const cropDialogOpen = shallowRef(false)
const croppingRef = ref(null)
const cropForm = ref({ x: 0, y: 0, width: 1, height: 1 })
const metaDialogOpen = shallowRef(false)
const editingRef = ref(null)
const savingMeta = shallowRef(false)
const dnaDialogOpen = shallowRef(false)
const viewingRef = ref(null)
const busyId = shallowRef(null)
const importingPinUrl = shallowRef('')
let vectorRefreshTimer = null

useVisualIngredientPaste({
  enabled: () => store.activeArea === 'library' && !approvedDialogOpen.value && !cropDialogOpen.value && !metaDialogOpen.value && !dnaDialogOpen.value && !paletteDialogOpen.value,
  onFilesPasted: async files => {
    try {
      const created = await store.uploadFilesToCategory(files)
      if (created.length)
        snackbar.success(`Đã dán & lưu ${created.length} ảnh từ Clipboard vào ngăn '${store.targetPasteCategory}' (0đ LLM).`)
    }
    catch (e) {
      snackbar.error(firstErrorMessage(e) || 'Không thể dán ảnh từ Clipboard.')
    }
  },
})

/** CHỨC NĂNG: Mở biểu mẫu. INPUT: Chất liệu nguồn, bảng cần sửa hoặc null. OUTPUT: Hiện dialog. */
function openPaletteDialog(item = null) {
  paletteIngredient.value = item
  paletteDialogOpen.value = true
}

/**
 * CHỨC NĂNG: Báo kết quả lưu. INPUT: Phản hồi tạo hoặc sửa. OUTPUT: Thông báo cho người dùng.
 * SIDE EFFECT: Hẹn cập nhật trạng thái tìm kiếm nếu cần.
 */
function handlePaletteSaved({ created, reference }) {
  if (created === false) {
    snackbar.info('Bảng màu này đã có trong kho.')

    return
  }

  snackbar.success(created ? 'Đã lưu bảng màu.' : 'Đã cập nhật bảng màu.')
  if (reference?.latest_analysis && !reference.has_vector)
    scheduleVectorRefresh()
}

function switchArea(area) {
  store.activeArea = area
  if (area === 'pinterest' && !store.pinterestStatus)
    store.loadPinterestWorkspace(false)
}

function onSelectCategory(catVal) {
  store.filters.ingredient_category = catVal
  store.selectedIds = []
  store.fetchLibrary(1)
}

async function handleUploadFiles(files) {
  try {
    const created = await store.uploadFilesToCategory(files)
    if (created.length)
      snackbar.success(`Đã nạp ${created.length} chất liệu vào kho (0đ LLM).`)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || 'Tải ảnh chất liệu thất bại.')
  }
}

function toggleSelectLibraryId(id) {
  if (store.selectedIds.includes(id))
    store.selectedIds = store.selectedIds.filter(x => x !== id)
  else
    store.selectedIds = [...store.selectedIds, id]
}

async function handleBatchAnalyze() {
  if (!store.selectedIds.length)
    return

  try {
    const res = await store.batchAnalyzeSelected(store.selectedIds)

    store.selectedIds = []
    taskCenterStore.startPolling(4000, false)
    snackbar.success(`Đã xếp hàng giải mã DNA cho ${res?.tasks?.length || 0} chất liệu.`)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

function openCropDialog(item) {
  croppingRef.value = item

  const r = item?.crop_rect_json

  cropForm.value = r
    ? { x: Number(r.x ?? 0), y: Number(r.y ?? 0), width: Number(r.width ?? 1), height: Number(r.height ?? 1) }
    : { x: 0, y: 0, width: 1, height: 1 }
  cropDialogOpen.value = true
}

/**
 * Chỉ gửi loại thiết kế `print_label` với chất liệu là mẫu hoàn chỉnh (`full_design`).
 */
function resolveAnalyzeDesignType(item) {
  return item?.ingredient_category === 'full_design' ? 'print_label' : null
}

async function handleSaveCrop(reanalyze = false) {
  if (!croppingRef.value?.id)
    return

  const currentRef = croppingRef.value
  const isPalette = currentRef.ingredient_category === 'color_palette'
  const hadAnalysis = Boolean(currentRef.latest_analysis || currentRef.needs_reanalysis)

  busyId.value = currentRef.id
  try {
    await visualStyleV2Api.updateCrop(currentRef.id, {
      crop_rect: { ...cropForm.value },
      reanalyze,
      design_type: resolveAnalyzeDesignType(currentRef),
    })
    cropDialogOpen.value = false
    if (reanalyze) {
      taskCenterStore.startPolling(4000, false)
      snackbar.success(isPalette ? 'Đã lưu vùng cắt và xếp hàng đo lại màu.' : 'Đã lưu vùng crop & xếp hàng giải mã lại DNA.')
    }
    else if (hadAnalysis) {
      snackbar.success(isPalette ? 'Đã cập nhật vùng cắt. Hãy đo lại màu theo vùng mới.' : 'Đã cập nhật vùng crop. Ảnh cần giải mã lại để đồng bộ DNA với vùng mới.')
    }
    else {
      snackbar.success('Đã cập nhật vùng crop cho chất liệu.')
    }
    await store.fetchLibrary(store.pagination.current_page)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
  finally {
    busyId.value = null
  }
}

async function handleAnalyzeOne(item) {
  busyId.value = item.id
  try {
    await visualStyleV2Api.analyzeReference(item.id, resolveAnalyzeDesignType(item))
    taskCenterStore.startPolling(4000, false)
    snackbar.success(`Đã xếp hàng ${item.ingredient_category === 'color_palette' ? 'đo lại màu' : 'giải mã DNA'} cho chất liệu #${item.id}.`)
    await store.fetchLibrary(store.pagination.current_page)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
  finally {
    busyId.value = null
  }
}

async function handleCreateDraftStyle(item) {
  busyId.value = `draft-${item.id}`
  try {
    const res = await visualIngredientApi.createDraftStyle(item.id, { design_type: 'print_label' })
    const newId = res?.style?.id

    snackbar.success(`Đã tạo Visual Style Nháp "${res?.style?.name || ''}".`)
    if (newId)
      router.push(`/admin/visual-style/edit/${newId}`)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
  finally {
    busyId.value = null
  }
}

async function handleRevokeOne(item) {
  try {
    await store.revokeIngredient(item.id)
    snackbar.success(`Đã gỡ chất liệu #${item.id} khỏi kho hoạt động.`)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

/**
 * Hủy hẹn giờ nạp lại danh sách chờ cập nhật vector nếu đang tồn tại.
 */
function clearVectorRefreshTimer() {
  if (vectorRefreshTimer !== null) {
    clearTimeout(vectorRefreshTimer)
    vectorRefreshTimer = null
  }
}

/**
 * Lên lịch nạp lại danh sách một lần sau 6 giây để cập nhật trạng thái vector nền.
 */
function scheduleVectorRefresh() {
  clearVectorRefreshTimer()
  vectorRefreshTimer = setTimeout(async () => {
    vectorRefreshTimer = null
    if (store.activeArea !== 'library')
      return

    try {
      await store.fetchLibrary(store.pagination.current_page)
    }
    catch {
      // Bắt lỗi im lặng cho lần nạp nền tự động cập nhật vector.
    }
  }, 6000)
}

/**
 * Mở dialog xem chi tiết kết quả giải mã DNA của một chất liệu.
 */
function openDnaDialog(item) {
  if (!item?.latest_analysis)
    return

  viewingRef.value = item
  dnaDialogOpen.value = true
}

/**
 * Kích hoạt giải mã lại DNA ngay từ dialog xem DNA rồi đóng dialog.
 */
async function handleReanalyzeFromDnaDialog(ingredient) {
  if (!ingredient?.id)
    return

  await handleAnalyzeOne(ingredient)
  dnaDialogOpen.value = false
}

/**
 * Mở dialog sửa nhanh thông tin mô tả, ngăn và thẻ cho một chất liệu.
 */
function openMetaDialog(item) {
  editingRef.value = item
  metaDialogOpen.value = true
}

/**
 * Lưu thông tin metadata chất liệu qua store và hẹn nạp lại nếu đang chờ tạo vector nền.
 */
async function handleSaveMeta(payload) {
  if (!editingRef.value?.id)
    return

  savingMeta.value = true
  try {
    const updated = await store.updateIngredient(editingRef.value.id, payload)

    metaDialogOpen.value = false
    snackbar.success('Đã lưu thông tin chất liệu.')

    if (updated?.latest_analysis && !updated.has_vector)
      scheduleVectorRefresh()
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
  finally {
    savingMeta.value = false
  }
}

async function handleFindSimilarFromRef(item) {
  try {
    const res = await store.runSimilarDiscovery({
      referenceId: item.id,
      titleHint: item.title || '',
      category: item.ingredient_category,
    })

    window.scrollTo({ top: 0, behavior: 'smooth' })
    notifySimilarResult(res)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || 'Không tìm được ảnh tương tự.')
  }
}

async function handleFindSimilarFromPin(pin) {
  try {
    const res = await store.runSimilarDiscovery({
      imageUrl: pin.image_url,
      titleHint: pin.title || '',
      category: pin.mapped_category || store.activeBoard?.mapped_category || 'decoration_motif',
    })

    window.scrollTo({ top: 0, behavior: 'smooth' })
    notifySimilarResult(res)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || 'Không tìm được ảnh tương tự qua Google Lens.')
  }
}

function notifySimilarResult(res) {
  const count = Array.isArray(res?.items) ? res.items.length : 0
  if (count === 0) {
    snackbar.info('Google Lens chưa tìm thấy ảnh tương tự cho mẫu này, bạn có thể thử ảnh khác hoặc tìm theo chủ đề.')
  }
  else if (res?.mode === 'topic_fallback') {
    snackbar.info(`Ảnh gốc không có kết quả Lens trực tiếp — đã tự động gợi ý ${count} ảnh cùng chủ đề.`)
  }
}

async function handleSaveSinglePin(pin) {
  importingPinUrl.value = pin.image_url
  try {
    const targetCat = pin.mapped_category || store.activeBoard?.mapped_category || 'decoration_motif'

    const summary = await store.importChosenDiscoverItems([{
      image_url: pin.image_url,
      title: pin.title,
      source_link: pin.pin_url,
      external_source_id: pin.external_source_id,
      pinterest_board_id: store.activeBoard?.id || null,
    }], targetCat)

    if (summary?.imported_count > 0)
      snackbar.success('Đã lưu Pin vào Kho Chất liệu (0đ LLM).')
    else
      snackbar.info('Pin này đã tồn tại trong Kho Chất liệu.')
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
  finally {
    importingPinUrl.value = ''
  }
}

async function handleChangeBoardCategory({ boardId, category }) {
  try {
    await store.updateBoardMapping(boardId, category)
    snackbar.success('Đã cập nhật ngăn ánh xạ mặc định của Board.')
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleSyncBoard(board) {
  try {
    await store.triggerBoardSync(board.id)
    taskCenterStore.startPolling(4000, false)
    snackbar.success(`Đã khởi chạy tiến trình đồng bộ Board "${board.name}" (xem tiến độ tại TaskCenter).`)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

function toggleDiscoverUrl(url) {
  if (store.selectedDiscoverUrls.includes(url))
    store.selectedDiscoverUrls = store.selectedDiscoverUrls.filter(u => u !== url)
  else
    store.selectedDiscoverUrls = [...store.selectedDiscoverUrls, url]
}

function selectAllUnsavedDiscover() {
  store.selectedDiscoverUrls = store.discoverItems
    .filter(i => !i.already_saved)
    .map(i => i.image_url)
}

async function handleImportSelectedDiscover() {
  const chosen = store.discoverItems
    .filter(i => store.selectedDiscoverUrls.includes(i.image_url))
    .map(i => ({
      image_url: i.image_url,
      title: i.title,
      source_link: i.source_link,
      external_source_id: i.external_source_id || null,
    }))

  if (!chosen.length)
    return

  try {
    const res = await store.importChosenDiscoverItems(chosen)

    snackbar.success(`Đã lưu ${res?.imported_count || 0} chất liệu vào kho (bỏ qua ${res?.skipped_duplicate_count || 0} ảnh trùng).`)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleTopicSearch() {
  if (!store.discoverForm.query.trim()) {
    snackbar.warning('Hãy nhập chủ đề chất liệu cần tìm trước khi bấm Tìm ảnh.')

    return
  }

  try {
    await store.runTopicDiscovery({ page: 1, append: false })
    if (!store.discoverItems.length)
      snackbar.info('Không tìm thấy ảnh phù hợp với từ khóa này, hãy thử từ khóa ngắn hơn.')
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || 'Không tìm được ảnh từ Serper API.')
  }
}

async function handleLoadMoreDiscover() {
  try {
    const { addedCount, page } = await store.runTopicDiscovery({
      page: store.discoverPage + 1,
      append: true,
    })

    if (addedCount > 0)
      snackbar.success(`Đã tải thêm ${addedCount} ảnh mới (Trang ${page}).`)
    else
      snackbar.info('Trang tiếp theo không có ảnh mới khác biệt — bạn hãy thử các chip Mở rộng góc tìm kiếm.')
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || 'Không thể tải thêm ảnh trang tiếp theo.')
  }
}

async function handleChangeDiscoverPage(page) {
  try {
    await store.runTopicDiscovery({ page, append: false })
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || `Không thể tải trang ${page}.`)
  }
}

async function handleRefineDiscover({ appendKeyword = '', siteFilter } = {}) {
  if (typeof siteFilter === 'string')
    store.discoverForm.site_filter = siteFilter

  if (appendKeyword) {
    const cur = store.discoverForm.query.trim()
    if (!cur.toLowerCase().includes(appendKeyword.toLowerCase()))
      store.discoverForm.query = cur ? `${cur} ${appendKeyword}` : appendKeyword
  }

  await handleTopicSearch()
}

async function handleFindSimilarFromDiscover(item) {
  try {
    const res = await store.runSimilarDiscovery({
      imageUrl: item.image_url,
      titleHint: item.title,
      category: store.discoverForm.ingredient_category,
    })

    window.scrollTo({ top: 0, behavior: 'smooth' })
    notifySimilarResult(res)
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || 'Không tìm được ảnh tương tự qua Google Lens.')
  }
}

function handleRestorePreviousDiscover() {
  store.restorePreviousDiscovery()
}

function goPinterestSettings() {
  router.push('/admin/settings/general?tab=pinterest')
}

onMounted(async () => {
  if (typeof route.query.tab === 'string' && ['library', 'pinterest', 'discover'].includes(route.query.tab))
    store.activeArea = route.query.tab

  if (route.query.pinterest_connected === '1')
    snackbar.success('Đã kết nối tài khoản Pinterest cá nhân thành công!')

  await store.fetchLibrary(1)
  if (store.activeArea === 'pinterest')
    await store.loadPinterestWorkspace(false)
})

onBeforeUnmount(() => {
  clearVectorRefreshTimer()
})
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <!-- Header trang Kho Chất liệu & Pinterest -->
    <div class="d-flex flex-wrap align-center justify-space-between gap-4">
      <div>
        <h4 class="text-h4 font-weight-medium">
          Kho Chất liệu Thiết kế &amp; Pinterest
        </h4>
        <div class="text-body-2 text-medium-emphasis">
          Nuôi Visual Styles từ mẫu khách đã chốt · Thu thập Chữ, Bố cục, Nền &amp; Hoa lá từ Pinterest cá nhân + Google Lens với chi phí 0đ LLM
        </div>
      </div>

      <div class="d-flex flex-wrap gap-2">
        <VBtn
          type="button"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          to="/admin/visual-style/list"
        >
          Hồ sơ Visual Styles
        </VBtn>
        <VBtn
          type="button"
          variant="tonal"
          color="error"
          prepend-icon="tabler-settings"
          @click="goPinterestSettings"
        >
          Cấu hình Key Pinterest &amp; Serper
        </VBtn>
      </div>
    </div>

    <!-- Thanh chuyển 3 khu vực -->
    <VTabs
      :model-value="store.activeArea"
      color="primary"
      @update:model-value="switchArea"
    >
      <VTab
        value="library"
        prepend-icon="tabler-box-multiple"
      >
        Kho Chất liệu đã lưu ({{ store.categoryCounts.all ?? 0 }})
      </VTab>
      <VTab
        value="pinterest"
        prepend-icon="tabler-brand-pinterest"
      >
        Pinterest của tôi
      </VTab>
      <VTab
        value="discover"
        prepend-icon="tabler-photo-search"
      >
        Tìm &amp; Khám phá mới
      </VTab>
    </VTabs>

    <VisualIngredientLibrarySection
      v-if="store.activeArea === 'library'"
      :items="store.items"
      :category-counts="store.categoryCounts"
      :filters="store.filters"
      :pagination="store.pagination"
      :selected-ids="store.selectedIds"
      :loading="store.loadingLibrary"
      :uploading-paste="store.uploadingPaste"
      :busy-id="busyId"
      @select-category="onSelectCategory"
      @apply-filters="store.fetchLibrary(1)"
      @change-page="store.fetchLibrary($event)"
      @upload-files="handleUploadFiles"
      @toggle-select="toggleSelectLibraryId"
      @batch-analyze="handleBatchAnalyze"
      @open-approved-order="approvedDialogOpen = true"
      @create-palette="openPaletteDialog"
      @edit-palette="openPaletteDialog"
      @extract-palette="openPaletteDialog"
      @open-crop="openCropDialog"
      @analyze-one="handleAnalyzeOne"
      @find-similar="handleFindSimilarFromRef"
      @create-draft-style="handleCreateDraftStyle"
      @view-dna="openDnaDialog"
      @edit-meta="openMetaDialog"
      @revoke-one="handleRevokeOne"
    />

    <VisualIngredientPinterestSection
      v-else-if="store.activeArea === 'pinterest'"
      :pinterest-status="store.pinterestStatus"
      :boards="store.boards"
      :active-board="store.activeBoard"
      :pins="store.boardPins"
      :has-more-pins="Boolean(store.boardPinsBookmark)"
      :loading="store.loadingPinterest"
      :loading-pins="store.loadingBoardPins"
      :syncing-board-id="store.syncingBoardId"
      :importing-pin-url="importingPinUrl"
      @go-settings="goPinterestSettings"
      @refresh-boards="store.loadPinterestWorkspace(true)"
      @select-board="store.selectBoard($event, false)"
      @change-board-category="handleChangeBoardCategory"
      @sync-board="handleSyncBoard"
      @load-more-pins="store.activeBoardId && store.selectBoard(store.activeBoardId, true)"
      @save-single-pin="handleSaveSinglePin"
      @find-similar-from-pin="handleFindSimilarFromPin"
    />

    <VisualIngredientDiscoverSection
      v-else
      :form="store.discoverForm"
      :items="store.discoverItems"
      :meta="store.discoverMeta"
      :selected-urls="store.selectedDiscoverUrls"
      :web-search-configured="store.webSearchConfigured"
      :loading="store.discovering"
      :loading-more="store.discoverLoadingMore"
      :importing="store.importingDiscover"
      :current-page="store.discoverPage"
      :has-more="store.discoverHasMore"
      :can-go-back="Boolean(store.discoverHistorySnapshot)"
      @search="handleTopicSearch"
      @load-more="handleLoadMoreDiscover"
      @change-page="handleChangeDiscoverPage"
      @refine-search="handleRefineDiscover"
      @restore-previous="handleRestorePreviousDiscover"
      @toggle-select-url="toggleDiscoverUrl"
      @select-all-unsaved="selectAllUnsavedDiscover"
      @import-selected="handleImportSelectedDiscover"
      @find-similar-url="handleFindSimilarFromDiscover"
      @go-settings="goPinterestSettings"
    />

    <VisualApprovedOrderIngestDialog
      v-model="approvedDialogOpen"
      @ingested="store.fetchLibrary(1)"
    />

    <VisualColorPaletteDialog
      v-model="paletteDialogOpen"
      :ingredient="paletteIngredient"
      @saved="handlePaletteSaved"
    />

    <VisualReferenceCropDialog
      v-model="cropDialogOpen"
      :reference="croppingRef"
      :form="cropForm"
      :loading="Boolean(croppingRef?.id && busyId === croppingRef.id)"
      @save="handleSaveCrop"
    />

    <VisualIngredientMetaDialog
      v-model="metaDialogOpen"
      :ingredient="editingRef"
      :loading="savingMeta"
      @save="handleSaveMeta"
    />

    <VisualIngredientDnaDialog
      v-model="dnaDialogOpen"
      :ingredient="viewingRef"
      :loading="Boolean(viewingRef?.id && busyId === viewingRef.id)"
      @analyze="handleReanalyzeFromDnaDialog"
    />
  </div>
</template>
