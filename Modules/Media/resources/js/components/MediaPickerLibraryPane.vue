<!--
  =====================================================================
  CHỨC NĂNG FILE: Nội dung 3 cột của Tab "Thư viện" trong MediaPickerDialog.
  =====================================================================
  Cột trái: Cây thư mục + thống kê dung lượng.
  Cột giữa: Tìm kiếm, lọc loại, lưới chọn thẻ media & phân trang.
  Cột phải: Panel chi tiết `MediaDetailSidebar`.
  =====================================================================
-->
<script setup>
import { nextTick, ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import { MEDIA_PICKER_KIND_OPTIONS } from '../data/mediaAiStaticData'
import { fmtDate, fmtSize, kindMeta, thumbOf } from '../utils/mediaFormat'
import MediaDetailSidebar from '../views/MediaDetailSidebar.vue'
import GoogleDriveLogo from './GoogleDriveLogo.vue'
import MediaFolderTreeItem from './MediaFolderTreeItem.vue'

const props = defineProps({
  folderTree: { type: Array, default: () => [] },
  folderFilter: { type: String, default: '' },
  expandedFolders: { type: Object, default: () => ({}) },
  totalFiles: { type: Number, default: 0 },
  totalSizeBytes: { type: Number, default: 0 },
  search: { type: String, default: '' },
  kindFilter: { type: String, default: '' },
  allowedKinds: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  items: { type: Array, default: () => [] },
  selectedIds: { type: Object, required: true },
  inspectedAsset: { type: Object, default: null },
  canInspectPrev: { type: Boolean, default: false },
  canInspectNext: { type: Boolean, default: false },
  isRightSidebarOpen: { type: Boolean, default: true },
  page: { type: Number, default: 1 },
  itemsPerPage: { type: Number, default: 24 },
  totalItems: { type: Number, default: 0 },
})

const emit = defineEmits([
  'update:search',
  'update:kindFilter',
  'update:page',
  'update:isRightSidebarOpen',
  'selectFolder',
  'toggleFolderExpand',
  'refresh',
  'toggleAsset',
  'stepInspected',
  'assetUpdated',
  'assetDeleted',
  'generateFromPrompt',
])

const libraryScrollRef = ref(null)
const folderScrollRef = ref(null)

function isSelected(asset) {
  return props.selectedIds?.has?.(asset.id) || false
}

function syncScrollbars() {
  nextTick(() => {
    libraryScrollRef.value?.ps?.update()
    folderScrollRef.value?.ps?.update()
  })
}

defineExpose({ syncScrollbars })
</script>

<template>
  <VRow
    no-gutters
    class="media-picker-cols"
  >
    <!-- CỘT TRÁI: PANEL THƯ MỤC -->
    <VCol
      cols="12"
      md="3"
      lg="2"
      class="border-e d-flex flex-column media-picker-col"
    >
      <PerfectScrollbar
        ref="folderScrollRef"
        :options="{ wheelPropagation: false, suppressScrollX: true }"
        class="media-picker-scroll pa-4"
      >
        <div
          class="nav-item rounded pa-2 d-flex align-center justify-space-between gap-2 cursor-pointer mb-3"
          :class="{ 'nav-item--active': !folderFilter }"
          @click="emit('selectFolder', { id: '' })"
        >
          <div class="d-flex align-center flex-grow-1 media-truncate-wrap">
            <VIcon
              icon="tabler-layout-grid"
              size="18"
              :color="!folderFilter ? 'white' : undefined"
              class="me-2 flex-shrink-0"
            />
            <span
              class="text-body-2 font-weight-medium text-truncate"
              :class="!folderFilter ? 'text-white' : 'text-high-emphasis'"
            >
              Tất cả tệp tin
            </span>
          </div>
          <VChip
            size="x-small"
            :variant="!folderFilter ? 'flat' : 'tonal'"
            :color="!folderFilter ? undefined : 'secondary'"
            :class="!folderFilter ? 'nav-count--active flex-shrink-0' : 'flex-shrink-0'"
            label
          >
            {{ totalFiles || totalItems }}
          </VChip>
        </div>

        <VDivider class="mb-3" />

        <div class="d-flex justify-space-between align-center mb-2">
          <span class="text-caption font-weight-medium text-medium-emphasis text-uppercase">
            Thư mục
          </span>
          <VBtn
            v-if="folderFilter"
            variant="text"
            size="x-small"
            color="secondary"
            @click="emit('selectFolder', { id: '' })"
          >
            Bỏ lọc
          </VBtn>
        </div>

        <div class="d-flex flex-column gap-2 media-folder-tree">
          <MediaFolderTreeItem
            v-for="folder in folderTree"
            :key="folder.id"
            :node="folder"
            :active-folder="folderFilter"
            :expanded-folders="expandedFolders"
            @select="emit('selectFolder', $event)"
            @toggle="emit('toggleFolderExpand', $event)"
          />
          <p
            v-if="!folderTree.length"
            class="text-caption text-medium-emphasis px-2 py-1 mb-0"
          >
            Chưa có thư mục nào
          </p>
        </div>
      </PerfectScrollbar>

      <VDivider class="flex-shrink-0" />

      <div class="pa-4 flex-shrink-0">
        <div class="text-body-2 font-weight-medium text-high-emphasis mb-1">
          Dung lượng thư viện
        </div>
        <div class="d-flex justify-space-between align-center text-caption text-medium-emphasis">
          <span>{{ fmtSize(totalSizeBytes) }}</span>
          <span class="font-weight-medium text-high-emphasis">{{ totalFiles }} tệp</span>
        </div>
      </div>
    </VCol>

    <!-- CỘT GIỮA: THANH TÌM KIẾM + LƯỚI MEDIA + PHÂN TRANG -->
    <VCol
      cols="12"
      :md="isRightSidebarOpen ? 7 : 9"
      :lg="isRightSidebarOpen ? 8 : 10"
      class="d-flex flex-column media-picker-col"
    >
      <div class="px-5 py-4 flex-shrink-0">
        <VRow align="end">
          <VCol
            cols="12"
            :md="allowedKinds.length === 1 ? 10 : 7"
          >
            <AppTextField
              :model-value="search"
              label="Tìm kiếm"
              placeholder="Tìm theo tên tệp, alt text..."
              prepend-inner-icon="tabler-search"
              clearable
              @update:model-value="emit('update:search', $event ?? '')"
            />
          </VCol>
          <VCol
            v-if="allowedKinds.length !== 1"
            cols="12"
            sm="9"
            md="4"
          >
            <AppSelect
              :model-value="kindFilter"
              label="Loại media"
              :items="MEDIA_PICKER_KIND_OPTIONS"
              @update:model-value="emit('update:kindFilter', $event ?? '')"
            />
          </VCol>
          <VCol
            cols="12"
            :sm="allowedKinds.length === 1 ? 12 : 3"
            :md="allowedKinds.length === 1 ? 2 : 1"
            class="d-flex justify-end gap-2"
          >
            <VBtn
              variant="tonal"
              color="secondary"
              icon="tabler-refresh"
              aria-label="Làm mới danh sách"
              :loading="loading"
              @click="emit('refresh')"
            />
            <VBtn
              v-if="!isRightSidebarOpen"
              variant="tonal"
              color="primary"
              icon="tabler-layout-sidebar-right-expand"
              aria-label="Mở panel chi tiết"
              @click="emit('update:isRightSidebarOpen', true)"
            />
          </VCol>
        </VRow>
      </div>

      <VDivider class="flex-shrink-0" />

      <PerfectScrollbar
        ref="libraryScrollRef"
        :options="{ wheelPropagation: false, suppressScrollX: true }"
        class="media-picker-scroll pa-5"
      >
        <div
          v-if="loading && !items.length"
          class="d-flex flex-column align-center justify-center py-12"
        >
          <VProgressCircular
            indeterminate
            color="primary"
          />
          <div class="text-body-2 text-medium-emphasis mt-3">
            Đang tải danh sách media...
          </div>
        </div>

        <div
          v-else-if="!items.length"
          class="d-flex flex-column align-center justify-center py-12 text-center"
        >
          <VAvatar
            color="secondary"
            variant="tonal"
            size="48"
            class="mb-3"
          >
            <VIcon
              icon="tabler-photo-off"
              size="24"
            />
          </VAvatar>
          <div class="text-subtitle-1 font-weight-medium mb-1">
            Chưa có media nào phù hợp
          </div>
          <div class="text-body-2 text-medium-emphasis">
            Hãy thử đổi thư mục, từ khóa hoặc chuyển sang tab Tải lên / Tạo bằng AI.
          </div>
        </div>

        <div
          v-else
          class="media-grid"
        >
          <div
            v-for="asset in items"
            :key="asset.id"
            class="media-card rounded cursor-pointer"
            :class="{
              'media-card--selected': isSelected(asset),
              'media-card--inspected': inspectedAsset?.id === asset.id && !isSelected(asset),
            }"
            @click="emit('toggleAsset', asset)"
          >
            <div class="media-card__thumb">
              <VImg
                v-if="asset.kind === 'image' && thumbOf(asset)"
                :src="thumbOf(asset)"
                aspect-ratio="1"
                cover
              />
              <div
                v-else
                class="media-card__icon"
                :class="kindMeta(asset.kind).bgClass"
              >
                <VIcon
                  :icon="kindMeta(asset.kind).icon"
                  size="30"
                  :color="kindMeta(asset.kind).bgClass ? 'white' : 'secondary'"
                />
                <span class="text-caption">
                  {{ asset.visibility === 'private' && asset.kind === 'image' ? 'Riêng tư' : kindMeta(asset.kind).label }}
                </span>
              </div>

              <div
                v-if="isSelected(asset)"
                class="media-card__check"
              >
                <VIcon
                  icon="tabler-circle-check-filled"
                  color="primary"
                  size="22"
                />
              </div>
            </div>

            <div class="media-card__meta pa-3">
              <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate mb-1">
                {{ asset.title }}
              </div>
              <div class="d-flex align-center justify-space-between gap-2 text-caption text-medium-emphasis">
                <span class="text-truncate">
                  {{ asset.width && asset.height ? `${asset.width}×${asset.height}` : fmtSize(asset.size) }}
                  <template v-if="fmtDate(asset.created_at)">
                    • {{ fmtDate(asset.created_at) }}
                  </template>
                </span>
                <GoogleDriveLogo
                  v-if="asset.google_drive?.file_id"
                  :size="14"
                  title="Đã đồng bộ Google Drive"
                />
              </div>
            </div>
          </div>
        </div>
      </PerfectScrollbar>

      <TablePagination
        :page="page"
        :items-per-page="itemsPerPage"
        :total-items="totalItems"
        class="flex-shrink-0"
        @update:page="emit('update:page', $event)"
      />
    </VCol>

    <!-- CỘT PHẢI: CHI TIẾT MEDIA 2 TAB GIỐNG PAGE MEDIA -->
    <VCol
      v-if="isRightSidebarOpen"
      cols="12"
      md="2"
      class="border-s d-flex flex-column media-picker-col"
    >
      <MediaDetailSidebar
        :asset="inspectedAsset"
        :can-prev="canInspectPrev"
        :can-next="canInspectNext"
        @prev="emit('stepInspected', -1)"
        @next="emit('stepInspected', 1)"
        @updated="emit('assetUpdated', $event)"
        @deleted="emit('assetDeleted', $event)"
        @generate-from-prompt="emit('generateFromPrompt', $event)"
        @close="emit('update:isRightSidebarOpen', false)"
      />
    </VCol>
  </VRow>
</template>

<style scoped lang="scss">
.media-picker-cols {
  flex: 1 1 0%;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow-y: auto;

  @media (min-width: 960px) {
    flex-wrap: nowrap;
    overflow: hidden;
  }
}

.media-picker-col {
  min-block-size: 0;
  overflow: hidden;

  @media (min-width: 960px) {
    align-self: stretch;
    block-size: 100%;
    max-block-size: 100%;
  }
}

.media-picker-scroll {
  position: relative;
  flex: 1 1 0%;
  min-block-size: 0;
  overflow: hidden;
}

.media-truncate-wrap {
  min-inline-size: 0;
  overflow: hidden;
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

.nav-item--sub,
.media-folder-tree :deep(.nav-item--sub) {
  background: rgba(var(--v-theme-primary), 0.12);
}

.nav-count--active {
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-primary)) !important;
}

.media-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;

  @media (min-width: 600px) {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }

  @media (min-width: 960px) {
    grid-template-columns: repeat(6, minmax(0, 1fr));
  }
}

.media-card {
  border: 1.5px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  min-inline-size: 0;
  overflow: hidden;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;

  &:hover {
    border-color: rgba(var(--v-theme-primary), 0.55);
  }

  &--selected {
    border-color: rgb(var(--v-theme-primary));
    box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
  }

  &--inspected {
    border-color: rgba(var(--v-theme-primary), 0.5);
  }

  &__thumb {
    position: relative;
    aspect-ratio: 1;
    background: rgba(var(--v-theme-surface-variant), 0.25);
  }

  &__icon {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    block-size: 100%;
    gap: 6px;
    color: rgba(var(--v-theme-on-surface), 0.6);
  }

  &__check {
    position: absolute;
    inset-block-start: 8px;
    inset-inline-end: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgb(var(--v-theme-surface));
    border-radius: 50%;
    box-shadow: 0 2px 6px rgba(var(--v-shadow-key-umbra-opacity), 0.2);
  }

  &__meta {
    border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    background: rgb(var(--v-theme-surface));
  }
}
</style>
