<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang chính Bình File Studio (`/admin/imposition`)
  thiết kế theo bố cục 3 vùng kiểu Adobe Illustrator (Cột trái: Mẫu &
  Tách nền | Giữa: Artboard thước mm & 4 dấu bon | Phải: Thông số, Giá &
  Xuất PDF/PLT/SVG).
  =====================================================================
  - Tự tạo phiên nháp mới nếu chưa có, hoặc mở `?project_id=...` từ TaskCenter.
  - Dọn sạch Object URL và Export Polling khi rời trang (`onBeforeUnmount`).
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, shallowRef, useTemplateRef, watch } from 'vue'
import { firstErrorMessage } from '@/utils/api'
import { downloadExportFile, downloadItemProofPng } from '../services/impositionApi'
import { useImpositionStore } from '../stores/imposition'
import ImpositionItemsSidebar from '../components/studio/ImpositionItemsSidebar.vue'
import ImpositionArtboardCanvas from '../components/studio/ImpositionArtboardCanvas.vue'
import ImpositionPropertiesPanel from '../components/studio/ImpositionPropertiesPanel.vue'
import ImpositionProjectsDrawer from '../components/dialogs/ImpositionProjectsDrawer.vue'
import ItemEditorDialog from '../components/dialogs/ItemEditorDialog.vue'
import LinkOrderDialog from '../components/dialogs/LinkOrderDialog.vue'

definePage({
  meta: {
    layout: 'default',
    layoutWrapperClasses: 'layout-content-height-fixed',
    contentWidth: 'fluid',
  },
})

const store = useImpositionStore()
const snackbar = useSnackbar()
const route = useRoute()
const router = useRouter()

const artboardRef = useTemplateRef('artboard')
const projectsDrawerOpen = shallowRef(false)
const linkOrderOpen = shallowRef(false)
const itemEditorOpen = shallowRef(false)
const editorNeedsLayoutRefresh = shallowRef(false)
const editingTitle = shallowRef(false)
const titleDraft = shallowRef('')
const downloadingFormat = shallowRef(null)
const downloadingProof = shallowRef(null)

const engineOnline = computed(() =>
  Boolean(store.engineHealth?.reachable || store.engineHealth?.ok || store.engineHealth?.status === 'ok'),
)
const itemsPerSheet = computed(() => Number(store.lastLayout?.items_per_sheet) || 0)

const activeArtworkUrl = computed(() => {
  const item = store.activeItem
  if (!item)
    return null

  return store.getItemPreviewUrl(item.id, 'preview')
})

const activeEditorProcessedUrl = computed(() => {
  const item = store.activeItem
  if (!item)
    return null

  return store.getItemPreviewUrl(item.id, 'processed') || store.getItemPreviewUrl(item.id, 'preview')
})

const activeEditorOriginalUrl = computed(() => {
  const item = store.activeItem
  if (!item)
    return null

  return store.getItemPreviewUrl(item.id, 'original') || activeEditorProcessedUrl.value
})

const activeMaskUrl = computed(() => {
  const item = store.activeItem
  if (!item)
    return null

  return store.getItemPreviewUrl(item.id, 'mask')
})

function handlePageHide() {
  if (store.currentProject && !store.currentProject.is_saved && !store.exporting)
    store.discardUnsavedProject({ keepalive: true })
}

onMounted(async () => {
  window.addEventListener('pagehide', handlePageHide)

  await Promise.all([
    store.fetchEngineHealth(),
    store.fetchPresets(true),
    store.fetchProjects(),
  ])

  const queryProjectId = Number(route.query.project_id)
  if (Number.isInteger(queryProjectId) && queryProjectId > 0) {
    try {
      await store.openProject(queryProjectId)
      return
    } catch {
      // Fallback về trang trắng sạch
    }
  }

  // Mặc định mở trang giấy trắng sạch (không tự mở dự án cũ nặng và không tạo bản ghi nháp rác trong DB)
  store.startBlankDraft('artwork')
})

onBeforeUnmount(() => {
  window.removeEventListener('pagehide', handlePageHide)
  if (store.currentProject && !store.currentProject.is_saved && !store.exporting)
    store.discardUnsavedProject({ keepalive: true })
  store.stopExportPolling()
  store.clearPreviewCache()
})

async function handleCreateProject() {
  // Nếu phiên đang mở chưa bấm Lưu -> dọn phiên tạm ngay trước khi mở trang trắng mới
  await store.discardUnsavedProject()
  store.startBlankDraft('artwork')
  projectsDrawerOpen.value = false
}

async function handleSaveProject() {
  if (!store.currentProject)
    return

  if (editingTitle.value)
    editingTitle.value = false

  const pendingTitle = titleDraft.value.trim()
  try {
    await store.saveCurrentProject(pendingTitle && pendingTitle !== store.currentProject.title ? pendingTitle : null)
    snackbar.success('Đã lưu bài bình vào danh sách.')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleChangeStudioMode(mode) {
  store.studioMode = mode
  if (mode === 'cutline_only') {
    try {
      if (!store.currentProject) {
        await store.createNewProject({
          title: `Bình đường bế ${new Date().toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })}`,
          ...store.draftParams,
        }, { autoPreview: true })
      } else if (!store.lastLayout?.items_per_sheet) {
        await store.runPreviewLayout()
      }
    } catch (e) {
      snackbar.error(firstErrorMessage(e))
    }
  }
}

async function handleSelectProject(projectId) {
  try {
    if (store.currentProject?.id !== projectId)
      await store.discardUnsavedProject()
    await store.openProject(projectId)
    projectsDrawerOpen.value = false
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleDeleteProject(proj) {
  // eslint-disable-next-line no-alert
  if (!window.confirm(`Xóa phiên bình "${proj.title}" (${proj.code})?`))
    return

  try {
    await store.deleteProjectById(proj.id)
    snackbar.success('Đã xóa phiên bình file.')
    if (!store.currentProject)
      store.startBlankDraft('artwork')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

function startEditTitle() {
  if (!store.currentProject)
    return

  titleDraft.value = store.currentProject.title
  editingTitle.value = true
}

async function commitTitle() {
  editingTitle.value = false
  const next = titleDraft.value.trim()
  if (!next || !store.currentProject || next === store.currentProject.title)
    return

  try {
    await store.saveProjectParams({ title: next }, false)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleUploadFiles(files) {
  store.studioMode = 'artwork'
  if (!store.currentProject) {
    const firstName = files[0]?.name?.replace(/\.[^.]+$/, '')?.slice(0, 60)
    await store.createNewProject({
      title: firstName ? `Bình ${firstName}` : `Phiên bình ${new Date().toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })}`,
      ...store.draftParams,
    }, { autoPreview: false })
  }
  for (let i = 0; i < files.length; i++) {
    const file = files[i]
    const isLast = i === files.length - 1
    try {
      const cleanName = file.name.replace(/\.[^.]+$/, '').slice(0, 60)
      await store.uploadItemFile(file, { label: cleanName, quantity: 100, autoPreview: isLast })
      snackbar.success(`Đã phân tích mẫu "${cleanName}".`)
    } catch (e) {
      snackbar.error(`Lỗi phân tích "${file.name}": ${firstErrorMessage(e)}`)
      if (isLast && store.items.length > 0)
        await store.runPreviewLayout()
    }
  }
}

async function handleUpdateItem({ itemId, patch }) {
  try {
    await store.patchItem(itemId, patch)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleDeleteItem(itemId) {
  try {
    await store.removeItem(itemId)
    snackbar.success('Đã xóa mẫu khỏi phiên bình.')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleOpenItemEditor(itemId) {
  if (!store.currentProject)
    return

  if (itemId)
    store.activeItemId = itemId

  const target = store.items.find(i => i.id === (itemId || store.activeItemId)) ?? store.activeItem
  if (!target)
    return

  itemEditorOpen.value = true
  editorNeedsLayoutRefresh.value = false
  await Promise.all([
    store.ensureItemPreviewUrl(store.currentProject.id, target, 'processed'),
    store.ensureItemPreviewUrl(store.currentProject.id, target, 'original'),
    target.has_mask_image
      ? store.ensureItemPreviewUrl(store.currentProject.id, target, 'mask')
      : Promise.resolve(null),
  ])
}

watch(itemEditorOpen, async open => {
  if (!open && editorNeedsLayoutRefresh.value && store.currentProject) {
    editorNeedsLayoutRefresh.value = false
    try {
      await store.runPreviewLayout()
    } catch {
      // Bỏ qua nếu đang hủy
    }
  }
})

async function handleEditorApplyPreview({ itemId, options }) {
  try {
    const res = await store.reanalyzeItem(itemId, { ...options, auto_preview: false })
    if (res) {
      editorNeedsLayoutRefresh.value = true
      await Promise.all([
        store.ensureItemPreviewUrl(store.currentProject.id, res.item, 'processed', true),
        res.item.has_mask_image
          ? store.ensureItemPreviewUrl(store.currentProject.id, res.item, 'mask', true)
          : Promise.resolve(null),
      ])
      snackbar.success('Đã cập nhật xem trước cho mẫu tem.')
    }
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleEditorApplyAndClose({ itemId, options }) {
  try {
    const res = await store.reanalyzeItem(itemId, { ...options, auto_preview: true })
    if (res) {
      editorNeedsLayoutRefresh.value = false
      itemEditorOpen.value = false
      snackbar.success('Đã lưu chỉnh sửa mẫu tem & cập nhật lại bài bình.')
    }
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleEditorSaveMask({ itemId, maskBlob, options }) {
  try {
    const res = await store.saveCustomMask(itemId, maskBlob, { ...options, auto_preview: false })
    if (res) {
      editorNeedsLayoutRefresh.value = true
      await Promise.all([
        store.ensureItemPreviewUrl(store.currentProject.id, res.item, 'processed', true),
        store.ensureItemPreviewUrl(store.currentProject.id, res.item, 'mask', true),
      ])
      snackbar.success('Đã cập nhật Mask thủ công & dựng lại đường bế.')
    }
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

function handleFocusIssue(issue) {
  artboardRef.value?.focusItemPoint?.(issue)
}

async function handleDownloadProof({ item, variant }) {
  if (!store.currentProject || !item?.id || downloadingProof.value)
    return

  downloadingProof.value = variant
  try {
    await downloadItemProofPng(store.currentProject.id, item.id, variant, `${store.currentProject.code}-item${item.id}`)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    downloadingProof.value = null
  }
}

async function handleApplyParams(patch) {
  store.updateDraftParams(patch)

  // Chế độ Bình ảnh khi chưa có ảnh -> chỉ giữ thông số nháp trên trình duyệt, không tạo DB và không vẽ hình xanh!
  if (!store.currentProject) {
    if (store.studioMode !== 'cutline_only')
      return

    try {
      await store.createNewProject({
        title: `Bình đường bế ${new Date().toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })}`,
        ...store.draftParams,
      }, { autoPreview: true })
    } catch (e) {
      snackbar.error(firstErrorMessage(e))
    }
    return
  }

  const shouldPreview = store.items.length > 0 || store.studioMode === 'cutline_only'
  try {
    await store.saveProjectParams(patch, shouldPreview)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleChangeMaterial(material) {
  store.selectedMaterial = material
  try {
    await store.runPreviewLayout({ material })
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleSaveLinkOrder(orderId) {
  try {
    await store.attachOrder(orderId)
    snackbar.success(orderId ? `Đã gắn phiên bình vào Đơn #${orderId}.` : 'Đã gỡ liên kết đơn hàng.')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleTriggerExport() {
  try {
    await store.startExport(finishedProject => {
      if (finishedProject.status === 'exported')
        snackbar.success('Xuất trọn bộ PDF đa Layer + PLT + SVG thành công! Bạn có thể tải ngay.')
      else if (finishedProject.status === 'failed' || finishedProject.status === 'timeout')
        snackbar.error(finishedProject.last_error || 'Xuất file gặp lỗi.')
    })
    snackbar.info('Đã đưa yêu cầu xuất file vào hàng đợi TaskCenter...')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleDownloadFile(payload) {
  if (!store.currentProject || downloadingFormat.value)
    return

  const format = typeof payload === 'string' ? payload : payload?.format
  const itemId = typeof payload === 'object' ? (payload?.itemId ?? null) : null
  const filename = typeof payload === 'object' ? (payload?.filename ?? null) : null
  if (!format)
    return

  const key = itemId ? `${format}:${itemId}` : format
  downloadingFormat.value = key
  try {
    await downloadExportFile(store.currentProject.id, format, store.currentProject.code, { itemId, filename })
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    downloadingFormat.value = null
  }
}

function goToPresetSettings() {
  router.push({ name: 'admin-settings-general', query: { tab: 'imposition' } })
}
</script>

<template>
  <div class="imposition-studio-page d-flex flex-column">
    <!-- Thanh Toolbar trên cùng kiểu Studio -->
    <div class="studio-topbar d-flex flex-wrap align-center justify-space-between gap-2 px-3 py-2 rounded-t border">
      <div class="d-flex align-center gap-2 min-w-0">
        <VBtn
          variant="tonal"
          color="secondary"
          size="small"
          prepend-icon="tabler-folders"
          @click="projectsDrawerOpen = true"
        >
          Danh sách ({{ store.projectsPagination.total || store.projects.length }})
        </VBtn>

        <VBtn
          color="primary"
          size="small"
          prepend-icon="tabler-plus"
          @click="handleCreateProject"
        >
          Phiên mới
        </VBtn>

        <VTooltip :text="store.currentProject ? (store.currentProject.is_saved ? 'Lưu cập nhật bài bình' : 'Lưu bài bình này vào Danh sách để mở lại sau') : 'Tải ảnh mẫu hoặc chọn Bình đường bế để có thể lưu bài bình'">
          <template #activator="{ props: tip }">
            <VBtn
              v-bind="tip"
              :color="store.currentProject?.is_saved ? 'success' : 'success'"
              :variant="store.currentProject && !store.currentProject.is_saved ? 'flat' : 'tonal'"
              size="small"
              prepend-icon="tabler-device-floppy"
              :loading="store.savingProject"
              :disabled="!store.currentProject"
              @click="handleSaveProject"
            >
              {{ store.currentProject?.is_saved ? 'Đã lưu' : 'Lưu bài bình' }}
            </VBtn>
          </template>
        </VTooltip>

        <VDivider
          vertical
          class="mx-1"
        />

        <template v-if="store.currentProject">
          <VTextField
            v-if="editingTitle"
            v-model="titleDraft"
            density="compact"
            variant="outlined"
            hide-details
            style="min-width: 220px;"
            autofocus
            @blur="commitTitle"
            @keydown.enter="commitTitle"
          />
          <div
            v-else
            class="d-flex align-center gap-2 cursor-pointer"
            @click="startEditTitle"
          >
            <span class="text-subtitle-1 font-weight-semibold text-truncate">{{ store.currentProject.title }}</span>
            <VIcon
              icon="tabler-pencil"
              size="14"
              class="text-medium-emphasis"
            />
          </div>
          <VChip
            size="x-small"
            variant="tonal"
            color="primary"
          >
            {{ store.currentProject.code }}
          </VChip>
          <VChip
            size="x-small"
            variant="tonal"
            :color="store.currentProject.is_saved ? 'success' : 'warning'"
            :prepend-icon="store.currentProject.is_saved ? 'tabler-check' : 'tabler-clock-edit'"
          >
            {{ store.currentProject.is_saved ? 'Đã lưu' : 'Chưa lưu' }}
          </VChip>
        </template>
        <span
          v-else
          class="text-body-2 text-medium-emphasis"
        >
          Trang mới chưa lưu · {{ store.studioMode === 'cutline_only' ? 'Chỉ bình đường bế' : 'Sẵn sàng bình ảnh' }}
        </span>
      </div>

      <div class="d-flex align-center gap-2">
        <VChip
          size="small"
          :color="engineOnline ? 'success' : 'error'"
          variant="tonal"
          :prepend-icon="engineOnline ? 'tabler-cpu' : 'tabler-cpu-off'"
          class="cursor-pointer"
          @click="store.fetchEngineHealth()"
        >
          {{ engineOnline ? 'Python Engine Online' : 'Engine Offline' }}
        </VChip>

        <VBtn
          variant="tonal"
          color="secondary"
          size="small"
          prepend-icon="tabler-settings"
          @click="goToPresetSettings"
        >
          Phôi in & Bon
        </VBtn>
      </div>
    </div>

    <!-- Cảnh báo nếu Python Engine chưa chạy -->
    <VAlert
      v-if="store.engineHealth && !engineOnline"
      type="warning"
      variant="tonal"
      density="compact"
      class="rounded-0 border-x"
    >
      <strong>Python Graphics Engine chưa khởi động:</strong> Hãy chạy <code>services/python-engine/run-dev.ps1</code> (cổng <code>127.0.0.1:8001</code>) rồi bấm lại vào nút trạng thái Engine ở góc phải để tính bình bài và tách nền.
    </VAlert>

    <!-- Khung làm việc 3 vùng kiểu Adobe Illustrator -->
    <div class="studio-workspace border border-t-0 rounded-b overflow-hidden flex-grow-1">
      <!-- Cột trái: Danh sách mẫu gọn nhẹ + nút mở Dialog Chỉnh sửa con tem -->
      <ImpositionItemsSidebar
        class="studio-col-left"
        :items="store.items"
        :active-item-id="store.activeItemId"
        :items-per-sheet="itemsPerSheet"
        :analyzing="store.analyzingItem"
        :downloading-proof="downloadingProof"
        :get-preview-url="store.getItemPreviewUrl"
        @select-item="store.activeItemId = $event"
        @upload-files="handleUploadFiles"
        @update-item="handleUpdateItem"
        @delete-item="handleDeleteItem"
        @open-item-editor="handleOpenItemEditor"
        @focus-issue="handleFocusIssue"
        @download-proof="handleDownloadProof"
      />

      <!-- Vùng giữa: Artboard thước mm + 4 dấu bon + Zoom/Pan -->
      <ImpositionArtboardCanvas
        ref="artboard"
        class="studio-col-center"
        :project="store.currentProject"
        :preset="store.activePreset"
        :items="store.items"
        :active-item="store.activeItem"
        :active-artwork-url="activeArtworkUrl"
        :layout="store.lastLayout"
        :studio-mode="store.studioMode"
        :loading="store.loadingLayout || store.loadingProject"
        @select-item="store.activeItemId = $event"
        @switch-mode="handleChangeStudioMode"
      />

      <!-- Cột phải: Properties, Kết quả bình bài, Giá DC-A3 & Xuất file -->
      <ImpositionPropertiesPanel
        class="studio-col-right"
        :project="store.currentProject"
        :draft-params="store.draftParams"
        :studio-mode="store.studioMode"
        :presets="store.presets"
        :layout="store.lastLayout"
        :pricing="store.lastPricing"
        :selected-material="store.selectedMaterial"
        :loading-layout="store.loadingLayout"
        :exporting="store.exporting"
        :downloading-format="downloadingFormat"
        :has-blocking-errors="store.hasBlockingCutlineErrors"
        @change-studio-mode="handleChangeStudioMode"
        @apply-params="handleApplyParams"
        @change-material="handleChangeMaterial"
        @open-link-order="linkOrderOpen = true"
        @trigger-export="handleTriggerExport"
        @download-file="handleDownloadFile"
        @open-preset-settings="goToPresetSettings"
      />
    </div>

    <!-- Drawer danh sách phiên bình -->
    <ImpositionProjectsDrawer
      v-model="projectsDrawerOpen"
      :projects="store.projects"
      :current-project-id="store.currentProject?.id ?? null"
      @select="handleSelectProject"
      @delete="handleDeleteProject"
      @search="store.fetchProjects({ search: $event || undefined })"
      @create="handleCreateProject"
    />

    <!-- Dialog gắn đơn hàng -->
    <LinkOrderDialog
      v-model="linkOrderOpen"
      :current-order-id="store.currentProject?.order_id ?? null"
      @save="handleSaveLinkOrder"
    />

    <!-- Dialog Chỉnh sửa riêng từng mẫu tem (Tách nền + Gia viền + Chấm màu + Cọ Mask + Đường bế) -->
    <ItemEditorDialog
      v-model="itemEditorOpen"
      :item="store.activeItem"
      :project-offset-mm="Number(store.currentProject?.offset_mm ?? store.draftParams.offset_mm ?? -0.5)"
      :processed-url="activeEditorProcessedUrl"
      :original-url="activeEditorOriginalUrl"
      :mask-url="activeMaskUrl"
      :analyzing="store.analyzingItem"
      :downloading-proof="downloadingProof"
      :ai-bg-available="store.aiBgAvailable"
      @apply-preview="handleEditorApplyPreview"
      @apply-and-close="handleEditorApplyAndClose"
      @save-mask="handleEditorSaveMask"
      @download-proof="handleDownloadProof"
    />
  </div>
</template>

<style scoped>
.imposition-studio-page {
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.studio-topbar {
  background: rgb(var(--v-theme-surface));
  flex-shrink: 0;
}

.studio-workspace {
  display: grid;
  flex: 1 1 0;
  grid-template-columns: 300px minmax(0, 1fr) 310px;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.studio-col-left,
.studio-col-right {
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  min-inline-size: 0;
  overflow-x: hidden;
  overflow-y: auto;
}

.studio-col-center {
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

@media (max-width: 1200px) {
  .imposition-studio-page {
    block-size: auto;
    max-block-size: none;
    overflow: visible;
  }

  .studio-workspace {
    grid-template-columns: 1fr;
    block-size: auto;
    max-block-size: none;
    overflow: visible;
  }

  .studio-col-center {
    min-block-size: 540px;
  }
}
</style>
