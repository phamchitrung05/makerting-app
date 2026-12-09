<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Media" bên trong cột ngữ cảnh `OmniChatContextSidebar.vue`.
  =====================================================================

  Hiển thị kho ảnh/tệp của hội thoại hiện tại theo 3 nhóm nguồn (AI thiết kế,
  Nhân viên gửi, Khách gửi), kèm nút Chọn/Tải ảnh, Làm mới, Lưu về Media,
  Xem lớn và Gửi cho khách.

  CÁC HÀM/COMPUTED TRONG FILE:
  - updateScroll(): Expose cập nhật kích thước `PerfectScrollbar`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : v-model `originFilter`, props `filterChips`, `items`, `loading`,
  `savingMediaKey`, `sending`.
  - OUTPUT: Emit `update:originFilter`, `openMediaPicker`, `refreshMedia`,
  `previewMedia`, `saveInboundMedia`, `sendMedia`.
  =====================================================================
-->
<script setup>
import { nextTick, ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import {
  formatOmniMediaDate,
  omniMediaOriginColor,
  omniMediaOriginLabel,
} from '../../utils/omniMediaUi'

defineProps({
  filterChips: {
    type: Array,
    default: () => [],
  },
  items: {
    type: Array,
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
  savingMediaKey: {
    type: String,
    default: '',
  },
  sending: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'openMediaPicker',
  'refreshMedia',
  'previewMedia',
  'saveInboundMedia',
  'sendMedia',
])

const originFilter = defineModel('originFilter', { type: String, default: 'all' })

const mediaScrollRef = ref(null)

/**
 * CHỨC NĂNG: Cập nhật kích thước `PerfectScrollbar` sau khi danh sách media thay đổi.
 */
async function updateScroll() {
  await nextTick()
  mediaScrollRef.value?.ps?.update()
}

defineExpose({ updateScroll })
</script>

<template>
  <div class="omni-media-tab-root d-flex flex-column">
    <div class="px-4 py-3 border-b flex-shrink-0">
      <div class="d-flex align-center justify-space-between gap-2 mb-3">
        <VBtn
          variant="tonal"
          color="primary"
          size="small"
          prepend-icon="tabler-photo-plus"
          @click="emit('openMediaPicker')"
        >
          Chọn / Tải ảnh
        </VBtn>

        <IconBtn
          size="small"
          color="secondary"
          aria-label="Làm mới danh sách media"
          :loading="loading"
          @click="emit('refreshMedia')"
        >
          <VIcon
            icon="tabler-refresh"
            size="18"
          />
        </IconBtn>
      </div>

      <div class="d-flex align-center flex-wrap gap-2">
        <VChip
          v-for="chip in filterChips"
          :key="chip.key"
          size="small"
          :variant="originFilter === chip.key ? 'flat' : 'tonal'"
          :color="originFilter === chip.key ? 'primary' : 'secondary'"
          label
          class="cursor-pointer"
          @click="originFilter = chip.key"
        >
          {{ chip.label }} ({{ chip.count }})
        </VChip>
      </div>
    </div>

    <PerfectScrollbar
      ref="mediaScrollRef"
      :options="{ wheelPropagation: false, suppressScrollX: true }"
      class="omni-chat-scroll-full pa-4"
    >
      <div
        v-if="loading && !items.length"
        class="d-flex flex-column align-center justify-center py-10"
      >
        <VProgressCircular
          indeterminate
          color="primary"
        />
        <div class="text-body-2 text-medium-emphasis mt-3">
          Đang tải tài nguyên media...
        </div>
      </div>

      <div
        v-else-if="!items.length"
        class="d-flex flex-column align-center justify-center text-center py-10 px-4"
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
        <div class="text-subtitle-2 font-weight-medium text-high-emphasis mb-1">
          Chưa có ảnh hoặc tệp media nào
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Ảnh do AI thiết kế, nhân viên gửi hoặc khách hàng gửi trong hội thoại này sẽ được tự động lưu tại đây.
        </div>
      </div>

      <div
        v-else
        class="omni-media-grid"
      >
        <div
          v-for="item in items"
          :key="item.key"
          class="omni-media-card rounded border overflow-hidden d-flex flex-column"
        >
          <div
            class="omni-media-card__thumb cursor-pointer"
            @click="emit('previewMedia', item)"
          >
            <VImg
              v-if="item.type === 'image' && (item.thumb_url || item.url)"
              :src="item.thumb_url || item.url"
              aspect-ratio="1"
              cover
            />
            <div
              v-else
              class="omni-media-card__file d-flex flex-column align-center justify-center h-100 text-medium-emphasis pa-3"
            >
              <VIcon
                icon="tabler-file"
                size="28"
              />
              <span class="text-caption mt-1 text-truncate w-100 text-center">
                {{ item.name }}
              </span>
            </div>

            <VChip
              size="x-small"
              :color="omniMediaOriginColor(item.origin)"
              variant="flat"
              label
              class="omni-media-card__badge"
            >
              {{ omniMediaOriginLabel(item.origin) }}
            </VChip>

            <VChip
              v-if="item.is_draft"
              size="x-small"
              color="warning"
              variant="flat"
              label
              class="omni-media-card__draft"
            >
              Nháp
            </VChip>
          </div>

          <div class="pa-2 d-flex flex-column gap-1 flex-grow-1 justify-space-between">
            <div>
              <div
                class="text-caption font-weight-medium text-high-emphasis text-truncate"
                :title="item.name"
              >
                {{ item.name }}
              </div>
              <div class="text-caption text-disabled text-truncate">
                {{ formatOmniMediaDate(item.created_at) || item.origin_label }}
              </div>
            </div>

            <div class="d-flex align-center justify-end gap-1 mt-1">
              <IconBtn
                v-if="item.origin === 'customer' && !item.is_saved_media"
                size="x-small"
                color="success"
                aria-label="Lưu về thư viện Media"
                :loading="savingMediaKey === item.key"
                @click="emit('saveInboundMedia', item)"
              >
                <VIcon
                  icon="tabler-bookmark-plus"
                  size="16"
                />
                <VTooltip
                  activator="parent"
                  location="top"
                >
                  Lưu về Media
                </VTooltip>
              </IconBtn>

              <IconBtn
                size="x-small"
                color="secondary"
                aria-label="Xem chi tiết ảnh"
                @click="emit('previewMedia', item)"
              >
                <VIcon
                  icon="tabler-eye"
                  size="16"
                />
                <VTooltip
                  activator="parent"
                  location="top"
                >
                  Xem lớn
                </VTooltip>
              </IconBtn>

              <IconBtn
                size="x-small"
                color="primary"
                aria-label="Gửi ảnh này cho khách"
                :disabled="sending"
                @click="emit('sendMedia', item)"
              >
                <VIcon
                  icon="tabler-send"
                  size="16"
                />
                <VTooltip
                  activator="parent"
                  location="top"
                >
                  Gửi cho khách
                </VTooltip>
              </IconBtn>
            </div>
          </div>
        </div>
      </div>
    </PerfectScrollbar>
  </div>
</template>

<style scoped>
.omni-media-tab-root {
  flex: 1 1 0%;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.omni-media-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.omni-media-card {
  background-color: rgb(var(--v-theme-surface));
  min-inline-size: 0;
}

.omni-media-card__thumb {
  position: relative;
  aspect-ratio: 1;
  background-color: rgba(var(--v-theme-on-surface), 0.04);
}

.omni-media-card__badge {
  position: absolute;
  inset-block-start: 6px;
  inset-inline-start: 6px;
}

.omni-media-card__draft {
  position: absolute;
  inset-block-start: 6px;
  inset-inline-end: 6px;
}
</style>
