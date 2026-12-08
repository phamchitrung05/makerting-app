<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết hồ sơ Writing Profile & Phòng thử DNA.
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout` và đồng bộ
  bố cục 2 cột tỷ lệ 3 / 9 giống `VisualStyleDetailDialog.vue`:
  - Rộng `max-width="1440"`, `width="95vw"`, Header cố định + nút đóng nổi,
    Body cuộn duy nhất, Footer cố định.
  - Cột trái (`lg="3"`): Hiển thị gọn 7 trục DNA văn phong đọc từ `dna_json`
    + `overrides_json` theo Blueprint Backend.
  - Cột phải (`lg="9"`): Chỉ gồm 2 Tab:
    + Tab 1 (`info` - Tổng quan): Mô tả, danh mục/thẻ, thông số định lượng PHP,
      quy tắc giữ giọng/chống rò rỉ/neo giọng, bài mẫu nguồn & System Prompt biên dịch.
    + Tab 2 (`lab` - Phòng thử DNA): Chia 2 cột Brief (`md="5"`) & Kết quả (`md="7"`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `profileItem` (Object).
  - OUTPUT: Emit `update:modelValue`, `edit(profile)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { useWritingStyleStore } from '../stores/writingStyle'
import {
  contentTypeLabel,
  formatFieldDisplay,
  formatMetricsCards,
  profileStatusMeta,
  readExtraFieldValue,
  readSectionFieldValue,
  writingConfidenceToPercent,
} from '../utils/writingDna'

const props = defineProps({
  profileItem: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['edit'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useWritingStyleStore()
const taskCenterStore = useTaskCenterStore()

const activeTab = ref('info') // 'info' | 'lab'
const loadingDetail = ref(false)
const detailedProfile = ref(null)

const WRITING_EMBLEM_BY_TYPE = {
  article: { icon: 'tabler-feather', color: 'primary' },
  social_post: { icon: 'tabler-ballpen', color: 'info' },
  video_script: { icon: 'tabler-writing', color: 'warning' },
  sales_consultation: { icon: 'tabler-message-chatbot', color: 'success' },
}

const expandedDnaSections = reactive({})
const expandedOverviewSections = reactive({
  overview: false,
  guardrails: false,
  samples: false,
  channels: false,
  prompt: false,
})

const labForm = reactive({
  topic: '',
  platform: 'social_post',
  providedFactsText: '',
  cta: '',
  length: 'medium',
  instructions: '',
  aiModelId: null,
})

const labSubmitting = ref(false)
const pendingLabRuns = ref([])
const labError = ref('')
const labWarnings = ref([])
const labResult = ref(null)
const labHistoryByProfile = reactive({})

const pollTimersByTask = new Map()
const pollControllersByTask = new Map()

const LENGTH_OPTIONS = [
  { title: 'Ngắn gọn (~80–150 từ)', value: 'short' },
  { title: 'Trung bình (~120–260 từ)', value: 'medium' },
  { title: 'Chuyên sâu (~350–650 từ)', value: 'long' },
]

const TOPIC_PRESETS = [
  'Giới thiệu sản phẩm mới ra mắt cuối tuần với trải nghiệm thực tế',
  'Chia sẻ 3 kinh nghiệm giúp khách hàng tránh sai lầm thường gặp',
  'Kể một câu chuyện hậu trường ngắn trong ngày làm việc và bài học rút ra',
]

const FALLBACK_SECTIONS = {
  persona_stance: { label: '1. Vai vế & Quan hệ độc giả' },
  tone_emotion: { label: '2. Phổ Giọng điệu & Cảm xúc' },
  syntax_cadence: { label: '3. Nhịp điệu & Cú pháp' },
  lexicon_mechanics: { label: '4. Hệ Từ vựng, Dấu ấn & Dấu câu' },
  rhetoric_reasoning: { label: '5. Tư duy Lập luận & Dẫn chứng' },
  discourse_structure: { label: '6. Kiến trúc Văn bản & Trình bày' },
  guardrails_anchors: { label: '7. Ranh giới, Chống rò rỉ & Neo giọng' },
}

const currentProfile = computed(() => detailedProfile.value || props.profileItem || null)

const writingStyleEmblem = computed(() => {
  const type = String(currentProfile.value?.content_type || '')

  return WRITING_EMBLEM_BY_TYPE[type] || { icon: 'tabler-feather', color: 'primary' }
})

const statusMeta = computed(() => profileStatusMeta(currentProfile.value?.status))

const blueprint = computed(() => {
  const ct = currentProfile.value?.content_type

  return (ct && store.options?.blueprints_by_content_type?.[ct]) || store.options?.dna_blueprint || null
})

const contentTypes = computed(() => (Array.isArray(store.options?.content_types) ? store.options.content_types : []))

const dnaData = computed(() => currentProfile.value?.dna_json || null)

const overridesData = computed(() => currentProfile.value?.overrides_json || null)

const hasRealDna = computed(() => Boolean(dnaData.value && typeof dnaData.value === 'object' && Object.keys(dnaData.value).length > 0))

const isUsable = computed(() => {
  const validStatus = ['analyzed', 'active'].includes(String(currentProfile.value?.status || ''))

  return validStatus && currentProfile.value?.is_active !== false
})

const platformOptions = computed(() => {
  if (contentTypes.value.length)
    return contentTypes.value.map(item => ({ title: item.label, value: item.value }))

  return [
    { title: 'Bài viết', value: 'article' },
    { title: 'Status mạng xã hội', value: 'social_post' },
    { title: 'Kịch bản video', value: 'video_script' },
    { title: 'Văn phong tư vấn bán hàng', value: 'sales_consultation' },
  ]
})

const textModelOptions = computed(() => {
  const models = Array.isArray(store.options?.text_models) ? store.options.text_models : []

  return models.map(m => {
    const suffix = [
      m.provider_name || m.provider_key,
      m.is_default ? 'Mặc định' : null,
      m.supports_tool_calling === false ? 'Thiếu tool_calling' : null,
    ].filter(Boolean).join(' • ')

    return {
      title: suffix ? `${m.name || m.remote_model_id} (${suffix})` : (m.name || m.remote_model_id),
      value: m.id,
      supportsToolCalling: m.supports_tool_calling !== false,
    }
  })
})

const selectedModelSupportsTool = computed(() => {
  if (!labForm.aiModelId)
    return true

  const found = textModelOptions.value.find(item => item.value === labForm.aiModelId)

  return found ? found.supportsToolCalling : true
})

const samplesList = computed(() => (Array.isArray(currentProfile.value?.samples) ? currentProfile.value.samples : []))

const metricsCards = computed(() => formatMetricsCards(currentProfile.value?.metrics_json))

const confidencePct = computed(() => writingConfidenceToPercent(dnaData.value?.confidence))

const formattedUpdatedAt = computed(() => {
  const raw = currentProfile.value?.updated_at
  if (!raw)
    return 'Vừa cập nhật'

  const d = new Date(raw)
  if (Number.isNaN(d.getTime()))
    return String(raw)

  return d.toLocaleString('vi-VN', {
    hour: '2-digit',
    minute: '2-digit',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
  })
})

const analysisModelLabel = computed(() => {
  const meta = currentProfile.value?.analysis_meta_json

  return meta?.model || ''
})

// Cột trái: tóm tắt gọn 7 trục DNA văn phong từ dna_json + overrides_json
const dnaSidebarItems = computed(() => {
  const sections = blueprint.value?.sections && typeof blueprint.value.sections === 'object'
    ? blueprint.value.sections
    : FALLBACK_SECTIONS

  return Object.entries(sections).map(([sectionKey, sec], idx) => {
    const fields = sec?.fields && typeof sec.fields === 'object' ? sec.fields : {}
    const entries = []

    if (hasRealDna.value) {
      if (Object.keys(fields).length) {
        for (const [fieldKey, spec] of Object.entries(fields)) {
          if (spec?.enabled === false)
            continue

          const rawObj = dnaData.value?.[sectionKey]?.[fieldKey]
          const hasOverride = overridesData.value?.[sectionKey]?.[fieldKey] !== undefined

          if (!hasOverride && spec?.supports_state && rawObj?.state === 'unknown')
            continue

          const val = readSectionFieldValue(dnaData.value, sectionKey, fieldKey, spec, overridesData.value)
          const isEmpty = val === null || val === undefined || val === '' || (Array.isArray(val) && val.length === 0)
          if (isEmpty && spec?.type !== 'bipolar_scale')
            continue

          entries.push({
            key: fieldKey,
            label: spec?.label || fieldKey,
            text: formatFieldDisplay(spec, val),
          })

          if (entries.length >= 4)
            break
        }
      } else {
        const rawSec = dnaData.value?.[sectionKey]
        if (rawSec && typeof rawSec === 'object') {
          for (const [fieldKey, rawField] of Object.entries(rawSec)) {
            const val = rawField && typeof rawField === 'object' && 'value' in rawField ? rawField.value : rawField
            if (val === null || val === undefined || val === '' || (Array.isArray(val) && !val.length))
              continue

            entries.push({
              key: fieldKey,
              label: fieldKey,
              text: Array.isArray(val) ? val.join(', ') : String(val),
            })

            if (entries.length >= 3)
              break
          }
        }
      }
    }

    return {
      key: sectionKey,
      title: sec?.label || `${idx + 1}. ${sectionKey}`,
      entries,
    }
  })
})

const styleSummaryText = computed(() => {
  if (currentProfile.value?.description)
    return currentProfile.value.description

  const extraSpec = blueprint.value?.extra_fields?.style_summary || {}
  const fromDna = readExtraFieldValue(dnaData.value, 'style_summary', extraSpec, overridesData.value)

  return fromDna || 'Chưa có mô tả cho hồ sơ này.'
})

const mustKeepList = computed(() => {
  const spec = blueprint.value?.sections?.guardrails_anchors?.fields?.must_keep || { type: 'tags' }
  const val = readSectionFieldValue(dnaData.value, 'guardrails_anchors', 'must_keep', spec, overridesData.value)

  return Array.isArray(val) ? val : []
})

const antiPatternsList = computed(() => {
  const spec = blueprint.value?.sections?.guardrails_anchors?.fields?.anti_patterns || { type: 'tags' }
  const val = readSectionFieldValue(dnaData.value, 'guardrails_anchors', 'anti_patterns', spec, overridesData.value)

  return Array.isArray(val) ? val : []
})

const sourceSpecificItems = computed(() => {
  const spec = blueprint.value?.sections?.guardrails_anchors?.fields?.source_specific_items || { type: 'tags' }
  const val = readSectionFieldValue(dnaData.value, 'guardrails_anchors', 'source_specific_items', spec, overridesData.value)

  return Array.isArray(val) ? val : []
})

const styleAnchorsList = computed(() => {
  const spec = blueprint.value?.sections?.guardrails_anchors?.fields?.style_anchors || { type: 'object_list' }
  const val = readSectionFieldValue(dnaData.value, 'guardrails_anchors', 'style_anchors', spec, overridesData.value)

  return Array.isArray(val) ? val.filter(item => item?.excerpt) : []
})

const bodyProgressionText = computed(() => {
  const spec = blueprint.value?.sections?.discourse_structure?.fields?.body_progression || { type: 'textarea', supports_state: true }
  const val = readSectionFieldValue(dnaData.value, 'discourse_structure', 'body_progression', spec, overridesData.value)

  return typeof val === 'string' ? val.trim() : ''
})

const channelAdaptations = computed(() => {
  const spec = blueprint.value?.extra_fields?.channel_adaptations || {}
  const val = readExtraFieldValue(dnaData.value, 'channel_adaptations', spec, overridesData.value)

  return Array.isArray(val) ? val : []
})

const currentHistory = computed(() => {
  const id = currentProfile.value?.id
  if (!id || !Array.isArray(labHistoryByProfile[id]))
    return []

  return labHistoryByProfile[id]
})

const hasPendingLabRuns = computed(() => pendingLabRuns.value.length > 0)

const latestPendingStatus = computed(() => pendingLabRuns.value[0]?.status || 'queued')

const canRunLab = computed(() => Boolean(isUsable.value && !labSubmitting.value && labForm.topic.trim().length >= 3))

const labBriefPreview = computed(() => {
  if (!currentProfile.value)
    return ''

  const lines = [
    `Áp dụng Writing Profile #${currentProfile.value.id} (${currentProfile.value.name})`,
    labForm.topic.trim() ? `Chủ đề: ${labForm.topic.trim()}` : '',
    labForm.platform ? `Kênh / Định dạng: ${contentTypeLabel(labForm.platform, contentTypes.value)}` : '',
    labForm.length ? `Độ dài: ${LENGTH_OPTIONS.find(o => o.value === labForm.length)?.title || labForm.length}` : '',
    labForm.cta.trim() ? `CTA: ${labForm.cta.trim()}` : '',
    labForm.providedFactsText.trim() ? `Dữ kiện cung cấp:\n${labForm.providedFactsText.trim()}` : '',
    labForm.instructions.trim() ? `Chỉ dẫn thêm: ${labForm.instructions.trim()}` : '',
  ].filter(Boolean)

  return lines.join('\n')
})

const allDnaExpanded = computed(() => {
  const keys = dnaSidebarItems.value.map(item => item.key)

  return keys.length > 0 && keys.every(key => Boolean(expandedDnaSections[key]))
})

const overviewSectionKeys = computed(() => {
  const keys = ['overview', 'guardrails', 'samples']
  if (channelAdaptations.value.length)
    keys.push('channels')
  if (currentProfile.value?.compiled_system_prompt)
    keys.push('prompt')

  return keys
})

const allOverviewExpanded = computed(() => {
  const keys = overviewSectionKeys.value

  return keys.length > 0 && keys.every(key => Boolean(expandedOverviewSections[key]))
})

function toggleDnaSection(key) {
  expandedDnaSections[key] = !expandedDnaSections[key]
}

function toggleAllDnaSections() {
  const next = !allDnaExpanded.value
  for (const item of dnaSidebarItems.value)
    expandedDnaSections[item.key] = next
}

function toggleOverviewSection(key) {
  expandedOverviewSections[key] = !expandedOverviewSections[key]
}

function toggleAllOverviewSections() {
  const next = !allOverviewExpanded.value
  for (const key of overviewSectionKeys.value)
    expandedOverviewSections[key] = next
}

function resetCollapseState() {
  for (const key of Object.keys(expandedDnaSections))
    delete expandedDnaSections[key]

  for (const key of Object.keys(expandedOverviewSections))
    expandedOverviewSections[key] = false
}

function stopTaskPolling(taskRunId) {
  const timer = pollTimersByTask.get(taskRunId)
  if (timer) {
    clearTimeout(timer)
    pollTimersByTask.delete(taskRunId)
  }

  const controller = pollControllersByTask.get(taskRunId)
  if (controller) {
    controller.abort()
    pollControllersByTask.delete(taskRunId)
  }
}

function removePendingRun(taskRunId) {
  stopTaskPolling(taskRunId)
  pendingLabRuns.value = pendingLabRuns.value.filter(item => item.task_run_id !== taskRunId)
}

function stopAllLabPolling() {
  for (const timer of pollTimersByTask.values())
    clearTimeout(timer)
  pollTimersByTask.clear()

  for (const controller of pollControllersByTask.values())
    controller.abort()
  pollControllersByTask.clear()

  pendingLabRuns.value = []
}

function resetLabForm() {
  labForm.topic = ''
  labForm.platform = currentProfile.value?.content_type || 'social_post'
  labForm.providedFactsText = ''
  labForm.cta = ''
  labForm.length = 'medium'
  labForm.instructions = ''
  labForm.aiModelId = store.options?.default_text_model_id ?? null
}

function initLabDefaults() {
  resetLabForm()
  const id = currentProfile.value?.id
  const history = id ? labHistoryByProfile[id] : null

  labResult.value = Array.isArray(history) && history.length ? history[0] : null
  labError.value = ''
  labWarnings.value = []
}

async function loadFullProfile(id) {
  if (!id)
    return

  loadingDetail.value = true
  try {
    const data = await store.fetchProfile(id)
    if (currentProfile.value?.id === id || props.profileItem?.id === id)
      detailedProfile.value = data
  } catch {
    // Giữ nguyên dữ liệu tóm tắt từ list nếu fetch chi tiết lỗi tạm thời.
  } finally {
    loadingDetail.value = false
  }
}

watch(isOpen, open => {
  if (open) {
    if (!store.options)
      store.fetchOptions().catch(() => {})
    if (props.profileItem?.id)
      loadFullProfile(props.profileItem.id)
  }
})

watch(() => props.profileItem?.id, newId => {
  stopAllLabPolling()
  detailedProfile.value = null
  labSubmitting.value = false
  activeTab.value = 'info'
  resetCollapseState()
  initLabDefaults()
  if (isOpen.value && newId)
    loadFullProfile(newId)
}, { immediate: true })

watch(() => store.options?.default_text_model_id, defaultId => {
  if (labForm.aiModelId === null && defaultId)
    labForm.aiModelId = defaultId
})

onUnmounted(() => {
  stopAllLabPolling()
})

function requestClose() {
  isOpen.value = false
}

function resetAfterLeave() {
  stopAllLabPolling()
  labSubmitting.value = false
  activeTab.value = 'info'
  resetCollapseState()
  labError.value = ''
  labWarnings.value = []
}

function resolveApiErrorMessage(err, fallback = 'Không thể thực hiện yêu cầu.') {
  const data = err?.data || err?.response?._data || {}
  if (data?.errors && typeof data.errors === 'object') {
    const first = Object.values(data.errors).flat().find(Boolean)
    if (first)
      return String(first)
  }

  return data?.message || err?.message || fallback
}

async function copyText(text, label = 'nội dung') {
  const clean = String(text || '').trim()
  if (!clean)
    return

  try {
    await navigator.clipboard.writeText(clean)
    snackbar.success(`Đã sao chép ${label} vào bộ nhớ tạm.`)
  } catch {
    snackbar.info('Trình duyệt không cho phép sao chép tự động.')
  }
}

function scheduleLabPoll(taskRunId, profileId, attempt = 0) {
  stopTaskPolling(taskRunId)

  const timer = setTimeout(() => {
    pollLabStatus(taskRunId, profileId, attempt)
  }, 2000)

  pollTimersByTask.set(taskRunId, timer)
}

async function pollLabStatus(taskRunId, profileId, attempt = 0) {
  const controller = new AbortController()

  pollControllersByTask.set(taskRunId, controller)

  try {
    const res = await store.fetchDnaLabStatus(taskRunId, { signal: controller.signal })
    if (!isOpen.value || currentProfile.value?.id !== profileId) {
      removePendingRun(taskRunId)

      return
    }

    if (['queued', 'running'].includes(res.status)) {
      pendingLabRuns.value = pendingLabRuns.value.map(item => (
        item.task_run_id === taskRunId ? { ...item, status: res.status || 'running' } : item
      ))

      if (attempt >= 120) {
        removePendingRun(taskRunId)
        labError.value = 'Phiên chạy mất quá nhiều thời gian phản hồi. Vui lòng kiểm tra hàng đợi trong TaskCenter.'

        return
      }

      scheduleLabPoll(taskRunId, profileId, attempt + 1)

      return
    }

    removePendingRun(taskRunId)
    labResult.value = res
    labWarnings.value = Array.isArray(res.warnings) ? res.warnings : (res.warning ? [res.warning] : [])
    labError.value = ''

    if (res.status === 'failed' || res.status === 'cancelled') {
      labError.value = res.error_message || 'Agent chạy Phòng thử DNA thất bại.'
      snackbar.error(labError.value)

      return
    }

    const current = Array.isArray(labHistoryByProfile[profileId]) ? labHistoryByProfile[profileId] : []

    labHistoryByProfile[profileId] = [res, ...current.filter(item => item.task_run_id !== res.task_run_id)].slice(0, 8)

    if (res.generated?.content && !labWarnings.value.length)
      snackbar.success('Đã viết thử bài theo DNA văn phong thành công.')
    else if (labWarnings.value.length)
      snackbar.warning(labWarnings.value[0])
  } catch (err) {
    if (err?.name === 'AbortError')
      return

    removePendingRun(taskRunId)
    labError.value = resolveApiErrorMessage(err, 'Không thể đọc trạng thái Phòng thử DNA.')
  }
}

async function handleTriggerLab() {
  const profile = currentProfile.value
  if (!canRunLab.value || !profile?.id)
    return

  labSubmitting.value = true
  labError.value = ''
  labWarnings.value = []

  const payload = {
    topic: labForm.topic.trim(),
    platform: labForm.platform || 'social_post',
    length: labForm.length || 'medium',
  }

  if (labForm.providedFactsText.trim())
    payload.provided_facts = labForm.providedFactsText.trim()
  if (labForm.cta.trim())
    payload.cta = labForm.cta.trim()
  if (labForm.instructions.trim())
    payload.instructions = labForm.instructions.trim()
  if (labForm.aiModelId)
    payload.ai_model_id = labForm.aiModelId

  try {
    const dispatched = await store.runDnaLab(profile.id, payload)

    taskCenterStore.startPolling(4000, false)
    snackbar.success('Đã đưa yêu cầu viết thử vào hàng đợi TaskCenter.')

    if (dispatched.task_run_id) {
      pendingLabRuns.value = [
        {
          task_run_id: dispatched.task_run_id,
          topic: payload.topic,
          platform: payload.platform,
          status: dispatched.status || 'queued',
        },
        ...pendingLabRuns.value,
      ]
      scheduleLabPoll(dispatched.task_run_id, profile.id, 0)
    }
  } catch (err) {
    labError.value = resolveApiErrorMessage(err, 'Không thể khởi chạy Phòng thử DNA.')
    snackbar.error(labError.value)
  } finally {
    labSubmitting.value = false
  }
}

function selectHistoryRun(item) {
  labResult.value = item
  labError.value = item?.error_message || ''
  labWarnings.value = Array.isArray(item?.warnings) ? item.warnings : (item?.warning ? [item.warning] : [])
}

function handleEdit() {
  if (!currentProfile.value)
    return

  const target = currentProfile.value

  isOpen.value = false
  emit('edit', target)
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1440"
    width="95vw"
    height="calc(100dvh - 48px)"
    max-height="calc(100dvh - 48px)"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      v-if="currentProfile"
      :body-scroll="false"
      height="100%"
      close-label="Đóng chi tiết Writing Profile"
      @close="requestClose"
    >
      <!-- Header cố định chuẩn AppDialogLayout (giống VisualStyleDetailDialog) -->
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              size="44"
              rounded
            >
              <VIcon
                icon="tabler-writing"
                size="22"
              />
            </VAvatar>
          </template>

          <template #title>
            <div class="d-flex align-center flex-wrap gap-2">
              <span class="text-h5 font-weight-medium">
                {{ currentProfile.name }}
              </span>
              <VChip
                size="x-small"
                variant="tonal"
                :color="statusMeta.color"
              >
                {{ statusMeta.label }}
              </VChip>
              <VChip
                size="x-small"
                variant="tonal"
                color="secondary"
              >
                v{{ currentProfile.version || 1 }}
              </VChip>
              <VChip
                size="x-small"
                variant="tonal"
                color="primary"
              >
                {{ contentTypeLabel(currentProfile.content_type, contentTypes) }}
              </VChip>
              <VChip
                v-if="currentProfile.is_default"
                size="x-small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-star"
              >
                Mặc định
              </VChip>
            </div>
          </template>

          <template #subtitle>
            <div class="mt-1">
              <div class="text-body-2 text-medium-emphasis">
                <span v-if="currentProfile.slug">Slug: {{ currentProfile.slug }}</span>
                <span v-else>Chưa có slug</span>
                <span v-if="hasRealDna"> • Độ tin cậy {{ confidencePct }}%</span>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                Cập nhật: {{ formattedUpdatedAt }}
              </div>
            </div>
          </template>

          <template
            v-if="analysisModelLabel"
            #append
          >
            <VChip
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-cpu"
              class="me-4"
            >
              {{ analysisModelLabel }}
            </VChip>
          </template>
        </VCardItem>
      </template>

      <!-- Body chia 2 cột cuộn độc lập theo chuẩn AppDialogLayout :body-scroll="false" -->
      <VRow
        no-gutters
        class="writing-detail-body"
      >
        <!-- CỘT TRÁI (3/12): Biểu tượng văn phong + 7 Trục DNA (cuộn riêng) -->
        <VCol
          cols="12"
          md="3"
          class="pa-5 writing-detail-left"
        >
          <div class="d-flex flex-column gap-4">
            <!-- Biểu tượng đại diện cho văn phong -->
            <div class="border rounded pa-6 d-flex flex-column align-center justify-center text-center style-emblem-box">
              <VAvatar
                :color="writingStyleEmblem.color"
                variant="tonal"
                size="76"
                rounded
                class="mb-3"
              >
                <VIcon
                  :icon="writingStyleEmblem.icon"
                  size="38"
                />
              </VAvatar>

              <div class="text-subtitle-1 font-weight-medium text-truncate w-100">
                {{ currentProfile.name }}
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ contentTypeLabel(currentProfile.content_type, contentTypes) }}
                <span v-if="hasRealDna"> • {{ confidencePct }}% DNA</span>
              </div>
            </div>

            <!-- 7 Trục DNA (thu gọn mặc định + nút collapse) -->
            <div>
                <div class="d-flex align-center justify-space-between gap-2 mb-3">
                  <div class="d-flex align-center gap-2">
                    <VIcon
                      icon="tabler-dna"
                      size="18"
                      color="primary"
                    />
                    <span class="text-subtitle-1 font-weight-medium">
                      7 Trục DNA
                    </span>
                  </div>

                  <VBtn
                    v-if="hasRealDna"
                    size="x-small"
                    variant="text"
                    color="primary"
                    :prepend-icon="allDnaExpanded ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                    @click="toggleAllDnaSections"
                  >
                    {{ allDnaExpanded ? 'Thu gọn' : 'Mở tất cả' }}
                  </VBtn>
                </div>

                <div
                  v-if="hasRealDna"
                  class="d-flex flex-column gap-2"
                >
                  <div
                    v-for="sec in dnaSidebarItems"
                    :key="sec.key"
                    class="border rounded pa-3"
                  >
                    <div
                      class="d-flex align-center justify-space-between gap-2 cursor-pointer"
                      @click="toggleDnaSection(sec.key)"
                    >
                      <div class="flex-grow-1 overflow-hidden">
                        <div class="text-body-2 font-weight-medium text-truncate">
                          {{ sec.title }}
                        </div>
                        <div
                          v-if="!expandedDnaSections[sec.key] && sec.entries.length"
                          class="text-caption text-medium-emphasis text-truncate"
                        >
                          {{ sec.entries[0].text }}
                        </div>
                      </div>

                      <VBtn
                        size="x-small"
                        icon
                        variant="text"
                        density="compact"
                        color="secondary"
                        :aria-expanded="Boolean(expandedDnaSections[sec.key])"
                        :aria-label="expandedDnaSections[sec.key] ? 'Thu gọn trục DNA' : 'Mở rộng trục DNA'"
                        @click.stop="toggleDnaSection(sec.key)"
                      >
                        <VIcon
                          icon="tabler-chevron-down"
                          size="16"
                          class="collapse-chevron"
                          :class="{ 'is-rotated': expandedDnaSections[sec.key] }"
                        />
                      </VBtn>
                    </div>

                    <div
                      class="smooth-collapse"
                      :class="{ 'is-open': expandedDnaSections[sec.key] }"
                    >
                      <div class="smooth-collapse__inner">
                        <div class="pt-3 mt-2 border-t">
                          <div
                            v-if="sec.entries.length"
                            class="d-flex flex-column gap-2"
                          >
                            <div
                              v-for="entry in sec.entries"
                              :key="entry.key"
                            >
                              <div class="text-caption text-medium-emphasis">
                                {{ entry.label }}
                              </div>
                              <div class="text-body-2 font-weight-medium">
                                {{ entry.text }}
                              </div>
                            </div>
                          </div>
                          <div
                            v-else
                            class="text-caption text-medium-emphasis"
                          >
                            Chưa đủ mẫu kết luận.
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>

                <div
                  v-else
                  class="border rounded pa-5 text-center text-medium-emphasis"
                >
                  <VAvatar
                    color="primary"
                    variant="tonal"
                    size="48"
                    rounded="lg"
                    class="mb-3"
                  >
                    <VIcon
                      icon="tabler-sparkles"
                      size="24"
                    />
                  </VAvatar>
                  <div class="text-body-2 font-weight-medium mb-1">
                    Chưa giải mã DNA
                  </div>
                  <div class="text-caption">
                    Hồ sơ chưa có dữ liệu phân tích 7 trục DNA từ AI Agent.
                  </div>
                </div>
              </div>
          </div>
        </VCol>

        <!-- CỘT PHẢI (9/12): 2 Tab cố định + vùng nội dung cuộn riêng -->
        <VCol
          cols="12"
          md="9"
          class="writing-detail-right"
        >
          <div class="writing-detail-right__header px-6 pt-4 pb-3 border-b">
            <VProgressLinear
              v-if="loadingDetail"
              indeterminate
              color="primary"
              class="mb-3"
            />

            <VTabs v-model="activeTab">
              <VTab
                value="info"
                prepend-icon="tabler-info-circle"
              >
                Tổng quan
              </VTab>
              <VTab
                value="lab"
                prepend-icon="tabler-flask"
              >
                Phòng thử DNA
                <VChip
                  v-if="hasPendingLabRuns"
                  size="x-small"
                  color="warning"
                  variant="flat"
                  class="ms-2"
                >
                  {{ pendingLabRuns.length }}
                </VChip>
              </VTab>
            </VTabs>
          </div>

          <div class="writing-detail-right__scroll px-6 py-5">
            <VWindow
              v-model="activeTab"
              :touch="false"
            >
              <!-- TAB 1: TỔNG QUAN (thu gọn mặc định + nút collapse từng mục) -->
              <VWindowItem value="info">
                <VAlert
                  v-if="currentProfile.status === 'failed' && currentProfile.last_error_message"
                  type="error"
                  variant="tonal"
                  class="mb-5"
                >
                  <div class="text-body-2 font-weight-medium mb-1">
                    Lần giải mã gần nhất thất bại
                  </div>
                  <div class="text-body-2">
                    {{ currentProfile.last_error_message }}
                  </div>
                </VAlert>

                <div class="d-flex align-center justify-space-between gap-2 mb-4">
                  <span class="text-caption text-medium-emphasis">
                    Bấm vào từng mục để mở rộng hoặc thu gọn nội dung chi tiết
                  </span>
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    color="primary"
                    :prepend-icon="allOverviewExpanded ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                    @click="toggleAllOverviewSections"
                  >
                    {{ allOverviewExpanded ? 'Thu gọn tất cả' : 'Mở rộng tất cả' }}
                  </VBtn>
                </div>

                <!-- 1. Tổng quan văn phong, phân loại & thông số định lượng -->
                <div class="border rounded pa-4 mb-4">
                  <div
                    class="d-flex align-center justify-space-between gap-3 cursor-pointer"
                    @click="toggleOverviewSection('overview')"
                  >
                    <div class="d-flex align-center flex-wrap gap-2">
                      <span class="text-subtitle-1 font-weight-medium">
                        Tổng quan văn phong
                      </span>
                      <VChip
                        v-if="metricsCards.length"
                        size="x-small"
                        variant="tonal"
                        color="secondary"
                      >
                        {{ metricsCards.length }} chỉ số PHP
                      </VChip>
                    </div>

                    <VBtn
                      size="small"
                      variant="text"
                      color="secondary"
                      :aria-expanded="Boolean(expandedOverviewSections.overview)"
                      @click.stop="toggleOverviewSection('overview')"
                    >
                      {{ expandedOverviewSections.overview ? 'Thu gọn' : 'Mở rộng' }}
                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                        class="ms-1 collapse-chevron"
                        :class="{ 'is-rotated': expandedOverviewSections.overview }"
                      />
                    </VBtn>
                  </div>

                  <div
                    class="smooth-collapse"
                    :class="{ 'is-open': expandedOverviewSections.overview }"
                  >
                    <div class="smooth-collapse__inner">
                      <div class="pt-4 mt-3 border-t">
                        <div class="text-body-1 mb-3">
                          {{ styleSummaryText }}
                        </div>

                        <div
                          v-if="currentProfile.categories?.length || currentProfile.tags?.length"
                          class="d-flex flex-wrap gap-2"
                        >
                          <VChip
                            v-for="cat in (currentProfile.categories || [])"
                            :key="`cat-${cat.id}`"
                            size="small"
                            variant="tonal"
                            color="secondary"
                            prepend-icon="tabler-folder"
                          >
                            {{ cat.name }}
                          </VChip>
                          <VChip
                            v-for="tag in (currentProfile.tags || [])"
                            :key="`tag-${tag.id}`"
                            size="small"
                            variant="tonal"
                            color="secondary"
                          >
                            #{{ tag.name }}
                          </VChip>
                        </div>

                        <template v-if="metricsCards.length">
                          <VDivider class="my-4" />
                          <div class="text-caption text-medium-emphasis font-weight-medium mb-2">
                            Thông số định lượng bài mẫu (PHP)
                          </div>
                          <VRow dense>
                            <VCol
                              v-for="m in metricsCards"
                              :key="m.key"
                              cols="6"
                              sm="4"
                              md="2"
                            >
                              <div class="border rounded pa-2 h-100">
                                <div class="text-caption text-medium-emphasis text-truncate">
                                  {{ m.label }}
                                </div>
                                <div class="text-body-2 font-weight-semibold">
                                  {{ m.value }}
                                </div>
                              </div>
                            </VCol>
                          </VRow>
                        </template>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- 2. Quy tắc giữ giọng & Chống rò rỉ -->
                <div class="border rounded pa-4 mb-4">
                  <div
                    class="d-flex align-center justify-space-between gap-3 cursor-pointer"
                    @click="toggleOverviewSection('guardrails')"
                  >
                    <div class="d-flex align-center flex-wrap gap-2">
                      <span class="text-subtitle-1 font-weight-medium">
                        Quy tắc giữ giọng &amp; Chống rò rỉ dữ kiện
                      </span>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        color="info"
                      >
                        {{ mustKeepList.length }} giữ • {{ antiPatternsList.length + sourceSpecificItems.length }} tránh/cách ly
                      </VChip>
                    </div>

                    <VBtn
                      size="small"
                      variant="text"
                      color="secondary"
                      :aria-expanded="Boolean(expandedOverviewSections.guardrails)"
                      @click.stop="toggleOverviewSection('guardrails')"
                    >
                      {{ expandedOverviewSections.guardrails ? 'Thu gọn' : 'Mở rộng' }}
                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                        class="ms-1 collapse-chevron"
                        :class="{ 'is-rotated': expandedOverviewSections.guardrails }"
                      />
                    </VBtn>
                  </div>

                  <div
                    class="smooth-collapse"
                    :class="{ 'is-open': expandedOverviewSections.guardrails }"
                  >
                    <div class="smooth-collapse__inner">
                      <div class="pt-4 mt-3 border-t">
                        <VRow>
                          <VCol
                            cols="12"
                            md="6"
                          >
                            <div class="text-caption text-info font-weight-medium mb-2">
                              Quy tắc NÊN giữ (Must keep)
                            </div>
                            <div
                              v-if="mustKeepList.length"
                              class="d-flex flex-wrap gap-2 mb-3"
                            >
                              <VChip
                                v-for="rule in mustKeepList"
                                :key="`keep-${rule}`"
                                size="small"
                                color="info"
                                variant="tonal"
                                class="wrap-chip"
                              >
                                {{ rule }}
                              </VChip>
                            </div>
                            <div
                              v-else
                              class="text-body-2 text-medium-emphasis mb-3"
                            >
                              Chưa thiết lập quy tắc giữ giọng.
                            </div>
                          </VCol>

                          <VCol
                            cols="12"
                            md="6"
                          >
                            <div class="text-caption text-error font-weight-medium mb-2">
                              Điều TRÁNH phá giọng &amp; Dữ kiện cần cách ly
                            </div>
                            <div
                              v-if="antiPatternsList.length || sourceSpecificItems.length"
                              class="d-flex flex-wrap gap-2 mb-3"
                            >
                              <VChip
                                v-for="anti in antiPatternsList"
                                :key="`anti-${anti}`"
                                size="small"
                                color="error"
                                variant="tonal"
                                class="wrap-chip"
                              >
                                {{ anti }}
                              </VChip>
                              <VChip
                                v-for="srcItem in sourceSpecificItems"
                                :key="`src-${srcItem}`"
                                size="small"
                                color="warning"
                                variant="tonal"
                                class="wrap-chip"
                              >
                                Cách ly: {{ srcItem }}
                              </VChip>
                            </div>
                            <div
                              v-else
                              class="text-body-2 text-medium-emphasis mb-3"
                            >
                              Chưa thiết lập quy tắc loại trừ hoặc dữ kiện cách ly.
                            </div>
                          </VCol>
                        </VRow>

                        <template v-if="bodyProgressionText || styleAnchorsList.length">
                          <VDivider class="my-3" />
                          <VRow>
                            <VCol
                              cols="12"
                              md="6"
                            >
                              <div class="text-caption text-medium-emphasis mb-1">
                                Công thức triển khai nhịp bài viết
                              </div>
                              <div class="text-body-2">
                                {{ bodyProgressionText || 'Chưa có mô tả nhịp bài viết.' }}
                              </div>
                            </VCol>

                            <VCol
                              cols="12"
                              md="6"
                            >
                              <div class="text-caption text-medium-emphasis mb-1">
                                Đoạn trích neo giọng (Style Anchors)
                              </div>
                              <div
                                v-if="styleAnchorsList.length"
                                class="d-flex flex-column gap-2"
                              >
                                <div
                                  v-for="(anchor, aIdx) in styleAnchorsList"
                                  :key="aIdx"
                                  class="text-body-2"
                                >
                                  <span class="font-weight-medium text-primary">[{{ anchor.role || 'Neo' }}]</span>
                                  “{{ anchor.excerpt }}”
                                </div>
                              </div>
                              <div
                                v-else
                                class="text-body-2 text-medium-emphasis"
                              >
                                Chưa có câu neo giọng.
                              </div>
                            </VCol>
                          </VRow>
                        </template>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- 3. Bài viết mẫu nguồn -->
                <div class="border rounded pa-4 mb-4">
                  <div
                    class="d-flex align-center justify-space-between gap-3 cursor-pointer"
                    @click="toggleOverviewSection('samples')"
                  >
                    <div class="d-flex align-center flex-wrap gap-2">
                      <span class="text-subtitle-1 font-weight-medium">
                        Bài viết mẫu nguồn
                      </span>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        color="info"
                      >
                        {{ samplesList.length }} mẫu
                      </VChip>
                    </div>

                    <VBtn
                      size="small"
                      variant="text"
                      color="secondary"
                      :aria-expanded="Boolean(expandedOverviewSections.samples)"
                      @click.stop="toggleOverviewSection('samples')"
                    >
                      {{ expandedOverviewSections.samples ? 'Thu gọn' : 'Mở rộng' }}
                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                        class="ms-1 collapse-chevron"
                        :class="{ 'is-rotated': expandedOverviewSections.samples }"
                      />
                    </VBtn>
                  </div>

                  <div
                    class="smooth-collapse"
                    :class="{ 'is-open': expandedOverviewSections.samples }"
                  >
                    <div class="smooth-collapse__inner">
                      <div class="pt-4 mt-3 border-t">
                        <div
                          v-if="samplesList.length"
                          class="d-flex flex-column gap-2"
                        >
                          <div
                            v-for="(sample, idx) in samplesList"
                            :key="sample.id || idx"
                            class="border rounded pa-3"
                          >
                            <div class="d-flex justify-space-between align-center mb-1">
                              <span class="text-caption font-weight-semibold">
                                #{{ idx + 1 }} {{ sample.source_label || sample.source_type }}
                              </span>
                              <VChip
                                size="x-small"
                                variant="tonal"
                                color="info"
                              >
                                {{ sample.word_count || 0 }} từ
                              </VChip>
                            </div>
                            <div class="text-caption text-medium-emphasis sample-preview">
                              {{ sample.raw_content }}
                            </div>
                          </div>
                        </div>
                        <div
                          v-else
                          class="text-body-2 text-medium-emphasis"
                        >
                          Chưa có bài viết mẫu đính kèm.
                        </div>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- 4. Gợi ý chuyển thể theo kênh -->
                <div
                  v-if="channelAdaptations.length"
                  class="border rounded pa-4 mb-4"
                >
                  <div
                    class="d-flex align-center justify-space-between gap-3 cursor-pointer"
                    @click="toggleOverviewSection('channels')"
                  >
                    <div class="d-flex align-center flex-wrap gap-2">
                      <span class="text-subtitle-1 font-weight-medium">
                        Gợi ý chuyển thể theo kênh
                      </span>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        color="secondary"
                      >
                        {{ channelAdaptations.length }} kênh
                      </VChip>
                    </div>

                    <VBtn
                      size="small"
                      variant="text"
                      color="secondary"
                      :aria-expanded="Boolean(expandedOverviewSections.channels)"
                      @click.stop="toggleOverviewSection('channels')"
                    >
                      {{ expandedOverviewSections.channels ? 'Thu gọn' : 'Mở rộng' }}
                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                        class="ms-1 collapse-chevron"
                        :class="{ 'is-rotated': expandedOverviewSections.channels }"
                      />
                    </VBtn>
                  </div>

                  <div
                    class="smooth-collapse"
                    :class="{ 'is-open': expandedOverviewSections.channels }"
                  >
                    <div class="smooth-collapse__inner">
                      <div class="pt-4 mt-3 border-t">
                        <VRow>
                          <VCol
                            v-for="(ch, cIdx) in channelAdaptations"
                            :key="cIdx"
                            cols="12"
                            md="6"
                          >
                            <div class="border rounded pa-3 h-100">
                              <div class="text-body-2 font-weight-medium mb-1">
                                {{ ch.platform || 'Kênh tổng hợp' }}
                              </div>
                              <div class="text-caption text-medium-emphasis">
                                {{ ch.format }}
                              </div>
                            </div>
                          </VCol>
                        </VRow>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- 5. System Prompt biên dịch sẵn -->
                <div
                  v-if="currentProfile.compiled_system_prompt"
                  class="border rounded pa-4"
                >
                  <div
                    class="d-flex align-center justify-space-between gap-3 cursor-pointer"
                    @click="toggleOverviewSection('prompt')"
                  >
                    <div class="d-flex align-center flex-wrap gap-2">
                      <span class="text-subtitle-1 font-weight-medium">
                        System Prompt DNA biên dịch sẵn
                      </span>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        color="secondary"
                      >
                        {{ currentProfile.compiled_system_prompt.length }} ký tự
                      </VChip>
                    </div>

                    <div class="d-flex align-center gap-2">
                      <VBtn
                        size="small"
                        variant="tonal"
                        color="primary"
                        prepend-icon="tabler-copy"
                        @click.stop="copyText(currentProfile.compiled_system_prompt, 'System Prompt DNA')"
                      >
                        Sao chép
                      </VBtn>
                      <VBtn
                        size="small"
                        variant="text"
                        color="secondary"
                        :aria-expanded="Boolean(expandedOverviewSections.prompt)"
                        @click.stop="toggleOverviewSection('prompt')"
                      >
                        {{ expandedOverviewSections.prompt ? 'Thu gọn' : 'Mở rộng' }}
                        <VIcon
                          icon="tabler-chevron-down"
                          size="16"
                          class="ms-1 collapse-chevron"
                          :class="{ 'is-rotated': expandedOverviewSections.prompt }"
                        />
                      </VBtn>
                    </div>
                  </div>

                  <div
                    class="smooth-collapse"
                    :class="{ 'is-open': expandedOverviewSections.prompt }"
                  >
                    <div class="smooth-collapse__inner">
                      <div class="pt-4 mt-3 border-t">
                        <div class="text-body-2 prompt-block">
                          {{ currentProfile.compiled_system_prompt }}
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </VWindowItem>

              <!-- TAB 2: PHÒNG THỬ DNA (2 cột 5/7 giống VisualStyleDetailDialog) -->
              <VWindowItem value="lab">
                <VAlert
                  v-if="!isUsable"
                  type="warning"
                  variant="tonal"
                  class="mb-5"
                >
                  Hồ sơ cần ở trạng thái <strong>Đã giải mã</strong> hoặc <strong>Hoạt động</strong> và đang bật để chạy Phòng thử DNA.
                </VAlert>

                <VRow>
                  <!-- Cột trái (5/12): Thiết lập kịch bản thử nghiệm -->
                  <VCol
                    cols="12"
                    md="5"
                  >
                    <div class="border rounded pa-5 h-100">
                      <div class="text-subtitle-1 font-weight-medium mb-1">
                        Thiết lập kịch bản thử nghiệm
                      </div>
                      <div class="text-body-2 text-medium-emphasis mb-4">
                        Nhập chủ đề bất kỳ để kiểm chứng 7 trục DNA ở cột trái
                      </div>

                      <div class="mb-3">
                        <div class="text-caption text-medium-emphasis mb-2">
                          Gợi ý chủ đề thử nhanh:
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                          <VChip
                            v-for="preset in TOPIC_PRESETS"
                            :key="preset"
                            size="small"
                            variant="tonal"
                            color="primary"
                            class="cursor-pointer wrap-chip"
                            :disabled="labSubmitting || !isUsable"
                            @click="labForm.topic = preset"
                          >
                            {{ preset }}
                          </VChip>
                        </div>
                      </div>

                      <AppTextarea
                        v-model="labForm.topic"
                        label="Chủ đề muốn viết thử *"
                        placeholder="Mô tả chủ đề, câu chuyện hoặc thông điệp bạn muốn áp văn phong này..."
                        rows="3"
                        :disabled="!isUsable || labSubmitting"
                        class="mb-4"
                      />

                      <VRow class="mb-1">
                        <VCol
                          cols="12"
                          sm="6"
                        >
                          <AppSelect
                            v-model="labForm.platform"
                            label="Kênh / Định dạng"
                            :items="platformOptions"
                            :disabled="!isUsable || labSubmitting"
                          />
                        </VCol>
                        <VCol
                          cols="12"
                          sm="6"
                        >
                          <AppSelect
                            v-model="labForm.length"
                            label="Độ dài mục tiêu"
                            :items="LENGTH_OPTIONS"
                            :disabled="!isUsable || labSubmitting"
                          />
                        </VCol>
                      </VRow>

                      <AppSelect
                        v-model="labForm.aiModelId"
                        label="Model AI viết bài"
                        placeholder="Mặc định hệ thống"
                        :items="textModelOptions"
                        clearable
                        :disabled="!isUsable || labSubmitting"
                        class="mb-3"
                      />

                      <VAlert
                        v-if="!selectedModelSupportsTool"
                        type="warning"
                        variant="tonal"
                        density="compact"
                        class="mb-4"
                      >
                        Model đang chọn chưa bật khả năng gọi Tool (`tool_calling`) — Agent có thể không đọc được `writing_style.get_dna`.
                      </VAlert>

                      <AppTextarea
                        v-model="labForm.providedFactsText"
                        label="Dữ kiện thực tế / Số liệu (tùy chọn, mỗi ý 1 dòng)"
                        placeholder="vd: Giảm 15% cho khách đặt trước cuối tuần&#10;Miễn phí giao nội thành"
                        rows="2"
                        :disabled="!isUsable || labSubmitting"
                        class="mb-4"
                      />

                      <AppTextField
                        v-model="labForm.cta"
                        label="Kêu gọi hành động (CTA)"
                        placeholder="vd: Nhắn tin ngay để giữ suất..."
                        :disabled="!isUsable || labSubmitting"
                        class="mb-4"
                      />

                      <AppTextarea
                        v-model="labForm.instructions"
                        label="Chỉ dẫn bổ sung (tùy chọn)"
                        placeholder="vd: Nhấn mạnh cảm giác gần gũi, mở bài bằng câu hỏi..."
                        rows="2"
                        :disabled="!isUsable || labSubmitting"
                        class="mb-5"
                      />

                      <div class="d-flex flex-wrap gap-3">
                        <VBtn
                          color="primary"
                          variant="flat"
                          prepend-icon="tabler-sparkles"
                          :loading="labSubmitting"
                          :disabled="!canRunLab"
                          @click="handleTriggerLab"
                        >
                          Viết thử theo DNA
                        </VBtn>
                        <VBtn
                          variant="tonal"
                          color="secondary"
                          prepend-icon="tabler-copy"
                          :disabled="!labBriefPreview"
                          @click="copyText(labBriefPreview, 'Kịch bản thử DNA')"
                        >
                          Chép kịch bản
                        </VBtn>
                      </div>
                    </div>
                  </VCol>

                  <!-- Cột phải (7/12): Kết quả thử nghiệm DNA -->
                  <VCol
                    cols="12"
                    md="7"
                  >
                    <div class="border rounded pa-5 h-100 d-flex flex-column gap-4">
                      <div>
                        <div class="d-flex align-center justify-space-between gap-2 mb-1">
                          <span class="text-subtitle-1 font-weight-medium">
                            Kết quả thử nghiệm DNA
                          </span>
                          <div class="d-flex align-center flex-wrap gap-2">
                            <VChip
                              v-if="hasPendingLabRuns"
                              size="x-small"
                              color="warning"
                              variant="tonal"
                            >
                              Đang xử lý {{ pendingLabRuns.length }} yêu cầu
                            </VChip>
                            <VChip
                              v-if="labResult?.generated?.content"
                              size="x-small"
                              color="info"
                              variant="tonal"
                            >
                              {{ labResult.generated.word_count || 0 }} từ
                            </VChip>
                            <VChip
                              v-if="labResult?.generated"
                              size="x-small"
                              :color="labResult.generated.used_dna_tool ? 'success' : 'warning'"
                              variant="tonal"
                            >
                              {{ labResult.generated.used_dna_tool ? 'Đã gọi get_dna' : 'Chưa gọi get_dna' }}
                            </VChip>
                          </div>
                        </div>
                        <div class="text-body-2 text-medium-emphasis">
                          Agent <code>writing_style.writer</code> đọc DNA của <strong>{{ currentProfile.name }}</strong> để viết bài thử nghiệm
                        </div>
                      </div>

                      <VAlert
                        v-if="labError"
                        type="error"
                        variant="tonal"
                      >
                        {{ labError }}
                      </VAlert>

                      <VAlert
                        v-for="(warn, idx) in labWarnings"
                        :key="idx"
                        type="warning"
                        variant="tonal"
                      >
                        {{ warn }}
                      </VAlert>

                      <VAlert
                        v-if="hasPendingLabRuns && labResult?.generated?.content"
                        type="info"
                        variant="tonal"
                        density="compact"
                      >
                        Đang có <strong>{{ pendingLabRuns.length }}</strong> yêu cầu mới trong hàng đợi TaskCenter ({{ latestPendingStatus === 'running' ? 'Agent đang xử lý' : 'đang chờ worker' }}). Bạn có thể nhập chủ đề tiếp hoặc đóng hộp thoại này.
                      </VAlert>

                      <!-- Bài viết thử đã hoàn tất -->
                      <div
                        v-if="labResult?.generated?.content"
                        class="d-flex flex-column gap-3"
                      >
                        <div class="border rounded pa-4 bg-var-theme-background text-body-1 lab-article-box">
                          {{ labResult.generated.content }}
                        </div>

                        <div class="d-flex flex-wrap align-center justify-space-between gap-2">
                          <div class="d-flex flex-wrap gap-2">
                            <VChip
                              v-if="labResult.generated.model"
                              size="x-small"
                              color="info"
                              variant="tonal"
                            >
                              {{ labResult.generated.provider ? `${labResult.generated.provider} / ` : '' }}{{ labResult.generated.model }}
                            </VChip>
                            <VChip
                              v-if="labResult.generated.metrics"
                              size="x-small"
                              color="primary"
                              variant="tonal"
                            >
                              Độ dài câu TB: {{ labResult.generated.metrics.avg_words_per_sentence ?? 0 }} từ/câu
                            </VChip>
                          </div>
                          <VBtn
                            size="small"
                            variant="tonal"
                            color="primary"
                            prepend-icon="tabler-copy"
                            @click="copyText(labResult.generated.content, 'bài viết thử')"
                          >
                            Sao chép bài viết
                          </VBtn>
                        </div>
                      </div>

                      <!-- Trạng thái đang xử lý khi chưa có kết quả -->
                      <div
                        v-else-if="hasPendingLabRuns"
                        class="border rounded pa-6 text-center bg-var-theme-background"
                      >
                        <VProgressLinear
                          indeterminate
                          color="primary"
                          class="mb-4"
                        />
                        <div class="text-body-1 font-weight-medium mb-1">
                          Đã đưa {{ pendingLabRuns.length }} yêu cầu vào hàng đợi TaskCenter...
                        </div>
                        <div class="text-body-2 text-medium-emphasis">
                          {{ latestPendingStatus === 'running' ? 'AI Agent đang viết bài thử.' : 'Đang chờ queue worker ai-agent tiếp nhận.' }} Bạn có thể nhập chủ đề mới hoặc đóng hộp thoại này.
                        </div>
                      </div>

                      <!-- Trạng thái sẵn sàng chạy thử -->
                      <div
                        v-else
                        class="border rounded pa-6 text-center bg-var-theme-background"
                      >
                        <VAvatar
                          color="primary"
                          variant="tonal"
                          size="56"
                          rounded
                          class="mb-3"
                        >
                          <VIcon
                            icon="tabler-sparkles"
                            size="28"
                          />
                        </VAvatar>
                        <div class="text-body-1 font-weight-medium mb-1">
                          Sẵn sàng chạy thử DNA
                        </div>
                        <div class="text-body-2 text-medium-emphasis">
                          Nhập chủ đề ở khung bên trái rồi bấm <strong>Viết thử theo DNA</strong> để kiểm thử giọng văn của hồ sơ này.
                        </div>
                      </div>

                      <!-- Tóm tắt ngữ cảnh sẽ gửi AI Agent -->
                      <div
                        v-if="labBriefPreview && !labResult?.generated?.content && !hasPendingLabRuns && !labError"
                        class="border rounded pa-3"
                      >
                        <div class="text-caption text-medium-emphasis mb-1">
                          Tóm tắt ngữ cảnh sẽ gửi AI Agent:
                        </div>
                        <div class="text-body-2 prompt-block">
                          {{ labBriefPreview }}
                        </div>
                      </div>

                      <!-- Lịch sử đối chiếu trong phiên -->
                      <div
                        v-if="currentHistory.length > 1"
                        class="border rounded pa-3"
                      >
                        <div class="text-caption text-medium-emphasis font-weight-medium mb-2">
                          Lịch sử thử trong phiên ({{ currentHistory.length }}):
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                          <VChip
                            v-for="item in currentHistory"
                            :key="item.task_run_id"
                            size="small"
                            :color="labResult?.task_run_id === item.task_run_id ? 'primary' : 'secondary'"
                            :variant="labResult?.task_run_id === item.task_run_id ? 'flat' : 'tonal'"
                            class="cursor-pointer"
                            @click="selectHistoryRun(item)"
                          >
                            {{ (item.brief?.topic || 'Bản thử').slice(0, 32) }} ({{ item.generated?.word_count || 0 }} từ)
                          </VChip>
                        </div>
                      </div>
                    </div>
                  </VCol>
                </VRow>
              </VWindowItem>
            </VWindow>
          </div>
        </VCol>
      </VRow>

      <!-- Footer cố định chuẩn AppDialogLayout -->
      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="requestClose"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-pencil"
            @click="handleEdit"
          >
            Chỉnh sửa hồ sơ
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.writing-detail-body {
  align-content: flex-start;
  block-size: 100%;
  min-block-size: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
}

.writing-detail-left {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  min-inline-size: 0;
  overflow-anchor: none;
}

.writing-detail-right {
  display: flex;
  flex-direction: column;
  min-inline-size: 0;
}

.writing-detail-right__header {
  flex: 0 0 auto;
}

.writing-detail-right__scroll {
  overflow-anchor: none;
}

@media (min-width: 960px) {
  .writing-detail-body {
    flex-wrap: nowrap;
    overflow: hidden;
  }

  .writing-detail-left {
    align-self: stretch;
    block-size: 100%;
    border-block-end: none;
    border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    min-block-size: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-gutter: stable;
    scrollbar-width: thin;
  }

  .writing-detail-right {
    align-self: stretch;
    block-size: 100%;
    min-block-size: 0;
    overflow: hidden;
  }

  .writing-detail-right__scroll {
    flex: 1 1 0%;
    min-block-size: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-gutter: stable;
    scrollbar-width: thin;
  }
}

.smooth-collapse {
  display: grid;
  grid-template-rows: 0fr;
  opacity: 0;
  transition:
    grid-template-rows 220ms cubic-bezier(0.4, 0, 0.2, 1),
    opacity 180ms ease;
}

.smooth-collapse.is-open {
  grid-template-rows: 1fr;
  opacity: 1;
}

.smooth-collapse__inner {
  min-block-size: 0;
  overflow: hidden;
}

.collapse-chevron {
  transition: transform 200ms cubic-bezier(0.4, 0, 0.2, 1);
}

.collapse-chevron.is-rotated {
  transform: rotate(180deg);
}

.prompt-block {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.lab-article-box {
  white-space: pre-line;
  line-height: 1.75;
}

.sample-preview {
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.style-emblem-box {
  background: radial-gradient(circle at top, rgba(var(--v-theme-primary), 0.08), transparent 72%);
}

.wrap-chip {
  block-size: auto !important;
  max-inline-size: 100%;
  padding-block: 6px;
  white-space: normal;
}

.wrap-chip :deep(.v-chip__content) {
  line-height: 1.35;
  overflow-wrap: anywhere;
  white-space: normal;
}
</style>
