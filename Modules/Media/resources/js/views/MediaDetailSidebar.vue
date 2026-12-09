<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel chi tiết media (CỘT PHẢI) ghép preview, 2 tab & dialog.
  =====================================================================
  Ủy quyền state/API sang `useMediaDetailPanel.js`, khung preview sang
  `MediaDetailPreviewBox.vue`, nội dung 2 tab sang `MediaDetailInfoTab.vue`
  & `MediaDetailPromptTab.vue`, lightbox sang `MediaLightboxDialog.vue`.

  INPUT/OUTPUT CỦA COMPONENT:
  - PROPS : useStore (Boolean), asset (MediaAsset|null), canPrev (Boolean), canNext (Boolean), trashed (Boolean).
  - EMITS : close, prev, next, updated(asset), deleted(id), restored(asset), generateFromPrompt(payload).
  =====================================================================
-->
<script setup>
import { nextTick, ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import MediaDetailPreviewBox from '../components/detail/MediaDetailPreviewBox.vue'
import MediaConfirmDialog from '../components/dialogs/MediaConfirmDialog.vue'
import MediaLightboxDialog from '../components/dialogs/MediaLightboxDialog.vue'
import MediaDetailInfoTab from '../components/tabs/MediaDetailInfoTab.vue'
import MediaDetailPromptTab from '../components/tabs/MediaDetailPromptTab.vue'
import { useMediaDetailPanel } from '../composables/useMediaDetailPanel'

const props = defineProps({
  useStore: { type: Boolean, default: false },
  asset: { type: Object, default: null },
  canPrev: { type: Boolean, default: false },
  canNext: { type: Boolean, default: false },
  trashed: { type: Boolean, default: false },
})

const emit = defineEmits(['close', 'prev', 'next', 'updated', 'deleted', 'restored', 'generateFromPrompt'])

const tabScrollRef = ref(null)
const previewBoxRef = ref(null)
const lightboxDialogRef = ref(null)

const {
  effectiveCanPrev,
  effectiveCanNext,
  effectiveTrashed,
  liveAsset,
  previewTab,
  copiedKey,
  saving,
  deleting,
  restoring,
  isForceDeleteConfirmOpen,
  downloading,
  sharing,
  previewFailed,
  folderSearch,
  formErrors,
  detailForm,
  promptForm,
  isAiGeneratedImage,
  folderSuggestions,
  resolvedPreviewUrl,
  canZoomPreview,
  resolvedFullscreenUrl,
  resolvedPathText,
  isMetadataDirty,
  dimensionsText,
  sizeDetailText,
  syncTabScroll,
  updateDetailField,
  addTag,
  removeTag,
  saveMetadata,
  downloadCurrentAsset,
  deleteCurrentAsset,
  restoreCurrentAsset,
  forceDeleteCurrentAsset,
  copyFieldValue,
  shareCurrentAsset,
  handlePrev,
  handleNext,
  handleClose,
  handleGenerateFromPrompt,
} = useMediaDetailPanel({ props, emit, tabScrollRef })

function getPreviewOriginEl() {
  return previewBoxRef.value?.getPreviewEl?.() || null
}
</script>

<template>
  <div class="media-detail-sidebar d-flex flex-column h-100">
    <!-- Phần đầu cố định: Header + Preview + Tabs (không cuộn) -->
    <div class="flex-shrink-0 px-5 pt-5">
      <div class="d-flex justify-space-between align-center mb-3">
        <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
          Xem trước
        </span>

        <div class="d-flex align-center">
          <IconBtn
            size="small"
            :disabled="!effectiveCanPrev"
            aria-label="Tệp trước"
            @click="handlePrev"
          >
            <VIcon icon="tabler-chevron-left" />
          </IconBtn>
          <IconBtn
            size="small"
            :disabled="!effectiveCanNext"
            aria-label="Tệp tiếp theo"
            @click="handleNext"
          >
            <VIcon icon="tabler-chevron-right" />
          </IconBtn>
          <IconBtn
            size="small"
            aria-label="Đóng chi tiết"
            @click="handleClose"
          >
            <VIcon icon="tabler-x" />
          </IconBtn>
        </div>
      </div>

      <template v-if="liveAsset">
        <MediaDetailPreviewBox
          ref="previewBoxRef"
          :asset="liveAsset"
          :preview-url="resolvedPreviewUrl"
          :alt-text="detailForm.altText || detailForm.title"
          :preview-failed="previewFailed"
          :can-zoom="canZoomPreview"
          @open-lightbox="lightboxDialogRef?.open()"
          @preload-fullscreen="lightboxDialogRef?.preload()"
          @preview-error="previewFailed = true"
        />

        <!-- Tabs: Thông tin / Prompt -->
        <VTabs
          v-model="previewTab"
          color="primary"
          density="comfortable"
          show-arrows
          class="border-b"
        >
          <VTab value="info">
            <VIcon
              icon="tabler-photo"
              size="16"
              class="me-2"
            />
            Thông tin
          </VTab>
          <VTab
            value="prompt"
            :disabled="!isAiGeneratedImage"
          >
            <VIcon
              icon="tabler-wand"
              size="16"
              class="me-2"
            />
            Prompt
          </VTab>
        </VTabs>
      </template>
    </div>

    <!-- Empty state khi danh sách chưa chọn hoặc rỗng -->
    <div
      v-if="!liveAsset"
      class="flex-grow-1 d-flex flex-column align-center justify-center text-center pa-6"
    >
      <VAvatar
        color="secondary"
        variant="tonal"
        size="56"
        class="mb-4"
      >
        <VIcon
          icon="tabler-photo-search"
          size="28"
        />
      </VAvatar>
      <div class="text-subtitle-1 font-weight-medium text-high-emphasis mb-1">
        Chưa chọn tệp tin
      </div>
      <p class="text-body-2 text-medium-emphasis">
        Chọn một tệp ở lưới bên cạnh để xem thông tin chi tiết và chỉnh sửa metadata.
      </p>
    </div>

    <!-- Chỉ vùng nội dung bên trong tab được phép cuộn -->
    <PerfectScrollbar
      v-else
      ref="tabScrollRef"
      :options="{ wheelPropagation: false, suppressScrollX: true }"
      class="media-detail-scroll pa-5"
    >
      <VWindow
        v-model="previewTab"
        :touch="false"
        class="disable-tab-transition"
      >
        <VWindowItem value="info">
          <MediaDetailInfoTab
            :asset="liveAsset"
            :trashed="effectiveTrashed"
            :detail-form="detailForm"
            :form-errors="formErrors"
            :folder-search="folderSearch"
            :folder-suggestions="folderSuggestions"
            :resolved-path-text="resolvedPathText"
            :dimensions-text="dimensionsText"
            :size-detail-text="sizeDetailText"
            :copied-key="copiedKey"
            :is-metadata-dirty="isMetadataDirty"
            :saving="saving"
            :downloading="downloading"
            :sharing="sharing"
            :deleting="deleting"
            :restoring="restoring"
            @update-field="updateDetailField"
            @add-tag="addTag"
            @remove-tag="removeTag"
            @save="saveMetadata"
            @download="downloadCurrentAsset"
            @share="shareCurrentAsset"
            @delete="deleteCurrentAsset"
            @restore="restoreCurrentAsset"
            @request-force-delete="isForceDeleteConfirmOpen = true"
            @copy="copyFieldValue"
            @tag-input-toggle="nextTick(syncTabScroll)"
          />
        </VWindowItem>

        <VWindowItem value="prompt">
          <MediaDetailPromptTab
            :prompt-form="promptForm"
            :copied-key="copiedKey"
            :trashed="effectiveTrashed"
            @copy-prompt="copyFieldValue('prompt', promptForm.prompt)"
            @generate-from-prompt="handleGenerateFromPrompt"
          />
        </VWindowItem>
      </VWindow>
    </PerfectScrollbar>

    <MediaConfirmDialog
      v-model="isForceDeleteConfirmOpen"
      title="Xóa vĩnh viễn tệp tin"
      :message="`Bạn chắc chắn muốn xóa vĩnh viễn &quot;${liveAsset?.title || 'tệp tin này'}&quot;? File vật lý và dữ liệu liên kết sẽ bị xóa hoàn toàn, không thể khôi phục.`"
      confirm-text="Xóa vĩnh viễn"
      :loading="deleting"
      @confirm="forceDeleteCurrentAsset"
    />

    <MediaLightboxDialog
      ref="lightboxDialogRef"
      :image-url="resolvedFullscreenUrl"
      :preview-url="resolvedPreviewUrl"
      :title="detailForm.title || liveAsset?.title || 'Xem trước ảnh'"
      :alt="detailForm.altText || detailForm.title || liveAsset?.title || ''"
      :dimensions-text="dimensionsText"
      :can-zoom="canZoomPreview"
      :get-origin-el="getPreviewOriginEl"
    />
  </div>
</template>

<style scoped lang="scss">
.media-detail-sidebar {
  min-block-size: 0;
  overflow: hidden;
}

.media-detail-scroll {
  position: relative;
  flex: 1 1 0;
  min-block-size: 0;
}

.media-detail-scroll.ps--active-y > :deep(.ps__rail-y) {
  opacity: 0.45;
}
</style>
