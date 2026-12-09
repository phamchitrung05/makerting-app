<!--
  =====================================================================
  CHỨC NĂNG FILE: Workspace điều phối 3 cột cố định viewport của trang
  Quản lý Thư viện Media (Cột trái Nav | Cột giữa Grid/List | Cột phải Chi tiết).
  =====================================================================

  Tuân thủ Mục 5 & 5.2 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - Sử dụng `useMediaAssetStore` làm trung gian (Single Source of Truth) giữa
  cột trái (`MediaNavSidebar`), cột giữa và cột phải (`MediaDetailSidebar`),
  không tạo `ref()` bản sao cho bộ lọc hay truyền props/emits dây chuyền.
  - Các khối UI cột giữa tách ra `components/` (`MediaLibraryHeader`,
  `MediaLibraryToolbar`, `MediaLibraryGrid`, `MediaLibraryListTable`,
  `MediaBulkActionBar`) và 2 composables (`useMediaLibraryUpload`,
  `useMediaScrollSync`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - page (computed get/set)  : đồng bộ 2 chiều với `store.pagination.page`.
  - aiDialogOpen (computed)  : đồng bộ 2 chiều với `store.aiGenerateDialog.open`.
  - runBulkAction(...)       : gọi action xóa/khôi phục/xóa vĩnh viễn hàng loạt và hiện thông báo.
  - onBulkMoveFolder(folder) : chuyển thư mục hàng loạt cho các tệp đã chọn.
  - watch(...)               : cập nhật `ResizeObserver` khi danh sách/viewMode/cột phải đổi.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `useMediaAssetStore`.
  - OUTPUT: Giao diện 3 cột cố định viewport + 3 dialog (Tạo ảnh AI, Xóa vĩnh viễn, Chuyển thư mục).
  =====================================================================
-->
<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import AiGenerateImageDialog from '../components/dialogs/AiGenerateImageDialog.vue'
import MediaBulkActionBar from '../components/MediaBulkActionBar.vue'
import MediaConfirmDialog from '../components/dialogs/MediaConfirmDialog.vue'
import MediaLibraryGrid from '../components/MediaLibraryGrid.vue'
import MediaLibraryHeader from '../components/MediaLibraryHeader.vue'
import MediaLibraryListTable from '../components/MediaLibraryListTable.vue'
import MediaLibraryToolbar from '../components/MediaLibraryToolbar.vue'
import MediaMoveFolderDialog from '../components/dialogs/MediaMoveFolderDialog.vue'
import { useMediaLibraryUpload } from '../composables/useMediaLibraryUpload'
import { useMediaScrollSync } from '../composables/useMediaScrollSync'
import { useMediaAssetStore } from '../stores/mediaAsset'
import MediaDetailSidebar from './MediaDetailSidebar.vue'
import MediaNavSidebar from './MediaNavSidebar.vue'

const store = useMediaAssetStore()
const snackbar = useSnackbar()

const deleting = ref(false)
const restoring = ref(false)
const movingFolder = ref(false)
const isForceDeleteConfirmOpen = ref(false)
const isMoveFolderOpen = ref(false)

const {
  leftSidebarRef,
  gridScrollRef,
  syncScrollbarObservers,
  scrollGridToTop,
} = useMediaScrollSync()

const {
  fileInput,
  isDraggingOver,
  onUploadClick,
  onFilesChosen,
  onGridDragEnter,
  onGridDragOver,
  onGridDragLeave,
  onGridDrop,
  onAiImageSaved,
} = useMediaLibraryUpload({ onScrollTop: scrollGridToTop })

const page = computed({
  get: () => store.pagination.page,
  set: v => store.setPage(v),
})

const aiDialogOpen = computed({
  get: () => store.aiGenerateDialog.open,
  set: open => {
    if (!open)
      store.closeAiGenerateDialog()
    else
      store.openAiGenerateDialog()
  },
})

const isEmptyState = computed(() => (
  !store.loading && !store.items.length && !store.uploadingFiles.length
))

watch(
  [() => store.items.length, () => store.loading, () => store.isDetailOpen, () => store.viewMode],
  () => {
    nextTick(syncScrollbarObservers)
  },
)

onMounted(async () => {
  await store.initWorkspace({ itemsPerPage: 18 })
  await nextTick()
  syncScrollbarObservers()
})

/**
 * CHỨC NĂNG: Thực thi xóa mềm / khôi phục / xóa vĩnh viễn hàng loạt và hiển thị snackbar.
 * INPUT: options `{ mode, loadingRef, formatMessage, closeConfirm }`. OUTPUT: Promise<void>.
 */
async function runBulkAction({ mode, loadingRef, formatMessage, closeConfirm = false }) {
  loadingRef.value = true
  try {
    const count = await store.runBulkSelectedAction(mode)
    if (!count)
      return

    if (closeConfirm)
      isForceDeleteConfirmOpen.value = false
    snackbar.show(formatMessage(count), { color: 'success' })
  } catch (err) {
    snackbar.show(firstErrorMessage(err), { color: 'error' })
  } finally {
    loadingRef.value = false
  }
}

const onDeleteSelected = () => runBulkAction({
  mode: 'delete',
  loadingRef: deleting,
  formatMessage: n => `Đã chuyển ${n} tệp tin vào thùng rác.`,
})

const onRestoreSelected = () => runBulkAction({
  mode: 'restore',
  loadingRef: restoring,
  formatMessage: n => `Đã khôi phục ${n} tệp tin từ thùng rác.`,
})

const onForceDeleteSelected = () => runBulkAction({
  mode: 'forceDelete',
  loadingRef: deleting,
  formatMessage: n => `Đã xóa vĩnh viễn ${n} tệp tin.`,
  closeConfirm: true,
})

/**
 * CHỨC NĂNG: Chuyển hàng loạt các tệp đang chọn sang thư mục đích qua Pinia Store.
 * INPUT: folder (string). OUTPUT: Promise<void>.
 */
async function onBulkMoveFolder(folder) {
  if (!store.selectedCount)
    return

  movingFolder.value = true
  try {
    const res = await store.bulkMoveFolderSelected(folder)

    isMoveFolderOpen.value = false
    snackbar.show(
      `Đã chuyển ${res?.updated ?? 0} tệp tin sang thư mục "${res?.folder || folder}".`,
      { color: 'success' },
    )
  } catch (err) {
    snackbar.show(firstErrorMessage(err), { color: 'error' })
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
          <MediaNavSidebar ref="leftSidebarRef" />

          <!-- ============ CỘT GIỮA: LƯỚI / DANH SÁCH MEDIA ============ -->
          <VCol
            cols="12"
            :md="store.isDetailOpen ? 8 : 10"
            class="d-flex flex-column media-col"
          >
            <input
              ref="fileInput"
              type="file"
              multiple
              class="d-none"
              @change="onFilesChosen"
            >

            <MediaLibraryHeader
              :uploading="store.uploading"
              @open-ai-generate="store.openAiGenerateDialog()"
              @upload-click="onUploadClick"
            />
            <VDivider class="flex-shrink-0" />

            <MediaLibraryToolbar
              :search="store.filters.search"
              :kind="store.filters.kind"
              :sort="store.sortKey"
              :view-mode="store.viewMode"
              @update:search="v => store.setFilter('search', v)"
              @update:kind="v => store.setFilter('kind', v)"
              @update:sort="v => store.setSort(v)"
              @update:view-mode="v => store.setViewMode(v)"
            />
            <VDivider class="flex-shrink-0" />

            <!-- Vùng cuộn chính hỗ trợ kéo-thả trực tiếp -->
            <div
              class="media-grid-body d-flex flex-column position-relative"
              @dragenter.prevent="onGridDragEnter"
              @dragover.prevent="onGridDragOver"
              @dragleave.prevent="onGridDragLeave"
              @drop.prevent="onGridDrop"
            >
              <VProgressLinear
                v-if="(store.loading || store.uploading) && (store.items.length || store.uploadingFiles.length)"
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
                  {{ store.filters.folder ? `Lưu vào thư mục "${store.filters.folder}" và đưa ngay vào cột giữa` : 'Tệp tải lên sẽ đưa ngay vào đầu cột giữa' }}
                </div>
              </div>

              <PerfectScrollbar
                ref="gridScrollRef"
                :options="{ wheelPropagation: false, suppressScrollX: true }"
                class="media-grid-scroll pa-5"
              >
                <!-- Trạng thái rỗng -->
                <div
                  v-if="isEmptyState"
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
                    {{ store.isTrashMode
                      ? 'Thùng rác trống — các asset đã xóa sẽ hiện ở đây.'
                      : 'Kéo thả tệp vào đây hoặc bấm Tải lên để đưa ngay vào thư viện.' }}
                  </p>
                  <VBtn
                    v-if="!store.isTrashMode"
                    color="primary"
                    prepend-icon="tabler-upload"
                    :loading="store.uploading"
                    @click="onUploadClick"
                  >
                    Tải lên
                  </VBtn>
                </div>

                <!-- Danh sách (List view) -->
                <MediaLibraryListTable
                  v-else-if="store.viewMode === 'list'"
                  :items="store.items"
                  :uploading-files="store.uploadingFiles"
                  :loading="store.loading"
                  :selected-asset-id="store.selectedId"
                  :selected-id-set="store.selectedIdSet"
                  :all-page-selected="store.allPageSelected"
                  :some-page-selected="store.somePageSelected"
                  @select="file => store.selectAsset(file)"
                  @toggle-select="file => store.toggleSelectId(file.id)"
                  @toggle-select-all="store.toggleSelectAllOnPage()"
                />

                <!-- Lưới (Grid view) -->
                <MediaLibraryGrid
                  v-else
                  :items="store.items"
                  :uploading-files="store.uploadingFiles"
                  :loading="store.loading"
                  :selected-asset-id="store.selectedId"
                  :selected-id-set="store.selectedIdSet"
                  @select="file => store.selectAsset(file)"
                  @toggle-select="file => store.toggleSelectId(file.id)"
                />
              </PerfectScrollbar>
            </div>

            <MediaBulkActionBar
              v-if="store.selectedCount"
              :selected-count="store.selectedCount"
              :selected-size-bytes="store.selectedAssetsSizeBytes"
              :is-trash-mode="store.isTrashMode"
              :deleting="deleting"
              :restoring="restoring"
              @restore="onRestoreSelected"
              @force-delete="isForceDeleteConfirmOpen = true"
              @move-folder="isMoveFolderOpen = true"
              @delete="onDeleteSelected"
              @clear-selection="store.clearSelection()"
            />

            <TablePagination
              v-model:page="page"
              :items-per-page="store.pagination.itemsPerPage"
              :total-items="store.total"
              class="flex-shrink-0"
            />
          </VCol>

          <!-- ============ CỘT PHẢI: CHI TIẾT (col-md-2) ============ -->
          <VCol
            v-if="store.isDetailOpen"
            cols="12"
            md="2"
            class="border-s d-flex flex-column media-col"
          >
            <MediaDetailSidebar use-store />
          </VCol>
        </VRow>
      </VCard>
    </VMain>

    <AiGenerateImageDialog
      v-model="aiDialogOpen"
      :folder="store.filters.folder || 'root'"
      :initial-prompt="store.aiGenerateDialog.initialPrompt"
      :initial-style="store.aiGenerateDialog.initialStyle"
      :initial-aspect-ratio="store.aiGenerateDialog.initialAspectRatio"
      @saved="onAiImageSaved"
    />

    <MediaConfirmDialog
      v-model="isForceDeleteConfirmOpen"
      title="Xóa vĩnh viễn tệp tin"
      :message="`Bạn chắc chắn muốn xóa vĩnh viễn ${store.selectedCount} tệp tin đã chọn? File vật lý và dữ liệu liên kết sẽ bị xóa hoàn toàn, không thể khôi phục.`"
      confirm-text="Xóa vĩnh viễn"
      :loading="deleting"
      @confirm="onForceDeleteSelected"
    />

    <MediaMoveFolderDialog
      v-model="isMoveFolderOpen"
      :folders="store.folders"
      :selected-count="store.selectedCount"
      :initial-folder="store.filters.folder || 'root'"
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

.media-col {
  min-block-size: 0;
  overflow: hidden;
}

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

.media-grid-scroll {
  position: relative;
  flex: 1 1 0;
  min-block-size: 0;
}
</style>
