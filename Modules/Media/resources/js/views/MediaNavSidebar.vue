<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái điều hướng thư viện Media (Bộ lọc nhanh,
  Cây thư mục và Khối thống kê dung lượng ở đáy cột).
  =====================================================================

  Tuân thủ Mục 5.2 & 7.4 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - Smart View trong `views/`: đọc trực tiếp `useMediaAssetStore()` và gọi
  Store Actions (`setQuickFilter`, `toggleFolderFilter`), không nhận chuỗi
  props/emits trung chuyển từ `pages/index.vue`.
  - Chỉ giữ `expandedFolders` làm local `ref({})` nội bộ vì chỉ cột trái cần.
  - `VCol` (cols="12" md="2") là `d-flex flex-column`, vùng điều hướng giữa
  cuộn độc lập bằng `PerfectScrollbar`, khối dung lượng ghim cố định đáy cột.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - onSelectQuick(id)   : gọi `store.setQuickFilter(id)` khi chọn bộ lọc nhanh.
  - onSelectFolder(node): gọi `store.toggleFolderFilter(node?.id)` khi chọn/bỏ lọc thư mục.
  - onToggleFolder(node): mở/thu gọn nhánh thư mục con cục bộ (`expandedFolders`).
  - getScrollRef() / updateScrollbar(): expose cho `useMediaScrollSync`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `useMediaAssetStore` (`quickFilters`, `activeQuickFilter`, `folderTree`,
  `filters.folder`, `footerStats`).
  - OUTPUT: UI cột trái `VCol(md=2)` và dispatch action trực tiếp lên Pinia Store.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import MediaFolderTreeItem from '../components/MediaFolderTreeItem.vue'
import { useMediaAssetStore } from '../stores/mediaAsset'
import { fmtSize } from '../utils/mediaFormat'

const store = useMediaAssetStore()

const expandedFolders = ref({})
const leftScrollRef = ref(null)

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
      <div class="d-flex justify-space-between align-center mb-2">
        <span class="text-caption font-weight-medium text-medium-emphasis text-uppercase">
          Thư mục
        </span>
        <VBtn
          v-if="store.filters.folder"
          variant="text"
          size="x-small"
          color="secondary"
          @click="onSelectFolder({ id: '' })"
        >
          Bỏ lọc
        </VBtn>
      </div>

      <div class="d-flex flex-column gap-2 media-folder-tree">
        <MediaFolderTreeItem
          v-for="folder in store.folderTree"
          :key="folder.id"
          :node="folder"
          :active-folder="store.filters.folder"
          :expanded-folders="expandedFolders"
          @select="onSelectFolder"
          @toggle="onToggleFolder"
        />
        <p
          v-if="!store.folderTree.length"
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
        {{ store.footerStats.label }}
      </div>
      <div class="d-flex justify-space-between align-center text-caption text-medium-emphasis">
        <span>{{ fmtSize(store.footerStats.sizeBytes) }}</span>
        <span class="font-weight-medium text-high-emphasis">{{ store.footerStats.filesCount }} tệp</span>
      </div>
    </div>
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
