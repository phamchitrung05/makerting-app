<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại "Tạo ảnh từ văn bản" bằng AI (AppDialogLayout).
  =====================================================================
  Ủy quyền state & polling sang `useAiImageGenerator.js`, cột cấu hình
  trái sang `AiGenerateConfigColumn.vue` và cột kết quả phải sang
  `AiGenerateResultsColumn.vue`.

  INPUT : v-model (Boolean), props.folder, initialPrompt, initialStyle, initialAspectRatio.
  OUTPUT: emit('update:modelValue', bool), emit('saved', MediaAssetResource).
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useAiImageGenerator } from '../../composables/useAiImageGenerator'
import AiGenerateConfigColumn from '../AiGenerateConfigColumn.vue'
import AiGenerateResultsColumn from '../AiGenerateResultsColumn.vue'

const props = defineProps({
  folder: { type: String, default: 'root' },
  initialPrompt: { type: String, default: '' },
  initialStyle: { type: String, default: '' },
  initialAspectRatio: { type: String, default: '' },
})

const emit = defineEmits(['saved'])

const isOpen = defineModel({ type: Boolean, default: false })
const configColumnRef = ref(null)

const {
  aspectRatios,
  promptText,
  aiPromptText,
  promptError,
  referenceImage,
  referenceError,
  referenceImageMetaText,
  selectedRatio,
  selectedStyle,
  batchCount,
  selectedModel,
  modelSelectOptions,
  modelsLoading,
  modelsLoadError,
  hasNoAvailableModel,
  currentResolutionText,
  selectedModelTitle,
  resultViewMode,
  selectedResultId,
  selectedResult,
  isSuggestingPrompt,
  isGenerating,
  isSaving,
  isBusy,
  pendingSlotsCount,
  resultHeaderSubtitle,
  generatedResults,
  loadAiModels,
  setReferenceImage,
  clearReferenceImage,
  suggestPromptFromAi,
  onPromptUpdate,
  generateImages,
  saveToLibrary,
  downloadSelected,
  downloadItem,
  toggleLike,
  closeDialog,
  resetAfterLeave,
} = useAiImageGenerator({
  props,
  emit,
  isOpen,
  onFocusPrompt: () => configColumnRef.value?.focusPromptInput?.(),
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1320"
    height="min(960px, calc(100dvh - 36px))"
    max-height="calc(100dvh - 36px)"
    :persistent="isBusy"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :body-scroll="false"
      height="100%"
      close-label="Đóng hộp thoại tạo ảnh từ văn bản"
      :close-disabled="isBusy"
      @close="closeDialog"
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
          <VCardTitle>Tạo ảnh từ văn bản</VCardTitle>
          <VCardSubtitle>
            Biến ý tưởng, mô tả của bạn thành hình ảnh theo phong cách mong muốn.
          </VCardSubtitle>
        </VCardItem>
      </template>

      <VRow
        no-gutters
        class="ai-generate-body"
      >
        <AiGenerateConfigColumn
          ref="configColumnRef"
          v-model:prompt-text="promptText"
          v-model:selected-ratio="selectedRatio"
          v-model:selected-style="selectedStyle"
          v-model:selected-model="selectedModel"
          v-model:batch-count="batchCount"
          :ai-prompt-text="aiPromptText"
          :prompt-error="promptError"
          :reference-image="referenceImage"
          :reference-error="referenceError"
          :reference-image-meta-text="referenceImageMetaText"
          :aspect-ratios="aspectRatios"
          :model-select-options="modelSelectOptions"
          :models-loading="modelsLoading"
          :models-load-error="modelsLoadError"
          :has-no-available-model="hasNoAvailableModel"
          :is-suggesting-prompt="isSuggestingPrompt"
          :is-busy="isBusy"
          @update:ai-prompt-text="onPromptUpdate"
          @suggest-prompt="suggestPromptFromAi"
          @select-reference-file="setReferenceImage"
          @clear-reference="clearReferenceImage"
          @retry-models="loadAiModels({ force: true })"
        />

        <AiGenerateResultsColumn
          v-model:result-view-mode="resultViewMode"
          :result-header-subtitle="resultHeaderSubtitle"
          :generated-results="generatedResults"
          :selected-result-id="selectedResultId"
          :selected-result="selectedResult"
          :pending-slots-count="pendingSlotsCount"
          :ai-prompt-text="aiPromptText"
          :selected-model-title="selectedModelTitle"
          :current-resolution-text="currentResolutionText"
          :is-generating="isGenerating"
          :is-suggesting-prompt="isSuggestingPrompt"
          :is-saving="isSaving"
          :is-busy="isBusy"
          :has-no-available-model="hasNoAvailableModel"
          :models-loading="modelsLoading"
          @select-result="selectedResultId = $event"
          @generate="generateImages"
          @download-selected="downloadSelected"
          @download-item="downloadItem"
          @toggle-like="toggleLike"
        />
      </VRow>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="isBusy"
            @click="closeDialog"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="tonal"
            color="primary"
            prepend-icon="tabler-folder"
            :loading="isSaving"
            :disabled="isGenerating || !selectedResult || Boolean(selectedResult?.savedAssetId)"
            @click="saveToLibrary"
          >
            {{ selectedResult?.savedAssetId ? 'Đã lưu vào thư viện' : 'Lưu vào thư viện' }}
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-download"
            :disabled="isBusy || !selectedResult"
            @click="downloadSelected"
          >
            Tải về ảnh đã chọn
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped lang="scss">
.ai-generate-body {
  align-content: flex-start;
  block-size: 100%;
  min-block-size: 0;
  overflow-y: auto;
  overscroll-behavior: contain;

  @media (min-width: 960px) {
    flex-wrap: nowrap;
    overflow: hidden;
  }
}
</style>
