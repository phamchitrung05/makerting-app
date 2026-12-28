<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình tạo mới & giải mã DNA Visual Style.
  =====================================================================

  Tái sử dụng `useVisualStyleEditor` và `VisualStyleFormContent` chung với
  `VisualStyleEdit.vue`; chỉ giữ Page Header và luồng submit `POST /styles`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - handleSaveStyle(): validate qua `VisualStyleFormContent`, gửi `store.createStyle`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/visual-style/create`.
  - OUTPUT: Tạo bản ghi `VisualStyle` và quay về danh sách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onMounted, ref } from 'vue'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import VisualStyleFormContent from '../components/VisualStyleFormContent.vue'
import { useVisualStyleEditor } from '../composables/useVisualStyleEditor'

const formContentRef = ref(null)

const {
  store,
  snackbar,
  form,
  formErrors,
  flatValidationErrors,
  justSaved,
  slugSuggesting,
  slugAvailable,
  slugTakenBy,
  completedTaskRunId,
  analyzing,
  analyzeStatus,
  analyzeError,
  analysisMeta,
  dnaFields,
  dnaFieldsV2,
  designTypePresets,
  preserveSuggestions,
  forbiddenSuggestions,
  hasAnyCoreDna,
  compiledPromptPreview,
  previewCardItem,
  goBackToList,
  onReferenceMediaSelected,
  onSlugInput,
  onNameBlur,
  onSlugBlur,
  startVisionAnalyze,
  updateFormField,
  toggleSuggestedTaxonomy,
  validateAndPreparePayload,
} = useVisualStyleEditor({ mode: 'create' })

/**
 * CHỨC NĂNG: Validate form từ `VisualStyleFormContent` và gửi `POST /styles`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleSaveStyle() {
  const validation = await formContentRef.value?.validate()
  if (validation && !validation.valid) {
    formContentRef.value?.focusNameInput()

    return snackbar.warning('Vui lòng kiểm tra và điền các trường bắt buộc trước khi lưu.')
  }

  const prepared = await validateAndPreparePayload('lưu')
  if (!prepared)
    return

  const targetStatus = form.isActive
    ? 'active'
    : (analyzeStatus.value === 'analyzed' ? 'analyzed' : 'draft')

  const payload = {
    ...prepared.basePayload,
    analysis_task_run_id: completedTaskRunId.value || undefined,
    status: targetStatus,
  }

  try {
    const saved = await store.createStyle(payload)

    justSaved.value = true
    snackbar.success(`Đã lưu hồ sơ "${saved?.name || prepared.trimmedName}" thành công.`)
    goBackToList()
  } catch (err) {
    formErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể lưu hồ sơ Visual Style.')
  }
}

function handleToggleLock(sectionKey) {
  updateFormField('fieldLocks', {
    ...(form.fieldLocks || {}),
    [sectionKey]: !form.fieldLocks?.[sectionKey],
  })
}

onMounted(() => {
  store.fetchOptions().catch(() => null)
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Tạo Visual Style
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Giải mã DNA từ ảnh tham chiếu bằng Vision AI hoặc thiết lập thủ công 8 nhóm DNA (2D in ấn &amp; nhiếp ảnh)
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          @click="goBackToList"
        >
          Quay lại danh sách
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="analyzing"
          @click="handleSaveStyle"
        >
          Lưu hồ sơ
        </VBtn>
      </div>
    </div>

    <VisualStyleFormContent
      ref="formContentRef"
      mode="create"
      :form="form"
      :form-errors="formErrors"
      :flat-validation-errors="flatValidationErrors"
      :slug-suggesting="slugSuggesting"
      :slug-available="slugAvailable"
      :slug-taken-by="slugTakenBy"
      :analyzing="analyzing"
      :analyze-status="analyzeStatus"
      :analyze-error="analyzeError"
      :analysis-meta="analysisMeta"
      :dna-fields="dnaFields"
      :dna-fields-v2="dnaFieldsV2"
      :design-type-presets="designTypePresets"
      :preserve-suggestions="preserveSuggestions"
      :forbidden-suggestions="forbiddenSuggestions"
      :preview-card-item="previewCardItem"
      :compiled-prompt-preview="compiledPromptPreview"
      :has-any-core-dna="hasAnyCoreDna"
      :saving="store.saving"
      @submit="handleSaveStyle"
      @clear-errors="formErrors = {}"
      @update-form="updateFormField"
      @name-blur="onNameBlur"
      @slug-input="onSlugInput"
      @slug-blur="onSlugBlur"
      @toggle-suggested-taxonomy="toggleSuggestedTaxonomy"
      @reference-selected="onReferenceMediaSelected"
      @start-analyze="startVisionAnalyze"
      @toggle-lock="handleToggleLock"
    />
  </div>
</template>
