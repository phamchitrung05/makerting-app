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
import { computed, onBeforeUnmount, onMounted, shallowRef, useTemplateRef } from 'vue'
import { firstErrorMessage } from '@/utils/api'
import { downloadExportFile, downloadItemProofPng } from '../services/impositionApi'
import { useImpositionStore } from '../stores/imposition'
import ImpositionItemsSidebar from '../components/studio/ImpositionItemsSidebar.vue'
import ImpositionArtboardCanvas from '../components/studio/ImpositionArtboardCanvas.vue'
import ImpositionPropertiesPanel from '../components/studio/ImpositionPropertiesPanel.vue'
import ImpositionProjectsDrawer from '../components/dialogs/ImpositionProjectsDrawer.vue'
import LinkOrderDialog from '../components/dialogs/LinkOrderDialog.vue'
import MaskBrushDialog from '../components/dialogs/MaskBrushDialog.vue'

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
const maskDialogOpen = shallowRef(false)
const editingTitle = shallowRef(false)
const titleDraft = shallowRef('')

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

const activeMaskEditorArtworkUrl = computed(() => {
  const item = store.activeItem
  if (!item)
    return null

  return store.getItemPreviewUrl(item.id, 'processed') || store.getItemPreviewUrl(item.id, 'preview')
})

const activeMaskUrl = computed(() => {
  const item = store.activeItem
  if (!item)
    return null

  return store.getItemPreviewUrl(item.id, 'mask')
})

onMounted(async () => {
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
      // Fallback xuống dự án gần nhất hoặc tạo mới
    }
  }

  if (store.projects.length > 0) {
    await store.openProject(store.projects[0].id)
  } else if (store.presets.length > 0) {
    await handleCreateProject()
  }
})

onBeforeUnmount(() => {
  store.stopExportPolling()
  store.clearPreviewCache()
})

async function handleCreateProject() {
  try {
    await store.createNewProject({
      title: `Phiên bình ${new Date().toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })}`,
      shape: 'circle',
      width_mm: 42,
      height_mm: 42,
      bleed_mm: 1.5,
    })
    projectsDrawerOpen.value = false
    snackbar.success('Đã tạo phiên bình file mới.')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleSelectProject(projectId) {
  try {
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
    if (!store.currentProject && store.projects.length > 0)
      await store.openProject(store.projects[0].id)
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
  if (!store.currentProject) {
    await handleCreateProject()
  }
  for (const file of files) {
    try {
      const cleanName = file.name.replace(/\.[^.]+$/, '').slice(0, 60)
      await store.uploadItemFile(file, { label: cleanName, quantity: 100 })
      snackbar.success(`Đã phân tích mẫu "${cleanName}".`)
    } catch (e) {
      snackbar.error(`Lỗi phân tích "${file.name}": ${firstErrorMessage(e)}`)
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

async function handleReanalyzeItem({ itemId, options }) {
  try {
    const res = await store.reanalyzeItem(itemId, options)
    if (res)
      snackbar.success(res.item?.used_cached_mask ? 'Đã tính lại đường bế tức thì (Cache Mask).' : 'Đã áp dụng tách nền & cập nhật đường bế.')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleOpenMaskEditor() {
  if (!store.activeItem || !store.currentProject)
    return

  await Promise.all([
    store.ensureItemPreviewUrl(store.currentProject.id, store.activeItem, 'processed'),
    store.activeItem.has_mask_image
      ? store.ensureItemPreviewUrl(store.currentProject.id, store.activeItem, 'mask')
      : Promise.resolve(null),
  ])
  maskDialogOpen.value = true
}

async function handleSaveCustomMask(maskBlob) {
  if (!store.activeItem)
    return

  try {
    const res = await store.saveCustomMask(store.activeItem.id, maskBlob, {
      cut_mode: store.activeItem.cut_mode || 'single_outer',
      close_gap_mm: store.activeItem.close_gap_mm ?? 0,
      bezier_error_mm: store.activeItem.bezier_error_mm ?? 0.18,
    })
    if (res) {
      maskDialogOpen.value = false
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
  if (!store.currentProject || !item?.id)
    return

  try {
    await downloadItemProofPng(store.currentProject.id, item.id, variant, `${store.currentProject.code}-item${item.id}`)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleApplyParams(patch) {
  try {
    await store.saveProjectParams(patch, true)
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
      else if (finishedProject.status === 'failed')
        snackbar.error(finishedProject.last_error || 'Xuất file gặp lỗi.')
    })
    snackbar.info('Đã đưa yêu cầu xuất file vào hàng đợi TaskCenter...')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleDownloadFile(format) {
  if (!store.currentProject)
    return

  try {
    await downloadExportFile(store.currentProject.id, format, store.currentProject.code)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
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
        </template>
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
      <!-- Cột trái: Danh sách mẫu & Tách nền Flood-Fill / AI + Preflight -->
      <ImpositionItemsSidebar
        class="studio-col-left"
        :items="store.items"
        :active-item-id="store.activeItemId"
        :items-per-sheet="itemsPerSheet"
        :analyzing="store.analyzingItem"
        :ai-bg-available="store.aiBgAvailable"
        :get-preview-url="store.getItemPreviewUrl"
        @select-item="store.activeItemId = $event"
        @upload-files="handleUploadFiles"
        @update-item="handleUpdateItem"
        @delete-item="handleDeleteItem"
        @reanalyze-item="handleReanalyzeItem"
        @open-mask-editor="handleOpenMaskEditor"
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
        :loading="store.loadingLayout || store.loadingProject"
        @select-item="store.activeItemId = $event"
      />

      <!-- Cột phải: Properties, Kết quả bình bài, Giá DC-A3 & Xuất file -->
      <ImpositionPropertiesPanel
        class="studio-col-right"
        :project="store.currentProject"
        :presets="store.presets"
        :layout="store.lastLayout"
        :pricing="store.lastPricing"
        :selected-material="store.selectedMaterial"
        :loading-layout="store.loadingLayout"
        :exporting="store.exporting"
        :has-blocking-errors="store.hasBlockingCutlineErrors"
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

    <!-- Dialog cọ sửa Mask thủ công -->
    <MaskBrushDialog
      v-model="maskDialogOpen"
      :item="store.activeItem"
      :processed-url="activeMaskEditorArtworkUrl"
      :mask-url="activeMaskUrl"
      :saving="store.analyzingItem"
      @save-mask="handleSaveCustomMask"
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
  grid-template-columns: 290px minmax(0, 1fr) 310px;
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
