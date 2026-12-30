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
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import VisualStyleFormContent from '../components/VisualStyleFormContent.vue'
import VisualStyleDiffPublishPanel from '../components/v2/VisualStyleDiffPublishPanel.vue'
import VisualStyleReferencesPanel from '../components/v2/VisualStyleReferencesPanel.vue'
import VisualStyleVersionsPanel from '../components/v2/VisualStyleVersionsPanel.vue'
import { useVisualStyleEditor } from '../composables/useVisualStyleEditor'
import { visualStyleV2Api } from '../services/visualStyleV2Api'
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
const editWorkspaceTab = shallowRef('profile')
const v2HasDraft = shallowRef(false)
const versionsRef = ref(null)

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
  dnaFieldsV2,
  designTypePresets,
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
    form.designType = record.design_type || 'print_label'
    form.fieldLocks = record.field_locks_json && typeof record.field_locks_json === 'object' ? { ...record.field_locks_json } : {}
    form.referenceMediaId = record.reference_media_id ? Number(record.reference_media_id) : null
    form.categoryIds = Array.isArray(record.categories) ? record.categories.map(c => Number(c.id)) : []
    form.newCategories = []
    form.tagIds = Array.isArray(record.tags) ? record.tags.map(t => Number(t.id)) : []
    form.newTags = []
    form.negativePrompt = record.negative_prompt || ''
    form.isActive = record.status === 'active'

    const sourceDna = record.draft_dna_json && typeof record.draft_dna_json === 'object'
      ? record.draft_dna_json
      : record.dna_json

    form.dna = hydrateDnaFromApi(sourceDna)

    referencePreviewUrl.value = record.reference_media?.conversions?.featured
      || record.reference_media?.url
      || record.reference_media?.thumb_url
      || ''

    originalStatus.value = record.status || 'draft'
    versionNumber.value = Number(record.active_version_number || record.version || 1)
    v2HasDraft.value = Boolean(record.draft_dna_json)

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

async function handleToggleLock(sectionKey) {
  const next = {
    ...(form.fieldLocks || {}),
    [sectionKey]: !form.fieldLocks?.[sectionKey],
  }

  updateFormField('fieldLocks', next)
  if (!styleId.value)
    return

  try {
    await visualStyleV2Api.updateLocksAndPreset(styleId.value, { field_locks_json: next })
    snackbar.info(next[sectionKey]
      ? `Đã khóa nhóm "${sectionKey}" (chống ghi đè khi tổng hợp lại).`
      : `Đã mở khóa nhóm "${sectionKey}".`)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

function onAggregated(res) {
  if (res?.draft_dna)
    form.dna = hydrateDnaFromApi(res.draft_dna)
  v2HasDraft.value = true
}

function onPublishedOrRolledBack() {
  v2HasDraft.value = false
  versionsRef.value?.loadVersions?.()
  if (styleId.value)
    loadRecord(styleId.value)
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
          Tinh chỉnh hồ sơ, 8 nhóm DNA, đa ảnh tham chiếu, tổng hợp Diff &amp; lịch sử phiên bản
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
          value="profile"
          prepend-icon="tabler-dna-2"
        >
          Hồ sơ &amp; 8 DNA
        </VTab>
        <VTab
          value="references"
          prepend-icon="tabler-photos"
        >
          Ảnh tham chiếu &amp; Crop
        </VTab>
        <VTab
          value="diff"
          prepend-icon="tabler-git-compare"
        >
          Tổng hợp Diff &amp; Duyệt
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
        <VTab
          value="versions"
          prepend-icon="tabler-history"
        >
          Lịch sử &amp; Rollback
        </VTab>
      </VTabs>

      <VisualStyleFormContent
        v-if="editWorkspaceTab === 'profile'"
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
        :dna-fields-v2="dnaFieldsV2"
        :design-type-presets="designTypePresets"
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
        @toggle-lock="handleToggleLock"
      />

      <VisualStyleReferencesPanel
        v-else-if="editWorkspaceTab === 'references' && styleId"
        :style-id="styleId"
        :design-type="form.designType"
      />

      <VisualStyleDiffPublishPanel
        v-else-if="editWorkspaceTab === 'diff' && styleId"
        :style-id="styleId"
        :has-draft="v2HasDraft"
        @aggregated="onAggregated"
        @published="onPublishedOrRolledBack"
      />

      <VisualStyleVersionsPanel
        v-else-if="editWorkspaceTab === 'versions' && styleId"
        ref="versionsRef"
        :style-id="styleId"
        @rolled-back="onPublishedOrRolledBack"
      />
    </template>
  </div>
</template>
