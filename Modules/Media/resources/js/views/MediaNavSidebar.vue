<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái điều hướng thư viện Media (Bộ lọc nhanh,
  Cây thư mục kèm CRUD/Google Drive và Khối thống kê dung lượng + Drive
  quota bar ở đáy cột).
  =====================================================================

  Tuân thủ Mục 5.2 & 7.4 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - Smart View trong `views/`: đọc trực tiếp `useMediaAssetStore()` và gọi
  Store Actions (`setQuickFilter`, `toggleFolderFilter`, `createFolder`,
  `updateFolder`, `deleteFolder`, `syncFolderToDrive`, `loadDriveQuota`),
  không nhận chuỗi props/emits trung chuyển từ `pages/index.vue`.
  - Chỉ giữ `expandedFolders` và state mở dialog làm local `ref()` nội bộ.
  - `VCol` (cols="12" md="2") là `d-flex flex-column`, vùng điều hướng giữa
  cuộn độc lập bằng `PerfectScrollbar`, khối dung lượng ghim cố định đáy cột.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - onSelectQuick(id)         : gọi `store.setQuickFilter(id)`.
  - onSelectFolder(node)      : gọi `store.toggleFolderFilter(node?.id)`.
  - onToggleFolder(node)      : mở/thu gọn nhánh thư mục con cục bộ.
  - openCreateFolder(node)    : mở dialog tạo thư mục mới (gốc hoặc con).
  - openEditFolderDrive(node) : mở dialog gắn/đổi Google Drive Folder ID.
  - openDeleteFolder(node)    : mở dialog xóa thư mục an toàn.
  - onSubmitFolderForm(data)  : gửi API tạo/cập nhật thư mục và thông báo.
  - onConfirmDeleteFolder(d)  : gửi API xóa thư mục và thông báo.
  - onSyncFolderDrive(node)   : đồng bộ ngay thư mục lên Google Drive.
  - getScrollRef() / updateScrollbar(): expose cho `useMediaScrollSync`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `useMediaAssetStore` (`quickFilters`, `activeQuickFilter`, `folderTree`,
  `filters.folder`, `footerStats`, `driveQuota`).
  - OUTPUT: UI cột trái `VCol(md=2)` + 2 dialog quản lý thư mục.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import MediaFolderDeleteDialog from '../components/dialogs/MediaFolderDeleteDialog.vue'
import MediaFolderFormDialog from '../components/dialogs/MediaFolderFormDialog.vue'
import MediaFolderTreeItem from '../components/MediaFolderTreeItem.vue'
import { useMediaAssetStore } from '../stores/mediaAsset'
import { fmtSize } from '../utils/mediaFormat'

const store = useMediaAssetStore()
const snackbar = useSnackbar()

const expandedFolders = ref({})
const leftScrollRef = ref(null)

const folderFormOpen = ref(false)
const folderFormMode = ref('create')
const folderFormParentPath = ref('')
const folderFormTarget = ref(null)

const folderDeleteOpen = ref(false)
const folderDeleteTarget = ref(null)

const driveQuotaColor = computed(() => {
  const pct = Number(store.driveQuota.percentUsed) || 0
  if (pct >= 90)
    return 'error'
  if (pct >= 70)
    return 'warning'

  return 'success'
})

/**
 * CHỨC NĂNG: Chọn bộ lọc nhanh trên cột trái thông qua action Pinia Store.
 * INPUT: id (string). OUTPUT: void.
 */
function onSelectQuick(id) {
  store.setQuickFilter(id)
}

/**
 * CHỨC NĂNG: Chọn hoặc bỏ lọc theo thư mục thông qua action Pinia Store.
 * INPUT: node (Object). OUTPUT: void.
 */
function onSelectFolder(node) {
  store.toggleFolderFilter(node?.id || '')
}

/**
 * CHỨC NĂNG: Đóng/mở nhánh thư mục con (state UI cục bộ của cột trái).
 * INPUT: node (Object). OUTPUT: void.
 */
function onToggleFolder(node) {
  expandedFolders.value = {
    ...expandedFolders.value,
    [node.id]: !expandedFolders.value[node.id],
  }
}

/**
 * CHỨC NĂNG: Tự động mở các nhánh cha để người dùng thấy ngay thư mục con vừa tạo.
 * INPUT: fullPath (string). OUTPUT: void.
 */
function expandAncestors(fullPath) {
  const segments = String(fullPath || '').split('/').filter(Boolean)
  if (segments.length <= 1)
    return

  const next = { ...expandedFolders.value }
  for (let i = 1; i < segments.length; i++)
    next[segments.slice(0, i).join('/')] = true

  expandedFolders.value = next
}

/**
 * CHỨC NĂNG: Mở hộp thoại tạo thư mục mới (ở gốc hoặc bên trong một thư mục cha).
 * INPUT: parentNode (Object|null). OUTPUT: void.
 */
function openCreateFolder(parentNode = null) {
  folderFormMode.value = 'create'
  folderFormParentPath.value = parentNode?.id && parentNode.id !== 'root' ? parentNode.id : ''
  folderFormTarget.value = null
  folderFormOpen.value = true
}

/**
 * CHỨC NĂNG: Mở hộp thoại cấu hình Google Drive Folder ID riêng cho một thư mục.
 * INPUT: node (Object). OUTPUT: void.
 */
function openEditFolderDrive(node) {
  if (!node?.id || node.id === 'root')
    return

  folderFormMode.value = 'edit'
  folderFormParentPath.value = ''
  folderFormTarget.value = node
  folderFormOpen.value = true
}

/**
 * CHỨC NĂNG: Mở hộp thoại xác nhận xóa thư mục.
 * INPUT: node (Object). OUTPUT: void.
 */
function openDeleteFolder(node) {
  if (!node?.id || node.id === 'root')
    return

  folderDeleteTarget.value = node
  folderDeleteOpen.value = true
}

/**
 * CHỨC NĂNG: Xử lý submit tạo mới hoặc cập nhật Google Drive Folder ID của thư mục.
 * INPUT: payload ({ mode, path, google_drive_folder_id }). OUTPUT: Promise<void>.
 */
async function onSubmitFolderForm(payload) {
  try {
    if (payload.mode === 'edit') {
      const res = await store.updateFolder({
        path: payload.path,
        google_drive_folder_id: payload.google_drive_folder_id,
      })

      folderFormOpen.value = false
      snackbar.success(res?.message || 'Đã cập nhật cấu hình Google Drive cho thư mục.')

      return
    }

    const res = await store.createFolder({
      path: payload.path,
      google_drive_folder_id: payload.google_drive_folder_id,
    })

    expandAncestors(payload.path)
    folderFormOpen.value = false
    snackbar.success(res?.message || `Đã tạo thư mục "${payload.path}".`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err, 'Không thể lưu thư mục.'))
  }
}

/**
 * CHỨC NĂNG: Xác nhận xóa thư mục theo chế độ người dùng đã chọn.
 * INPUT: payload ({ path, mode }). OUTPUT: Promise<void>.
 */
async function onConfirmDeleteFolder(payload) {
  try {
    const res = await store.deleteFolder(payload)

    folderDeleteOpen.value = false
    snackbar.success(res?.message || 'Đã xóa thư mục.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err, 'Không thể xóa thư mục.'))
  }
}

/**
 * CHỨC NĂNG: Đồng bộ ngay các tệp của một thư mục lên Google Drive.
 * INPUT: node (Object). OUTPUT: Promise<void>.
 */
async function onSyncFolderDrive(node) {
  if (!node?.id || node.id === 'root')
    return

  try {
    const res = await store.syncFolderToDrive(node.id)
    const synced = Number(res?.synced || 0)
    const failed = Number(res?.failed || 0)

    if (failed > 0)
      snackbar.warning(res?.message || `Đồng bộ xong: ${synced} thành công, ${failed} lỗi.`)
    else
      snackbar.success(res?.message || `Đã đồng bộ thư mục "${node.id}" lên Google Drive.`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err, 'Đồng bộ Google Drive thất bại.'))
  }
}

/**
 * CHỨC NĂNG: Làm mới dung lượng Google Drive (bỏ qua cache 5 phút).
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function onRefreshDriveQuota() {
  await store.loadDriveQuota(true)
}

/**
 * CHỨC NĂNG: Trả về instance `PerfectScrollbar` để `useMediaScrollSync` gắn ResizeObserver.
 * INPUT: không. OUTPUT: ComponentPublicInstance|null.
 */
function getScrollRef() {
  return leftScrollRef.value
}

/**
 * CHỨC NĂNG: Cập nhật thanh cuộn `PerfectScrollbar` cột trái.
 * INPUT: không. OUTPUT: void.
 */
function updateScrollbar() {
  leftScrollRef.value?.ps?.update()
}

defineExpose({
  getScrollRef,
  updateScrollbar,
})
</script>

<template>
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
          v-for="item in store.quickFilters"
          :key="item.id"
          class="nav-item rounded pa-2 d-flex align-center justify-space-between gap-2 cursor-pointer"
          :class="{ 'nav-item--active': store.activeQuickFilter === item.id }"
          @click="onSelectQuick(item.id)"
        >
          <div class="d-flex align-center flex-grow-1 media-truncate-wrap">
            <VIcon
              :icon="item.icon"
              size="18"
              :color="store.activeQuickFilter === item.id ? 'white' : undefined"
              class="me-2 flex-shrink-0"
            />
            <span
              class="text-body-1 font-weight-medium text-truncate"
              :class="store.activeQuickFilter === item.id ? 'text-white' : 'text-high-emphasis'"
            >
              {{ item.name }}
            </span>
          </div>
          <VChip
            v-if="item.count !== null && item.count !== undefined"
            size="x-small"
            :variant="store.activeQuickFilter === item.id ? 'flat' : 'tonal'"
            :color="store.activeQuickFilter === item.id ? undefined : 'secondary'"
            :class="store.activeQuickFilter === item.id ? 'nav-count--active flex-shrink-0' : 'flex-shrink-0'"
            label
          >
            {{ item.count }}
          </VChip>
        </div>
      </div>

      <VDivider class="my-4" />

      <!-- Cây thư mục -->
      <div class="d-flex justify-space-between align-center mb-2 gap-1">
        <span class="text-caption font-weight-medium text-medium-emphasis text-uppercase">
          Thư mục
        </span>
        <div class="d-flex align-center gap-1">
          <VBtn
            v-if="store.filters.folder"
            variant="text"
            size="x-small"
            color="secondary"
            @click="onSelectFolder({ id: '' })"
          >
            Bỏ lọc
          </VBtn>
          <VTooltip location="top">
            <template #activator="{ props: tipProps }">
              <IconBtn
                v-bind="tipProps"
                size="x-small"
                density="compact"
                aria-label="Tạo thư mục mới"
                @click="openCreateFolder(null)"
              >
                <VIcon
                  icon="tabler-folder-plus"
                  size="16"
                />
              </IconBtn>
            </template>
            <span>Tạo thư mục mới</span>
          </VTooltip>
        </div>
      </div>

      <div class="d-flex flex-column gap-2 media-folder-tree">
        <MediaFolderTreeItem
          v-for="folder in store.folderTree"
          :key="folder.id"
          :node="folder"
          :active-folder="store.filters.folder"
          :expanded-folders="expandedFolders"
          :syncing-path="store.folderSyncingPath"
          :drive-enabled="store.driveQuota.enabled"
          @select="onSelectFolder"
          @toggle="onToggleFolder"
          @create-subfolder="openCreateFolder"
          @edit-drive="openEditFolderDrive"
          @sync-drive="onSyncFolderDrive"
          @delete-folder="openDeleteFolder"
        />
        <p
          v-if="!store.folderTree.length"
          class="text-caption text-medium-emphasis px-2 py-1"
        >
          Chưa có thư mục nào
        </p>
      </div>
    </PerfectScrollbar>

    <!-- Dung lượng lưu trữ cố định dưới cùng cột trái (Thư viện + Google Drive Quota Bar) -->
    <VDivider class="flex-shrink-0" />
    <div class="pa-4 flex-shrink-0">
      <div class="text-body-1 font-weight-medium text-high-emphasis mb-1">
        {{ store.footerStats.label }}
      </div>
      <div class="d-flex justify-space-between align-center text-caption text-medium-emphasis">
        <span>{{ fmtSize(store.footerStats.sizeBytes) }}</span>
        <span class="font-weight-medium text-high-emphasis">{{ store.footerStats.filesCount }} tệp</span>
      </div>

      <!-- Thanh tiến trình dung lượng ổ đĩa Google Drive -->
      <VDivider class="my-3" />
      <div class="d-flex align-center justify-space-between gap-1">
        <VTooltip
          :disabled="!store.driveQuota.accountEmail"
          location="top"
        >
          <template #activator="{ props: tipProps }">
            <div
              v-bind="tipProps"
              class="d-flex align-center gap-1 media-truncate-wrap"
            >
              <VIcon
                icon="tabler-brand-google-drive"
                size="16"
                :color="store.driveQuota.connected ? 'primary' : 'secondary'"
                class="flex-shrink-0"
              />
              <span class="text-body-2 font-weight-medium text-high-emphasis text-truncate">
                Google Drive
              </span>
            </div>
          </template>
          <span>{{ store.driveQuota.accountEmail }}</span>
        </VTooltip>

        <IconBtn
          size="x-small"
          density="compact"
          :loading="store.driveQuota.loading"
          aria-label="Làm mới dung lượng Google Drive"
          @click="onRefreshDriveQuota"
        >
          <VIcon
            icon="tabler-refresh"
            size="14"
          />
        </IconBtn>
      </div>

      <template v-if="store.driveQuota.enabled && store.driveQuota.connected">
        <VProgressLinear
          :model-value="store.driveQuota.percentUsed"
          :color="driveQuotaColor"
          height="6"
          rounded
          class="my-2"
        />
        <div class="d-flex justify-space-between align-center text-caption text-medium-emphasis">
          <span>Đã dùng {{ fmtSize(store.driveQuota.usageBytes) }}</span>
          <span class="font-weight-medium text-high-emphasis">
            {{ store.driveQuota.limitBytes > 0 ? fmtSize(store.driveQuota.limitBytes) : 'Không giới hạn' }}
          </span>
        </div>
        <div
          v-if="store.driveQuota.limitBytes > 0"
          class="d-flex justify-space-between align-center text-caption text-medium-emphasis mt-1"
        >
          <span>Còn lại {{ fmtSize(store.driveQuota.remainingBytes || 0) }}</span>
          <span
            class="font-weight-medium"
            :class="`text-${driveQuotaColor}`"
          >
            {{ store.driveQuota.percentUsed }}%
          </span>
        </div>
      </template>

      <div
        v-else-if="!store.driveQuota.enabled"
        class="text-caption text-disabled mt-1"
      >
        Chưa bật đồng bộ Google Drive
      </div>

      <div
        v-else
        class="text-caption text-warning mt-1 text-truncate"
        :title="store.driveQuota.message || 'Không kết nối được Google Drive'"
      >
        {{ store.driveQuota.message || 'Không kết nối được Google Drive' }}
      </div>
    </div>

    <MediaFolderFormDialog
      v-model="folderFormOpen"
      :mode="folderFormMode"
      :folders="store.folders"
      :parent-path="folderFormParentPath"
      :target-node="folderFormTarget"
      :loading="store.folderSaving"
      :drive-enabled="store.driveQuota.enabled"
      @submit="onSubmitFolderForm"
    />

    <MediaFolderDeleteDialog
      v-model="folderDeleteOpen"
      :target-node="folderDeleteTarget"
      :loading="store.folderSaving"
      @confirm="onConfirmDeleteFolder"
    />
  </VCol>
</template>

<style scoped lang="scss">
@media (min-width: 960px) {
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

.media-truncate-wrap {
  min-inline-size: 0;
}

.media-left-scroll {
  position: relative;
  flex: 1 1 0;
  min-block-size: 0;
}

.nav-item,
.media-folder-tree :deep(.nav-item) {
  transition: background 0.15s ease;
}

.nav-item:hover:not(.nav-item--active):not(.nav-item--parent):not(.nav-item--sub),
.media-folder-tree :deep(.nav-item:hover:not(.nav-item--active):not(.nav-item--parent):not(.nav-item--sub)) {
  background: rgba(var(--v-theme-primary), 0.06);
}

.nav-item--active {
  background: rgb(var(--v-theme-primary));
}

.nav-item--active:hover {
  background: rgba(var(--v-theme-primary), 0.85);
}

.nav-item--parent,
.media-folder-tree :deep(.nav-item--parent) {
  background: rgba(var(--v-theme-primary), 0.08);
}

.nav-item--parent:hover,
.media-folder-tree :deep(.nav-item--parent:hover) {
  background: rgba(var(--v-theme-primary), 0.16);
}

.nav-item--sub,
.media-folder-tree :deep(.nav-item--sub) {
  background: rgba(var(--v-theme-primary), 0.12);
}

.nav-item--sub:hover,
.media-folder-tree :deep(.nav-item--sub:hover) {
  background: rgba(var(--v-theme-primary), 0.2);
}

.nav-count--active {
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-primary)) !important;
}
</style>
