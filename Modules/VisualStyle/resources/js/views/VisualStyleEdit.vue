<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình chỉnh sửa hồ sơ Visual Style theo `route.params.id`.
  =====================================================================

  Tái sử dụng `useVisualStyleEditor` và `VisualStyleFormContent`; chỉ giữ
  Page Header, skeleton/error nạp bản ghi, `loadRecord(id)` và `handleUpdateStyle()`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadRecord(id)     : gọi `store.fetchStyle(id)`, đổ vào form, nối tiếp polling nếu đang analyzing.
  - handleUpdateStyle(): validate và gửi `PUT /styles/:id`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` (`/admin/visual-style/edit/:id`).
  - OUTPUT: Cập nhật bản ghi `VisualStyle` và quay về danh sách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import VisualStyleFormContent from '../components/VisualStyleFormContent.vue'
import VisualStyleV2WorkspacePanel from '../components/v2/VisualStyleV2WorkspacePanel.vue'
import { useVisualStyleEditor } from '../composables/useVisualStyleEditor'
import { hasCoreDnaValues, hydrateDnaFromApi } from '../utils/visualDna'

const route = useRoute()
const formContentRef = ref(null)

const styleId = computed(() => {
  const raw = route.params.id

  return raw && /^\d+$/.test(String(raw)) ? Number(raw) : null
})

const loadingRecord = ref(true)
const loadError = ref('')
const initialSnapshot = ref('')
const originalStatus = ref('draft')
const versionNumber = ref(1)
const shotsCount = ref(0)
const aspectRatios = ref([])
const editWorkspaceTab = ref('legacy')
const v2DesignType = ref('product_photo')
const v2FieldLocks = ref({})
const v2HasDraft = ref(false)
const v2InitialDna = ref({})
const v2ReloadKey = ref(0)

let loadController = null

const editor = useVisualStyleEditor({
  mode: 'edit',
  styleId,
  originalStatus,
  versionNumber,
  shotsCount,
  aspectRatios,
  hasUnsavedResolver: () => {
    if (editor.justSaved.value || loadingRecord.value || loadError.value || !initialSnapshot.value)
      return false

    return editor.buildFormSnapshot() !== initialSnapshot.value
  },
})

const {
  store,
  snackbar,
  form,
  formErrors,
  flatValidationErrors,
  justSaved,
  hydratingRecord,
  slugSuggesting,
  slugAvailable,
  slugTakenBy,
  hasNewAnalysis,
  analyzing,
  analyzeStatus,
  analyzeError,
  analysisMeta,
  referencePreviewUrl,
  dnaFields,
  preserveSuggestions,
  forbiddenSuggestions,
  hasAnyCoreDna,
  compiledPromptPreview,
  previewCardItem,
  buildFormSnapshot,
  syncInitialSlug,
  goBackToList,
  stopPolling,
  onReferenceMediaSelected,
  onSlugInput,
  onNameBlur,
  onSlugBlur,
  startPollingRun,
  startVisionAnalyze,
  updateFormField,
  toggleSuggestedTaxonomy,
  validateAndPreparePayload,
} = editor

/**
 * CHỨC NĂNG: Nạp hồ sơ Visual Style cần chỉnh sửa từ API và đổ vào form.
 * INPUT: id (number). OUTPUT: Promise<void>.
 */
async function loadRecord(id) {
  if (!id) {
    loadingRecord.value = false
    loadError.value = 'Mã hồ sơ Visual Style không hợp lệ.'

    return
  }

  if (loadController)
    loadController.abort()
  loadController = new AbortController()

  stopPolling()
  loadingRecord.value = true
  loadError.value = ''
  formErrors.value = {}
  justSaved.value = false

  try {
    const record = await store.fetchStyle(id, { signal: loadController.signal })
    if (!record)
      throw new Error('Không tìm thấy hồ sơ Visual Style.')

    hydratingRecord.value = true

    form.name = record.name || ''
    form.slug = record.slug || ''
    form.description = record.description || ''
    form.referenceMediaId = record.reference_media_id ? Number(record.reference_media_id) : null
    form.categoryIds = Array.isArray(record.categories) ? record.categories.map(c => Number(c.id)) : []
    form.newCategories = []
    form.tagIds = Array.isArray(record.tags) ? record.tags.map(t => Number(t.id)) : []
    form.newTags = []
    form.negativePrompt = record.negative_prompt || ''
    form.isActive = record.status === 'active'
    form.dna = hydrateDnaFromApi(record.dna_json)

    referencePreviewUrl.value = record.reference_media?.conversions?.featured
      || record.reference_media?.url
      || record.reference_media?.thumb_url
      || ''

    originalStatus.value = record.status || 'draft'
    versionNumber.value = Number(record.active_version_number || record.version || 1)
    v2DesignType.value = record.design_type || 'product_photo'
    v2FieldLocks.value = record.field_locks_json && typeof record.field_locks_json === 'object' ? record.field_locks_json : {}
    v2HasDraft.value = Boolean(record.draft_dna_json)
    v2InitialDna.value = record.draft_dna_json && typeof record.draft_dna_json === 'object'
      ? record.draft_dna_json
      : (record.dna_json && typeof record.dna_json === 'object' ? record.dna_json : {})
    v2ReloadKey.value += 1

    const shots = Array.isArray(record.shots) ? record.shots : []

    shotsCount.value = shots.length
    aspectRatios.value = Array.from(new Set(shots.map(s => s.suggested_aspect_ratio).filter(Boolean)))

    syncInitialSlug({ slugValue: form.slug, sourceValue: form.name })

    hasNewAnalysis.value = false
    analysisMeta.value = record.analysis_meta_json || null

    const activeTaskRunId = record.analysis_meta_json?.active_task_run_id

    if (record.status === 'analyzing' && activeTaskRunId) {
      analyzing.value = true
      analyzeStatus.value = 'analyzing'
      analyzeError.value = ''
      startPollingRun(String(activeTaskRunId))
    } else if (record.status === 'failed') {
      analyzing.value = false
      analyzeStatus.value = 'failed'
      analyzeError.value = record.analysis_meta_json?.last_error || 'Lần giải mã DNA gần nhất đã thất bại.'
    } else if (record.analyzed_at || (record.analysis_meta_json && hasCoreDnaValues(record.dna_json))) {
      analyzing.value = false
      analyzeStatus.value = 'analyzed'
      analyzeError.value = ''
    } else {
      analyzing.value = false
      analyzeStatus.value = ''
      analyzeError.value = ''
    }

    await nextTick()
    initialSnapshot.value = buildFormSnapshot()
    hydratingRecord.value = false
  } catch (err) {
    hydratingRecord.value = false
    if (err?.name === 'AbortError')
      return

    loadError.value = firstErrorMessage(err) || 'Không thể tải thông tin hồ sơ Visual Style.'
  } finally {
    loadingRecord.value = false
  }
}

/**
 * CHỨC NĂNG: Validate form và gửi API cập nhật Visual Style (`PUT /styles/:id`).
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleUpdateStyle() {
  if (!styleId.value)
    return

  const validation = await formContentRef.value?.validate()
  if (validation && !validation.valid) {
    formContentRef.value?.focusNameInput()

    return snackbar.warning('Vui lòng kiểm tra và điền các trường bắt buộc trước khi cập nhật.')
  }

  const prepared = await validateAndPreparePayload('cập nhật')
  if (!prepared)
    return

  let targetStatus = 'draft'
  if (form.isActive)
    targetStatus = 'active'
  else if (hasNewAnalysis.value)
    targetStatus = 'analyzed'
  else if (originalStatus.value === 'archived')
    targetStatus = 'archived'
  else if (originalStatus.value === 'analyzed' || originalStatus.value === 'active')
    targetStatus = hasAnyCoreDna.value ? 'analyzed' : 'draft'

  const payload = {
    ...prepared.basePayload,
    status: targetStatus,
  }

  try {
    const updated = await store.updateStyle(styleId.value, payload)

    justSaved.value = true
    snackbar.success(`Đã cập nhật hồ sơ "${updated?.name || prepared.trimmedName}" (v${updated?.version || versionNumber.value + 1}).`)
    goBackToList()
  } catch (err) {
    formErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể cập nhật hồ sơ Visual Style.')
  }
}

watch(styleId, (nextId, prevId) => {
  if (nextId && nextId !== prevId)
    loadRecord(nextId)
})

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions().catch(() => null),
    loadRecord(styleId.value),
  ])
})

onBeforeUnmount(() => {
  if (loadController)
    loadController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-3 mb-1">
          <h4 class="text-h4 font-weight-medium">
            Chỉnh sửa Visual Style
          </h4>
          <VChip
            v-if="!loadingRecord && !loadError"
            size="small"
            color="primary"
            variant="tonal"
          >
            v{{ versionNumber }}
          </VChip>
          <VChip
            v-if="!loadingRecord && !loadError && originalStatus === 'archived'"
            size="small"
            color="secondary"
            variant="tonal"
          >
            Đang lưu trữ
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          Tinh chỉnh thông tin, ảnh tham chiếu hoặc 5 phân vùng DNA thị giác của hồ sơ hiện hành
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
          v-if="!loadError"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="loadingRecord || analyzing"
          @click="handleUpdateStyle"
        >
          Cập nhật hồ sơ
        </VBtn>
      </div>
    </div>

    <!-- Skeleton Loading -->
    <VRow v-if="loadingRecord">
      <VCol
        cols="12"
        lg="8"
      >
        <VCard class="mb-6">
          <VSkeletonLoader type="heading, paragraph, paragraph" />
        </VCard>
        <VCard class="mb-6">
          <VSkeletonLoader type="image, article" />
        </VCard>
        <VCard>
          <VSkeletonLoader type="article, article" />
        </VCard>
      </VCol>
      <VCol
        cols="12"
        lg="4"
      >
        <VCard>
          <VSkeletonLoader type="image, article" />
        </VCard>
      </VCol>
    </VRow>

    <!-- Lỗi nạp bản ghi -->
    <VAlert
      v-else-if="loadError"
      type="error"
      variant="tonal"
      class="mb-6"
    >
      <div class="d-flex flex-wrap justify-space-between align-center gap-3">
        <span>{{ loadError }}</span>
        <VBtn
          size="small"
          color="error"
          variant="tonal"
          @click="goBackToList"
        >
          Quay lại danh sách
        </VBtn>
      </div>
    </VAlert>

    <template v-else>
      <VTabs
        v-model="editWorkspaceTab"
        class="mb-5"
      >
        <VTab
          value="legacy"
          prepend-icon="tabler-forms"
        >
          Hồ sơ &amp; 5 DNA gốc
        </VTab>
        <VTab
          value="v2"
          prepend-icon="tabler-dna-2"
        >
          Studio V2 (8 DNA · Đa ảnh · Rollback)
          <VChip
            v-if="v2HasDraft"
            size="x-small"
            color="warning"
            variant="flat"
            class="ms-2"
          >
            Có nháp
          </VChip>
        </VTab>
      </VTabs>

      <VisualStyleV2WorkspacePanel
        v-if="editWorkspaceTab === 'v2' && styleId"
        :key="v2ReloadKey"
        :style-id="styleId"
        :initial-dna="v2InitialDna"
        :initial-design-type="v2DesignType"
        :initial-field-locks="v2FieldLocks"
        :has-draft="v2HasDraft"
        :dna-fields-v2="store.options?.dna_fields_v2 || {}"
        :design-type-presets="store.options?.design_type_presets || {}"
        @style-reloaded="loadRecord(styleId)"
      />

      <VisualStyleFormContent
        v-else
        ref="formContentRef"
        mode="edit"
        :form="form"
        :form-errors="formErrors"
        :flat-validation-errors="flatValidationErrors"
        :style-id="styleId"
        :original-status="originalStatus"
        :slug-suggesting="slugSuggesting"
        :slug-available="slugAvailable"
        :slug-taken-by="slugTakenBy"
        :analyzing="analyzing"
        :analyze-status="analyzeStatus"
        :analyze-error="analyzeError"
        :analysis-meta="analysisMeta"
        :has-new-analysis="hasNewAnalysis"
        :dna-fields="dnaFields"
        :preserve-suggestions="preserveSuggestions"
        :forbidden-suggestions="forbiddenSuggestions"
        :preview-card-item="previewCardItem"
        :compiled-prompt-preview="compiledPromptPreview"
        :has-any-core-dna="hasAnyCoreDna"
        :saving="store.saving"
        @submit="handleUpdateStyle"
        @clear-errors="formErrors = {}"
        @update-form="updateFormField"
        @name-blur="onNameBlur"
        @slug-input="onSlugInput"
        @slug-blur="onSlugBlur"
        @toggle-suggested-taxonomy="toggleSuggestedTaxonomy"
        @reference-selected="onReferenceMediaSelected"
        @start-analyze="startVisionAnalyze"
      />
    </template>
  </div>
</template>
