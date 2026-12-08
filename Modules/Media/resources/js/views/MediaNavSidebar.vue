<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái điều hướng thư viện Media (Bộ lọc nhanh,
  Cây thư mục và Khối thống kê dung lượng ở đáy cột).
  =====================================================================

  Tuân thủ Section 5 & 7 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - `VCol` (cols="12" md="2") là `d-flex flex-column`, vùng điều hướng giữa
  cuộn độc lập bằng `PerfectScrollbar`, khối dung lượng ghim cố định đáy cột.
  - Không tự gọi store/API trực tiếp; nhận dữ liệu qua props và phát sự kiện
  lên trang cha điều phối.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - onSelectQuick(id): phát `selectQuick` khi chọn bộ lọc nhanh.
  - onSelectFolder(node): phát `selectFolder` khi chọn/bỏ chọn thư mục.
  - onToggleFolder(node): phát `toggleFolder` khi mở/thu gọn thư mục con.
  - getScrollRef() / updateScrollbar(): expose cho cha đồng bộ `ResizeObserver`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `quickFilters`, `activeQuickFilter`, `folderTree`,
  `activeFolder`, `expandedFolders`, `footerStats`.
  - OUTPUT: emits `selectQuick`, `selectFolder`, `toggleFolder`.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import { fmtSize } from '../utils/mediaFormat'
import MediaFolderTreeItem from '../components/MediaFolderTreeItem.vue'

defineProps({
  quickFilters: {
    type: Array,
    default: () => [],
  },
  activeQuickFilter: {
    type: String,
    default: 'all',
  },
  folderTree: {
    type: Array,
    default: () => [],
  },
  activeFolder: {
    type: String,
    default: '',
  },
  expandedFolders: {
    type: Object,
    default: () => ({}),
  },
  footerStats: {
    type: Object,
    default: () => ({
      label: 'Dung lượng thư viện',
      sizeBytes: 0,
      filesCount: 0,
    }),
  },
})

const emit = defineEmits([
  'selectQuick',
  'selectFolder',
  'toggleFolder',
])

const leftScrollRef = ref(null)

/**
 * CHỨC NĂNG: Phát sự kiện chọn bộ lọc nhanh lên component cha.
 * INPUT: id (string). OUTPUT: void.
 */
function onSelectQuick(id) {
  emit('selectQuick', id)
}

/**
 * CHỨC NĂNG: Phát sự kiện chọn/bỏ lọc thư mục lên component cha.
 * INPUT: node (Object). OUTPUT: void.
 */
function onSelectFolder(node) {
  emit('selectFolder', node)
}

/**
 * CHỨC NĂNG: Phát sự kiện đóng/mở nhánh thư mục con lên component cha.
 * INPUT: node (Object). OUTPUT: void.
 */
function onToggleFolder(node) {
  emit('toggleFolder', node)
}

/**
 * CHỨC NĂNG: Trả về instance `PerfectScrollbar` để component cha gắn ResizeObserver.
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
          v-for="item in quickFilters"
          :key="item.id"
          class="nav-item rounded pa-2 d-flex align-center justify-space-between gap-2 cursor-pointer"
          :class="{ 'nav-item--active': activeQuickFilter === item.id }"
          @click="onSelectQuick(item.id)"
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
          @click="onSelectFolder({ id: '' })"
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
          @select="onSelectFolder"
          @toggle="onToggleFolder"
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
