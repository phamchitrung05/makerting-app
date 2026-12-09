<!--
  =====================================================================
  CHỨC NĂNG FILE: Chế độ xem Danh sách (`VTable`) cho cột giữa Thư viện Media,
  bao gồm skeleton nạp lần đầu, dòng tệp đang tải lên và bảng chi tiết.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - showSkeleton : hiển thị 8 dòng skeleton khi đang tải lần đầu chưa có dữ liệu.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `items`, `uploadingFiles`, `loading`, `selectedAssetId`,
  `selectedIdSet`, `allPageSelected`, `somePageSelected`.
  - OUTPUT: emits `select(file)`, `toggleSelect(file)`, `toggleSelectAll`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { extOf, fmtDate, fmtSize, kindMeta, thumbOf } from '../utils/mediaFormat'
import GoogleDriveLogo from './GoogleDriveLogo.vue'

const props = defineProps({
  items: {
    type: Array,
    default: () => [],
  },
  uploadingFiles: {
    type: Array,
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
  selectedAssetId: {
    type: Number,
    default: null,
  },
  selectedIdSet: {
    type: Object,
    default: () => new Set(),
  },
  allPageSelected: {
    type: Boolean,
    default: false,
  },
  somePageSelected: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['select', 'toggleSelect', 'toggleSelectAll'])

const showSkeleton = computed(() => props.loading && !props.items.length && !props.uploadingFiles.length)
</script>

<template>
  <!-- Skeleton lần nạp đầu -->
  <div
    v-if="showSkeleton"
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

  <!-- Bảng danh sách Media -->
  <div
    v-else
    class="media-list-wrap border rounded overflow-hidden"
    :class="{ 'media-list-wrap--loading': loading }"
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
              @click.stop="emit('toggleSelectAll')"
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
          class="media-list-row media-list-row--uploading"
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
          v-for="file in items"
          :key="file.id"
          class="media-list-row cursor-pointer"
          :class="{ 'media-list-row--selected': selectedAssetId === file.id }"
          @click="emit('select', file)"
        >
          <td>
            <VCheckboxBtn
              :model-value="selectedIdSet.has(file.id)"
              color="primary"
              density="compact"
              @click.stop="emit('toggleSelect', file)"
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
              @click.stop="emit('select', file)"
            >
              <VIcon icon="tabler-eye" />
            </IconBtn>
          </td>
        </tr>
      </tbody>
    </VTable>
  </div>
</template>

<style scoped lang="scss">
.media-list-wrap {
  background: rgb(var(--v-theme-surface));
  transition: opacity 0.15s ease;
}

.media-list-wrap--loading {
  opacity: 0.55;
  pointer-events: none;
}

.media-list-table :deep(th) {
  font-size: 12px;
  text-transform: uppercase;
  letter-spacing: 0.4px;
}

.media-list-row {
  transition: background 0.12s ease;
}

.media-list-row--uploading {
  background: rgba(var(--v-theme-primary), 0.03);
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
