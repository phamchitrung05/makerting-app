<!--
  =====================================================================
  CHỨC NĂNG FILE: Component Editor dùng chung cho trang Tạo mới & Chỉnh sửa
  Writing Profile (Shell gọn 2 cột 5/7).
  =====================================================================

  Kết nối composable `useWritingProfileEditor` (đã tích hợp `useSlugField`
  của `Modules/Core`) với các khối UI chuyên biệt:
  - Cột trái (`lg="5"`): `WritingProfileMetaFields` + `WritingProfileSampleTabs`.
  - Cột phải (`lg="7"`): `WritingProfileResultCard`.
  - Hộp thoại xem System Prompt: `WritingPromptPreviewDialog`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Toàn bộ logic nghiệp vụ và polling ủy quyền cho `useWritingProfileEditor`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Prop `profileId` (`Number | null`) — `null` ở trang Tạo mới, ID ở trang Chỉnh sửa.
  - OUTPUT: Tạo mới hoặc cập nhật `WritingProfile` và điều hướng về danh sách.
  =====================================================================
-->
<script setup>
import { useWritingProfileEditor } from '../composables/useWritingProfileEditor'
import WritingProfileMetaFields from './WritingProfileMetaFields.vue'
import WritingProfileResultCard from './WritingProfileResultCard.vue'
import WritingProfileSampleTabs from './WritingProfileSampleTabs.vue'
import WritingPromptPreviewDialog from './dialogs/WritingPromptPreviewDialog.vue'
import '../styles/writingChips.css'

const props = defineProps({
  profileId: {
    type: Number,
    default: null,
  },
})

const {
  store,
  isEditMode,
  loadingRecord,
  loadError,
  promptDialog,
  inputSourceTab,
  extractingSource,
  selectedFileName,
  slugSuggesting,
  slugAvailable,
  slugTakenBy,
  analyzing,
  analyzeError,
  analyzeWarnings,
  form,
  pasteInputText,
  pasteLabel,
  urlRows,
  maxSamples,
  maxUrlRows,
  canAddUrlRow,
  contentTypeOptions,
  activeBlueprint,
  selectedContentTypeLabel,
  textModelOptions,
  sampleTemplate,
  pasteWordCount,
  totalQueuedWords,
  displayPromptText,
  isUsingStaticPrompt,
  statusMeta,
  canSave,
  updateFormField,
  handleNameBlur,
  handleSlugInput,
  handleSlugBlur,
  toggleSuggestedTaxonomy,
  addPasteSampleToQueue,
  addUrlRow,
  updateUrlRow,
  removeUrlRow,
  handleExtractUrl,
  downloadSampleTemplate,
  handleFileSelect,
  removeSample,
  runAgentWorkflow,
  copySystemPrompt,
  saveWritingProfile,
} = useWritingProfileEditor({
  profileId: () => props.profileId,
})
</script>

<template>
  <div>
    <!-- 1. Page Header chuẩn Vuexy (sạch không icon) -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-2 mb-1">
          <h4 class="text-h4 font-weight-medium mb-0">
            {{ isEditMode ? 'Chỉnh sửa Writing Profile' : 'AI Agent phân tích văn phong' }}
          </h4>
          <VChip
            v-if="isEditMode"
            size="small"
            :color="statusMeta.color"
            variant="tonal"
            class="flex-shrink-0 writing-wrap-chip"
          >
            {{ statusMeta.label }}
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          Tự động đồng bộ và phân tích DNA văn phong, xây dựng hồ sơ Writing Profile bằng hệ agent thông minh.
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :to="{ name: 'admin-writing-style-writing-profiles-list' }"
        >
          Danh sách
        </VBtn>

        <VBtn
          v-if="!loadError"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-eye"
          @click="promptDialog = true"
        >
          Xem Prompt
        </VBtn>

        <VBtn
          v-if="!loadError"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="!canSave || loadingRecord"
          @click="saveWritingProfile"
        >
          Lưu Writing Profile
        </VBtn>

        <VBtn
          v-if="!loadError"
          color="primary"
          prepend-icon="tabler-player-play"
          :loading="analyzing"
          :disabled="loadingRecord"
          @click="runAgentWorkflow"
        >
          Chạy Agent
        </VBtn>
      </div>
    </div>

    <VProgressLinear
      v-if="loadingRecord"
      indeterminate
      color="primary"
      class="mb-4"
    />

    <VAlert
      v-if="analyzeError"
      type="error"
      variant="tonal"
      class="mb-4"
    >
      {{ analyzeError }}
    </VAlert>

    <VCard
      v-if="loadError"
      class="mb-4"
    >
      <VCardText class="d-flex flex-column align-start gap-3">
        <VAlert
          type="error"
          variant="tonal"
          class="w-100 mb-0"
        >
          {{ loadError }}
        </VAlert>
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :to="{ name: 'admin-writing-style-writing-profiles-list' }"
        >
          Quay lại danh sách
        </VBtn>
      </VCardText>
    </VCard>

    <!-- 2. Bố cục 2 cột chính (5/12 Trái + 7/12 Phải) -->
    <VRow v-else>
      <!-- Cột trái: Thiết lập Agent phân tích -->
      <VCol
        cols="12"
        lg="5"
      >
        <VCard>
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="primary"
                variant="tonal"
                rounded
                size="38"
              >
                <VIcon
                  icon="tabler-wand"
                  size="20"
                />
              </VAvatar>
            </template>

            <VCardTitle class="text-subtitle-1 font-weight-medium">
              Thiết lập Agent phân tích
            </VCardTitle>
            <VCardSubtitle class="text-body-2">
              Nhập tên hồ sơ, loại nội dung và nạp 1–{{ maxSamples }} bài mẫu để trích xuất DNA.
            </VCardSubtitle>
          </VCardItem>

          <VCardText>
            <WritingProfileMetaFields
              :form="form"
              :content-type-options="contentTypeOptions"
              :text-model-options="textModelOptions"
              :slug-suggesting="slugSuggesting"
              :slug-available="slugAvailable"
              :slug-taken-by="slugTakenBy"
              @update-form="updateFormField"
              @name-blur="handleNameBlur"
              @slug-input="handleSlugInput"
              @slug-blur="handleSlugBlur"
              @toggle-suggested-taxonomy="toggleSuggestedTaxonomy"
            />

            <WritingProfileSampleTabs
              v-model:source-tab="inputSourceTab"
              v-model:paste-label="pasteLabel"
              v-model:paste-text="pasteInputText"
              :samples="form.samples"
              :url-rows="urlRows"
              :max-samples="maxSamples"
              :max-url-rows="maxUrlRows"
              :can-add-url-row="canAddUrlRow"
              :paste-word-count="pasteWordCount"
              :total-queued-words="totalQueuedWords"
              :extracting-source="extractingSource"
              :analyzing="analyzing"
              :selected-file-name="selectedFileName"
              :sample-template="sampleTemplate"
              @add-paste="addPasteSampleToQueue"
              @add-url-row="addUrlRow"
              @update-url-row="updateUrlRow"
              @remove-url-row="removeUrlRow"
              @extract-url="handleExtractUrl"
              @select-file="handleFileSelect"
              @download-template="downloadSampleTemplate"
              @remove-sample="removeSample"
              @run-agent="runAgentWorkflow"
            />
          </VCardText>
        </VCard>
      </VCol>

      <!-- Cột phải: Thông tin văn phong (Writing Profile) 9 tabs nối data thật -->
      <VCol
        cols="12"
        lg="7"
      >
        <WritingProfileResultCard
          v-model:overrides="form.overrides"
          :dna="form.dna"
          :metrics="form.metrics"
          :blueprint="activeBlueprint"
          :profile-name="form.name"
          :content-type-label="selectedContentTypeLabel"
          :warnings="analyzeWarnings"
          :analyzing="analyzing"
        />
      </VCol>
    </VRow>

    <!-- Dialog xem System Prompt DNA (chuẩn AppDialogLayout 3 vùng) -->
    <WritingPromptPreviewDialog
      v-model="promptDialog"
      :profile-name="form.name"
      :prompt-text="displayPromptText"
      :is-static="isUsingStaticPrompt"
      @copy="copySystemPrompt"
    />
  </div>
</template>
