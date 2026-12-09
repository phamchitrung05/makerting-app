<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn media dùng chung theo chuẩn AppDialogLayout
  và bố cục 3 tab (Thư viện 3 cột | Tải lên | Tạo bằng AI).
  =====================================================================
  Ủy quyền state sang `useMediaPickerState.js` và phần 3 cột thư viện
  sang `MediaPickerLibraryPane.vue`.

  PROPS : modelValue, multiple, slotProp, allowedKinds, maxItems, channelGroupId, title.
  EMITS : update:modelValue(id|ids), select(assets[]), upload(assets[]).
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useMediaPickerState } from '../../composables/useMediaPickerState'
import MediaPickerLibraryPane from '../MediaPickerLibraryPane.vue'
import MediaUploadZone from '../MediaUploadZone.vue'
import AiGenerateImageDialog from './AiGenerateImageDialog.vue'

const props = defineProps({
  modelValue: { type: [Number, Array], default: null },
  multiple: { type: Boolean, default: false },
  slotProp: { type: String, default: '' },
  allowedKinds: { type: Array, default: () => [] },
  maxItems: { type: Number, default: null },
  channelGroupId: { type: [Number, String], default: null },
  title: { type: String, default: 'Chọn media' },
})

const emit = defineEmits(['update:modelValue', 'select', 'upload'])

const libraryPaneRef = ref(null)

const {
  store,
  dialog,
  activeTab,
  search,
  kindFilter,
  folderFilter,
  selected,
  inspectedAsset,
  expandedFolders,
  isRightSidebarOpen,
  isAiDialogOpen,
  aiInitialPrompt,
  aiInitialStyle,
  aiInitialAspectRatio,
  allowedKinds,
  allowsAiGeneration,
  folderTree,
  headerSubtitle,
  filteredItems,
  selectionSummaryText,
  canInspectPrev,
  canInspectNext,
  page,
  open,
  close,
  resetAfterLeave,
  selectFolder,
  toggleFolderExpand,
  toggle,
  stepInspectedAsset,
  onAssetUpdated,
  onAssetDeleted,
  openBlankAiDialog,
  onGenerateFromPrompt,
  confirm,
  onUploaded,
  onAiGenerated,
} = useMediaPickerState({
  props,
  emit,
  onSyncScrollbars: () => libraryPaneRef.value?.syncScrollbars?.(),
})

defineExpose({ open, close })
</script>

<template>
  <VDialog
    v-model="dialog"
    width="88vw"
    max-width="88vw"
    height="92dvh"
    max-height="92dvh"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :body-scroll="false"
      height="100%"
      close-label="Đóng hộp thoại chọn media"
      @close="close"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              size="40"
              rounded="lg"
            >
              <VIcon
                icon="tabler-photo"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle>{{ title }}</VCardTitle>
          <VCardSubtitle>{{ headerSubtitle }}</VCardSubtitle>
        </VCardItem>
      </template>

      <div class="media-picker-body">
        <VTabs
          v-model="activeTab"
          class="px-5 flex-shrink-0"
        >
          <VTab value="library">
            <VIcon
              icon="tabler-photo"
              class="me-2"
            />
            Thư viện
          </VTab>
          <VTab value="upload">
            <VIcon
              icon="tabler-upload"
              class="me-2"
            />
            Tải lên
          </VTab>
          <VTab
            v-if="allowsAiGeneration"
            value="ai"
          >
            <VIcon
              icon="tabler-wand"
              class="me-2"
            />
            Tạo bằng AI
          </VTab>
        </VTabs>

        <VDivider class="flex-shrink-0" />

        <VWindow
          v-model="activeTab"
          class="disable-tab-transition media-picker-window"
        >
          <!-- TAB 1: THƯ VIỆN (3 CỘT) -->
          <VWindowItem
            value="library"
            class="media-picker-window__item"
          >
            <MediaPickerLibraryPane
              ref="libraryPaneRef"
              v-model:search="search"
              v-model:kind-filter="kindFilter"
              v-model:page="page"
              v-model:is-right-sidebar-open="isRightSidebarOpen"
              :folder-tree="folderTree"
              :folder-filter="folderFilter"
              :expanded-folders="expandedFolders"
              :total-files="store.stats.totalFiles"
              :total-size-bytes="store.stats.totalSizeBytes"
              :allowed-kinds="allowedKinds"
              :loading="store.loading"
              :items="filteredItems"
              :selected-ids="selected"
              :inspected-asset="inspectedAsset"
              :can-inspect-prev="canInspectPrev"
              :can-inspect-next="canInspectNext"
              :items-per-page="store.pagination.itemsPerPage"
              :total-items="store.total"
              @select-folder="selectFolder"
              @toggle-folder-expand="toggleFolderExpand"
              @refresh="store.refresh()"
              @toggle-asset="toggle"
              @step-inspected="stepInspectedAsset"
              @asset-updated="onAssetUpdated"
              @asset-deleted="onAssetDeleted"
              @generate-from-prompt="onGenerateFromPrompt"
            />
          </VWindowItem>

          <!-- TAB 2: TẢI LÊN -->
          <VWindowItem
            value="upload"
            class="media-picker-window__item"
          >
            <PerfectScrollbar
              :options="{ wheelPropagation: false, suppressScrollX: true }"
              class="media-picker-scroll pa-5"
            >
              <MediaUploadZone
                :allowed-kinds="allowedKinds"
                :multiple="multiple"
                :folder="folderFilter || 'root'"
                :channel-group-id="channelGroupId"
                @uploaded="onUploaded"
              />
            </PerfectScrollbar>
          </VWindowItem>

          <!-- TAB 3: TẠO BẰNG AI -->
          <VWindowItem
            v-if="allowsAiGeneration"
            value="ai"
            class="media-picker-window__item"
          >
            <PerfectScrollbar
              :options="{ wheelPropagation: false, suppressScrollX: true }"
              class="media-picker-scroll pa-6"
            >
              <div class="d-flex flex-column align-center text-center py-8">
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="56"
                  class="mb-4"
                >
                  <VIcon
                    icon="tabler-wand"
                    size="28"
                  />
                </VAvatar>
                <div class="text-subtitle-1 font-weight-medium mb-2">
                  Tạo ảnh bằng AI
                </div>
                <p
                  class="text-body-2 text-medium-emphasis mb-2"
                  style="max-inline-size: 520px;"
                >
                  Mô tả ý tưởng hoặc đính kèm ảnh tham chiếu để AI gợi ý prompt và tạo nhiều phương án ảnh theo phong cách mong muốn.
                </p>
                <p class="text-caption text-medium-emphasis mb-6">
                  Thư mục lưu mặc định: <strong>{{ folderFilter || 'root' }}</strong> — ảnh sau khi lưu sẽ tự động được chọn vào danh sách.
                </p>
                <div class="d-flex justify-center flex-wrap gap-3">
                  <VBtn
                    variant="flat"
                    color="primary"
                    prepend-icon="tabler-wand"
                    @click="openBlankAiDialog"
                  >
                    Mở trình tạo ảnh AI
                  </VBtn>
                  <VBtn
                    variant="tonal"
                    color="secondary"
                    @click="activeTab = 'upload'"
                  >
                    Hoặc tải ảnh lên
                  </VBtn>
                </div>
              </div>
            </PerfectScrollbar>
          </VWindowItem>
        </VWindow>
      </div>

      <template #footer>
        <VCardActions class="justify-space-between">
          <div class="text-body-2 text-medium-emphasis">
            {{ selectionSummaryText }}
          </div>
          <div class="d-flex align-center gap-3">
            <VBtn
              variant="tonal"
              color="secondary"
              @click="close"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="primary"
              :disabled="selected.size === 0"
              @click="confirm"
            >
              Xác nhận chọn{{ selected.size > 0 ? ` (${selected.size})` : '' }}
            </VBtn>
          </div>
        </VCardActions>
      </template>
    </AppDialogLayout>

    <AiGenerateImageDialog
      v-model="isAiDialogOpen"
      :folder="folderFilter || 'root'"
      :initial-prompt="aiInitialPrompt"
      :initial-style="aiInitialStyle"
      :initial-aspect-ratio="aiInitialAspectRatio"
      @saved="onAiGenerated"
    />
  </VDialog>
</template>

<style scoped lang="scss">
.media-picker-body,
.media-picker-window,
.media-picker-window :deep(.v-window__container),
.media-picker-window__item {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.media-picker-scroll {
  position: relative;
  flex: 1 1 0%;
  min-block-size: 0;
  overflow: hidden;
}
</style>
