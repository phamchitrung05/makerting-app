<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết hồ sơ Visual Style.
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout`
  (`docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §2, §3.5, §4):
  - Rộng `max-width="1440"`, Header cố định + nút đóng nổi `DialogCloseBtn`,
  Body cuộn duy nhất, Footer cố định.
  - Bố cục 2 cột tỷ lệ 3 / 9:
  + Cột trái (`lg="3"`): Ảnh tham chiếu + 5 phân vùng DNA thị giác xếp gọn.
  + Cột phải (`lg="9"`): Thông tin tổng quan, danh mục/thẻ, danh sách
  Định dạng theo kênh (shots), Quy tắc chủ thể, Negative Prompt và
  Prompt tham chiếu (nếu có).

  CÁC HÀM/COMPUTED TRONG FILE:
  - requestClose(): Đóng dialog.
  - copyText(): Sao chép chuỗi prompt vào clipboard kèm snackbar phản hồi.
  - Computed: statusMeta, shotsList, sectionLabel.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `styleItem` (Object card đã map), `dnaFields`.
  - OUTPUT: Emit `update:modelValue`, `edit(styleItem)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { useVisualStyleStore } from '../stores/visualStyle'
import { dnaSectionLabel } from '../utils/visualDna'

const props = defineProps({
  styleItem: {
    type: Object,
    default: null,
  },
  dnaFields: {
    type: Object,
    default: () => ({}),
  },
  aspectRatios: {
    type: Array,
    default: () => ['1:1', '4:3', '3:4', '16:9', '9:16'],
  },
})

const emit = defineEmits(['edit'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useVisualStyleStore()
const taskCenterStore = useTaskCenterStore()

const STATUS_META_MAP = {
  active: { label: 'Hoạt động', color: 'success' },
  analyzed: { label: 'Đã giải mã', color: 'info' },
  analyzing: { label: 'Đang giải mã', color: 'warning' },
  draft: { label: 'Nháp', color: 'secondary' },
  archived: { label: 'Lưu trữ', color: 'secondary' },
  failed: { label: 'Thất bại', color: 'error' },
}

const TOOL_LABEL_MAP = {
  'visual_style.get_dna': 'Đọc DNA 5 phân vùng',
  'visual_style.list_active': 'Tra cứu phong cách đang bật',
  'media.search': 'Tìm ảnh trong Media',
  'media.generate_image': 'Sinh ảnh AI & lưu Media',
}

const SUBJECT_PRESETS = [
  'Quán cà phê hiện đại bên phố lúc hoàng hôn',
  'Sản phẩm chai thủy tinh đặt trên mặt bàn đá tự nhiên',
  'Chuyên gia công nghệ thuyết trình trên sân khấu hiện đại',
]

const activeTab = ref('info') // 'info' | 'lab'

const labForm = reactive({
  subject: '',
  aspectRatio: '16:9',
  aiModelId: null,
  shotCode: null,
  useReference: true,
  instructions: '',
})

const labRunning = ref(false)
const labStatus = ref('')
const labTaskRunId = ref('')
const labError = ref('')
const labWarning = ref('')
const labLiveTraces = ref([])
const labResult = ref(null)
const labHistoryByStyle = reactive({})
const expandedTraceKeys = ref([])

let labPollTimer = null
let labPollController = null

const statusMeta = computed(() => {
  return STATUS_META_MAP[props.styleItem?.status] || { label: 'Nháp', color: 'secondary' }
})

const isUsable = computed(() => {
  const validStatus = ['analyzed', 'active'].includes(String(props.styleItem?.status || ''))

  return validStatus && props.styleItem?.isEnabled !== false
})

const hasReferenceImage = computed(() => {
  return Boolean(props.styleItem?.thumbnailUrl || props.styleItem?._raw?.reference_media_id)
})

const aspectRatioItems = computed(() => {
  const fromMedia = store.options?.image_aspect_ratios
  if (Array.isArray(fromMedia) && fromMedia.length) {
    return fromMedia.map(item => ({
      title: item.res ? `${item.value} — ${item.label} (${item.res})` : `${item.value} — ${item.label || item.value}`,
      value: item.value,
    }))
  }

  return props.aspectRatios.map(ratio => ({ title: ratio, value: ratio }))
})

const imageModelItems = computed(() => {
  const models = Array.isArray(store.options?.image_models) ? store.options.image_models : []

  return models.map(m => ({
    title: m.is_default
      ? `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key}) — Mặc định`
      : `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key})`,
    value: m.id,
  }))
})

const shotItems = computed(() => {
  const shots = Array.isArray(props.styleItem?.shots) ? props.styleItem.shots : []

  return shots
    .filter(s => s && s.is_active !== false && s.code)
    .map(s => ({
      title: s.suggested_aspect_ratio ? `${s.name || s.code} (${s.suggested_aspect_ratio})` : (s.name || s.code),
      value: s.code,
    }))
})

const currentStyleHistory = computed(() => {
  const id = props.styleItem?.id
  if (!id || !Array.isArray(labHistoryByStyle[id]))
    return []

  return labHistoryByStyle[id]
})

const activeGenerated = computed(() => labResult.value?.generated || null)

const activeTraces = computed(() => {
  if (labRunning.value)
    return labLiveTraces.value

  return Array.isArray(labResult.value?.tool_traces) ? labResult.value.tool_traces : []
})

const hasLabActivity = computed(() => {
  return Boolean(labRunning.value || labResult.value || labError.value || activeTraces.value.length)
})

const allTraceKeys = computed(() => {
  const keys = ['input']

  activeTraces.value.forEach((trace, idx) => {
    keys.push(`step-${trace.step || idx + 1}`)
  })

  return keys
})

const allTracesExpanded = computed(() => {
  return allTraceKeys.value.length > 0 && allTraceKeys.value.every(k => expandedTraceKeys.value.includes(k))
})

const canRunLab = computed(() => {
  return Boolean(isUsable.value && !labRunning.value && labForm.subject.trim().length >= 3)
})

const labBriefPreview = computed(() => {
  if (!props.styleItem)
    return ''

  const lines = [
    `Áp dụng Visual Style #${props.styleItem.id} (${props.styleItem.name})`,
    labForm.subject.trim() ? `Chủ thể: ${labForm.subject.trim()}` : '',
    labForm.aspectRatio ? `Tỷ lệ khung hình: ${labForm.aspectRatio}` : '',
    labForm.shotCode ? `Góc chụp (shot): ${labForm.shotCode}` : '',
    `Ảnh tham chiếu: ${hasReferenceImage.value && labForm.useReference ? 'Có sử dụng' : 'Không (chỉ dùng DNA văn bản)'}`,
    labForm.instructions.trim() ? `Chỉ dẫn thêm: ${labForm.instructions.trim()}` : '',
  ].filter(Boolean)

  return lines.join('\n')
})

const sectionLabel = (section, fallback) => dnaSectionLabel(props.dnaFields, section, fallback)

const categoriesList = computed(() => {
  return Array.isArray(props.styleItem?.categories) ? props.styleItem.categories : []
})

const tagsList = computed(() => {
  if (Array.isArray(props.styleItem?.tags))
    return props.styleItem.tags

  if (Array.isArray(props.styleItem?.categories))
    return []

  return Array.isArray(props.styleItem?.taxonomyTags) ? props.styleItem.taxonomyTags : []
})

/**
 * CHỨC NĂNG: Dừng bộ đếm và hủy request polling Phòng thử DNA đang chạy.
 */
function stopLabPolling() {
  if (labPollTimer) {
    clearTimeout(labPollTimer)
    labPollTimer = null
  }
  if (labPollController) {
    labPollController.abort()
    labPollController = null
  }
}

/**
 * CHỨC NĂNG: Khởi tạo giá trị mặc định cho form Phòng thử DNA theo style hiện tại.
 */
function initLabDefaults() {
  labForm.subject = ''
  labForm.instructions = ''
  labForm.shotCode = null
  labForm.useReference = hasReferenceImage.value
  labForm.aspectRatio = aspectRatioItems.value.some(i => i.value === '16:9')
    ? '16:9'
    : (aspectRatioItems.value[0]?.value || '1:1')
  labForm.aiModelId = store.options?.default_image_model_id ?? null

  const id = props.styleItem?.id
  const history = id ? labHistoryByStyle[id] : null

  labResult.value = Array.isArray(history) && history.length ? history[0] : null
  labError.value = ''
  labWarning.value = ''
  labStatus.value = ''
  labTaskRunId.value = ''
  labLiveTraces.value = []
  expandedTraceKeys.value = []
}

watch(isOpen, open => {
  if (open && !store.options)
    store.fetchOptions().catch(() => {})
})

watch(() => props.styleItem?.id, () => {
  stopLabPolling()
  labRunning.value = false
  activeTab.value = 'info'
  initLabDefaults()
}, { immediate: true })

watch(() => store.options?.default_image_model_id, defaultId => {
  if (labForm.aiModelId === null && defaultId)
    labForm.aiModelId = defaultId
})

onUnmounted(() => {
  stopLabPolling()
})

/**
 * CHỨC NĂNG: Đóng dialog chi tiết (khóa khi đang chạy thử DNA).
 */
function requestClose() {
  if (labRunning.value)
    return

  isOpen.value = false
}

/**
 * CHỨC NĂNG: Đặt lại trạng thái tạm sau khi dialog đóng hẳn.
 */
function resetAfterLeave() {
  stopLabPolling()
  labRunning.value = false
  activeTab.value = 'info'
  labError.value = ''
  labWarning.value = ''
}

/**
 * CHỨC NĂNG: Trích thông báo lỗi thân thiện từ ngoại lệ $api.
 */
function resolveApiErrorMessage(err, fallback = 'Không thể thực hiện yêu cầu.') {
  const data = err?.data || err?.response?._data || {}
  if (data?.errors && typeof data.errors === 'object') {
    const first = Object.values(data.errors).flat().find(Boolean)
    if (first)
      return String(first)
  }

  return data?.message || err?.message || fallback
}

/**
 * CHỨC NĂNG: Lập lịch poll trạng thái phiên chạy Phòng thử DNA mỗi 2 giây.
 */
function scheduleLabPoll(taskRunId, styleId, attempt = 0) {
  stopLabPolling()
  labPollTimer = setTimeout(() => {
    pollLabStatus(taskRunId, styleId, attempt)
  }, 2000)
}

/**
 * CHỨC NĂNG: Gọi API đọc trạng thái & kết quả ảnh của Phòng thử DNA.
 */
async function pollLabStatus(taskRunId, styleId, attempt = 0) {
  labPollController = new AbortController()

  try {
    const res = await store.fetchDnaLabStatus(taskRunId, { signal: labPollController.signal })
    if (props.styleItem?.id !== styleId)
      return

    labStatus.value = res.status || 'running'
    labLiveTraces.value = Array.isArray(res.tool_traces) ? res.tool_traces : []

    if (['queued', 'running'].includes(res.status)) {
      if (attempt >= 120) {
        labRunning.value = false
        labError.value = 'Phiên chạy mất quá nhiều thời gian phản hồi. Vui lòng kiểm tra hàng đợi worker ai-agent.'

        return
      }

      scheduleLabPoll(taskRunId, styleId, attempt + 1)

      return
    }

    labRunning.value = false
    labResult.value = res
    labWarning.value = res.warning || ''
    syncDefaultExpandedTraces(res.tool_traces)

    if (res.status === 'failed' || res.status === 'cancelled') {
      labError.value = res.error_message || 'Agent chạy thử DNA thất bại.'

      return
    }

    const current = Array.isArray(labHistoryByStyle[styleId]) ? labHistoryByStyle[styleId] : []

    labHistoryByStyle[styleId] = [res, ...current.filter(item => item.task_run_id !== res.task_run_id)].slice(0, 8)

    if (res.generated?.url)
      snackbar.success('Đã tạo ảnh thử DNA thành công và lưu vào Media.')
    else if (res.warning)
      snackbar.warning(res.warning)
  } catch (err) {
    if (err?.name === 'AbortError')
      return

    labRunning.value = false
    labError.value = resolveApiErrorMessage(err, 'Không thể đọc trạng thái Phòng thử DNA.')
  }
}

/**
 * CHỨC NĂNG: Gửi kịch bản thử DNA sang API & bắt đầu polling kết quả.
 */
async function handleTriggerLab() {
  if (!canRunLab.value || !props.styleItem?.id)
    return

  stopLabPolling()

  const styleId = props.styleItem.id

  labRunning.value = true
  labStatus.value = 'queued'
  labError.value = ''
  labWarning.value = ''
  labLiveTraces.value = []
  labResult.value = null
  expandedTraceKeys.value = []

  const payload = {
    subject: labForm.subject.trim(),
    aspect_ratio: labForm.aspectRatio,
    use_reference: hasReferenceImage.value ? Boolean(labForm.useReference) : false,
  }

  if (labForm.instructions.trim())
    payload.instructions = labForm.instructions.trim()
  if (labForm.shotCode)
    payload.shot_code = labForm.shotCode
  if (labForm.aiModelId)
    payload.ai_model_id = labForm.aiModelId

  try {
    const dispatched = await store.runDnaLab(styleId, payload)

    taskCenterStore.startPolling(4000, false)
    labTaskRunId.value = dispatched.task_run_id || ''
    labStatus.value = dispatched.status || 'queued'

    if (dispatched.task_run_id)
      scheduleLabPoll(dispatched.task_run_id, styleId, 0)
    else
      labRunning.value = false
  } catch (err) {
    labRunning.value = false
    labStatus.value = 'failed'
    labError.value = resolveApiErrorMessage(err, 'Không thể khởi chạy Phòng thử DNA.')
  }
}

/**
 * CHỨC NĂNG: Chọn lại một lượt chạy từ lịch sử phiên để xem đối chiếu.
 */
function selectHistoryRun(item) {
  labResult.value = item
  labError.value = item?.error_message || ''
  labWarning.value = item?.warning || ''
  syncDefaultExpandedTraces(item?.tool_traces)
}

/**
 * CHỨC NĂNG: Tự mở chi tiết các bước lỗi trong nhật ký để dễ quan sát.
 */
function syncDefaultExpandedTraces(traces) {
  if (!Array.isArray(traces)) {
    expandedTraceKeys.value = []

    return
  }

  const keys = []

  traces.forEach((trace, idx) => {
    if (trace && trace.status !== 'ok')
      keys.push(`step-${trace.step || idx + 1}`)
  })
  expandedTraceKeys.value = keys
}

/**
 * CHỨC NĂNG: Bật/tắt xem chi tiết payload gửi và phản hồi của 1 bước Agent.
 */
function toggleTraceStep(key) {
  if (expandedTraceKeys.value.includes(key))
    expandedTraceKeys.value = expandedTraceKeys.value.filter(k => k !== key)
  else
    expandedTraceKeys.value = [...expandedTraceKeys.value, key]
}

/**
 * CHỨC NĂNG: Kiểm tra bước nhật ký có đang mở rộng hay không.
 */
function isTraceExpanded(key) {
  return expandedTraceKeys.value.includes(key)
}

/**
 * CHỨC NĂNG: Mở tất cả hoặc thu gọn toàn bộ chi tiết các bước nhật ký.
 */
function toggleExpandAllTraces() {
  if (allTracesExpanded.value)
    expandedTraceKeys.value = []
  else
    expandedTraceKeys.value = [...allTraceKeys.value]
}

/**
 * CHỨC NĂNG: Meta hiển thị trạng thái cho từng bước gọi tool của Agent.
 */
function traceStatusMeta(status) {
  if (status === 'ok')
    return { label: 'Thành công', color: 'success', icon: 'tabler-check' }
  if (status === 'denied')
    return { label: 'Từ chối quyền', color: 'warning', icon: 'tabler-lock' }
  if (status === 'loop_blocked')
    return { label: 'Chặn lặp lỗi', color: 'warning', icon: 'tabler-repeat-off' }
  if (status === 'error')
    return { label: 'Lỗi thực thi', color: 'error', icon: 'tabler-alert-triangle' }

  return { label: status || 'Không rõ', color: 'secondary', icon: 'tabler-dots' }
}

/**
 * CHỨC NĂNG: Định dạng thời lượng mili-giây sang chuỗi ngắn gọn.
 */
function formatDuration(ms) {
  const num = Number(ms)
  if (!Number.isFinite(num) || num < 0)
    return ''

  if (num < 1000)
    return `${Math.round(num)}ms`

  return `${(num / 1000).toFixed(1)}s`
}

/**
 * CHỨC NĂNG: Định dạng mốc thời gian ISO sang HH:mm:ss.
 */
function formatTraceTime(iso) {
  if (!iso)
    return ''

  const date = new Date(iso)
  if (Number.isNaN(date.getTime()))
    return ''

  return date.toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit', second: '2-digit' })
}

/**
 * CHỨC NĂNG: Format JSON gọn gàng phục vụ hiển thị trong nhật ký tương tác.
 */
function formatTracePayload(value) {
  if (value === null || value === undefined)
    return ''

  if (typeof value === 'string')
    return value

  try {
    return JSON.stringify(value, null, 2)
  } catch {
    return String(value)
  }
}

/**
 * CHỨC NĂNG: Kiểm tra bước trace có tham số đầu vào hay không.
 */
function hasTraceArgs(trace) {
  return Boolean(trace?.arguments && typeof trace.arguments === 'object' && Object.keys(trace.arguments).length > 0)
}

/**
 * CHỨC NĂNG: Nhãn hiển thị thân thiện cho từng tool trong trace Agent.
 */
function toolLabel(toolKey) {
  return TOOL_LABEL_MAP[toolKey] || toolKey
}

/**
 * CHỨC NĂNG: Sao chép văn bản vào clipboard và báo snackbar.
 */
async function copyText(text, label = 'Prompt') {
  const clean = String(text || '').trim()
  if (!clean)
    return

  try {
    await navigator.clipboard.writeText(clean)
    snackbar.success(`Đã sao chép ${label} vào bộ nhớ tạm.`)
  } catch {
    snackbar.warning('Trình duyệt không cho phép sao chép tự động.')
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1440"
    width="95vw"
    scrollable
    :persistent="labRunning"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      v-if="styleItem"
      close-label="Đóng chi tiết Visual Style"
      :close-disabled="labRunning"
      @close="requestClose"
    >
      <!-- Header cố định chuẩn AppDialogLayout -->
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              :color="styleItem.accentColor || 'primary'"
              variant="tonal"
              size="44"
              rounded
            >
              <VIcon
                :icon="styleItem.icon || 'tabler-photo-spark'"
                size="22"
              />
            </VAvatar>
          </template>

          <template #title>
            <div class="d-flex align-center flex-wrap gap-2">
              <span class="text-h5 font-weight-medium">
                {{ styleItem.name }}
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
                v{{ styleItem.version }}
              </VChip>
            </div>
          </template>

          <template #subtitle>
            <div class="mt-1">
              <div class="text-body-2 text-medium-emphasis">
                <span v-if="styleItem.slug">Slug: {{ styleItem.slug }}</span>
                <span v-else>Chưa có slug</span>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                Cập nhật: {{ styleItem.updatedAt }}
              </div>
            </div>
          </template>

          <template
            v-if="styleItem.analysisModel"
            #append
          >
            <VChip
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-cpu"
              class="me-4"
            >
              {{ styleItem.analysisModel }}
            </VChip>
          </template>
        </VCardItem>
      </template>

      <!-- Body cuộn duy nhất: chia 2 cột tỷ lệ 3 / 9 -->
      <VCardText class="pa-6">
        <VRow>
          <!-- CỘT TRÁI (3/12): Ảnh thumbnail + 5 vùng DNA thị giác -->
          <VCol
            cols="12"
            lg="3"
          >
            <div class="dna-sidebar d-flex flex-column gap-4">
              <!-- Ảnh thumbnail tham chiếu -->
              <div class="border rounded overflow-hidden">
                <VImg
                  v-if="styleItem.thumbnailUrl"
                  :src="styleItem.thumbnailUrl"
                  :alt="styleItem.name"
                  :aspect-ratio="1"
                  cover
                />
                <div
                  v-else
                  class="detail-thumb-placeholder d-flex flex-column align-center justify-center gap-2 text-medium-emphasis"
                >
                  <VIcon
                    icon="tabler-photo-off"
                    size="32"
                  />
                  <span class="text-caption">Chưa gắn ảnh tham chiếu</span>
                </div>
              </div>

              <!-- 5 Vùng DNA thị giác -->
              <div>
                <div class="d-flex align-center gap-2 mb-3">
                  <VIcon
                    icon="tabler-dna"
                    size="18"
                    color="primary"
                  />
                  <span class="text-subtitle-1 font-weight-medium">
                    5 Vùng DNA thị giác
                  </span>
                </div>

                <div class="d-flex flex-column gap-3">
                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      1. {{ sectionLabel('composition', 'Bố cục mặc định') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.composition.label }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      2. {{ sectionLabel('camera', 'Ống kính & Chất ảnh') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.camera.summaryLabel }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      3. {{ sectionLabel('lighting', 'Ánh sáng') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.lighting.summaryLabel }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      4. {{ sectionLabel('environment', 'Bối cảnh') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.environment.settingLabel }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      5. {{ sectionLabel('color_mood', 'Màu sắc & Hơi hướng ảnh') }}
                    </div>
                    <div
                      v-if="styleItem.dna.colorMood.paletteHex.length"
                      class="d-flex flex-wrap align-center gap-2 mb-2"
                    >
                      <span
                        v-for="hex in styleItem.dna.colorMood.paletteHex"
                        :key="hex"
                        class="d-inline-flex align-center gap-1 text-caption"
                      >
                        <span
                          class="detail-swatch"
                          :style="{ backgroundColor: hex }"
                        />
                        {{ hex }}
                      </span>
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.colorMood.moodLabel }}
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </VCol>

          <!-- CỘT PHẢI (9/12): 2 tab Thông tin & Phòng thử DNA -->
          <VCol
            cols="12"
            lg="9"
          >
            <VTabs
              v-model="activeTab"
              class="mb-5"
            >
              <VTab
                value="info"
                prepend-icon="tabler-info-circle"
              >
                Thông tin
              </VTab>
              <VTab
                value="lab"
                prepend-icon="tabler-flask"
              >
                Phòng thử DNA
              </VTab>
            </VTabs>

            <VWindow v-model="activeTab">
              <!-- TAB 1: THÔNG TIN -->
              <VWindowItem value="info">
                <VAlert
                  v-if="styleItem.status === 'failed' && styleItem.lastError"
                  type="error"
                  variant="tonal"
                  class="mb-5"
                >
                  <div class="text-body-2 font-weight-medium mb-1">
                    Lần giải mã gần nhất thất bại
                  </div>
                  <div class="text-body-2">
                    {{ styleItem.lastError }}
                  </div>
                </VAlert>

                <!-- 1. Mô tả & Phân loại -->
                <div class="border rounded pa-4 mb-5">
                  <div class="text-subtitle-1 font-weight-medium mb-2">
                    Tổng quan phong cách
                  </div>
                  <div class="text-body-1 mb-3">
                    {{ styleItem.description }}
                  </div>
                  <div
                    v-if="styleItem.aspectRatios.length || categoriesList.length || tagsList.length"
                    class="d-flex flex-wrap gap-2"
                  >
                    <VChip
                      v-for="ratio in styleItem.aspectRatios"
                      :key="ratio"
                      size="small"
                      variant="tonal"
                      color="primary"
                    >
                      {{ ratio }}
                    </VChip>
                    <VChip
                      v-for="cat in categoriesList"
                      :key="`cat-${cat}`"
                      size="small"
                      variant="tonal"
                      color="secondary"
                      prepend-icon="tabler-folder"
                    >
                      {{ cat }}
                    </VChip>
                    <VChip
                      v-for="tag in tagsList"
                      :key="`tag-${tag}`"
                      size="small"
                      variant="tonal"
                      color="secondary"
                    >
                      #{{ tag }}
                    </VChip>
                  </div>
                </div>

                <!-- 2. Quy tắc chủ thể & Loại trừ -->
                <div class="border rounded pa-4 mb-5">
                  <div class="text-subtitle-1 font-weight-medium mb-3">
                    Quy tắc chủ thể &amp; Loại trừ
                  </div>

                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <div class="text-caption text-info font-weight-medium mb-2">
                        Yếu tố cần bảo toàn
                      </div>
                      <div
                        v-if="styleItem.dna.subjectRules.preserve.length"
                        class="d-flex flex-wrap gap-2 mb-3"
                      >
                        <VChip
                          v-for="rule in styleItem.dna.subjectRules.preserve"
                          :key="`p-${rule}`"
                          size="small"
                          color="info"
                          variant="tonal"
                        >
                          {{ rule }}
                        </VChip>
                      </div>
                      <div
                        v-else
                        class="text-body-2 text-medium-emphasis mb-3"
                      >
                        Chưa thiết lập quy tắc bảo toàn.
                      </div>
                    </VCol>

                    <VCol
                      cols="12"
                      md="6"
                    >
                      <div class="text-caption text-error font-weight-medium mb-2">
                        Yếu tố cấm xuất hiện
                      </div>
                      <div
                        v-if="styleItem.dna.subjectRules.forbidden.length"
                        class="d-flex flex-wrap gap-2 mb-3"
                      >
                        <VChip
                          v-for="rule in styleItem.dna.subjectRules.forbidden"
                          :key="`f-${rule}`"
                          size="small"
                          color="error"
                          variant="tonal"
                        >
                          {{ rule }}
                        </VChip>
                      </div>
                      <div
                        v-else
                        class="text-body-2 text-medium-emphasis mb-3"
                      >
                        Chưa thiết lập quy tắc cấm xuất hiện.
                      </div>
                    </VCol>
                  </VRow>

                  <VDivider class="my-3" />

                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <div class="text-caption text-medium-emphasis mb-1">
                        Ràng buộc chất ảnh tổng thể
                      </div>
                      <div class="text-body-2">
                        {{ styleItem.dna.styleConstraints || 'Chưa thiết lập ràng buộc bổ sung.' }}
                      </div>
                    </VCol>

                    <VCol
                      cols="12"
                      md="6"
                    >
                      <div class="text-caption text-medium-emphasis mb-1">
                        Negative Prompt mặc định
                      </div>
                      <div class="text-body-2 text-medium-emphasis">
                        {{ styleItem.negativePrompt || 'Chưa thiết lập Negative Prompt riêng.' }}
                      </div>
                    </VCol>
                  </VRow>
                </div>

                <!-- 3. Prompt tham chiếu (nếu hồ sơ đã có) -->
                <div
                  v-if="styleItem.compiledPromptPreview"
                  class="border rounded pa-4"
                >
                  <div class="d-flex align-center justify-space-between gap-2 mb-2">
                    <span class="text-subtitle-1 font-weight-medium">
                      Prompt tham chiếu
                    </span>
                    <VBtn
                      size="small"
                      variant="tonal"
                      color="primary"
                      prepend-icon="tabler-copy"
                      @click="copyText(styleItem.compiledPromptPreview, 'Prompt tham chiếu')"
                    >
                      Sao chép
                    </VBtn>
                  </div>
                  <div class="text-body-2 prompt-block">
                    {{ styleItem.compiledPromptPreview }}
                  </div>
                </div>
              </VWindowItem>

              <!-- TAB 2: PHÒNG THỬ DNA -->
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
                  <VCol
                    cols="12"
                    md="5"
                  >
                    <div class="border rounded pa-5 h-100">
                      <div class="text-subtitle-1 font-weight-medium mb-1">
                        Thiết lập kịch bản thử nghiệm
                      </div>
                      <div class="text-body-2 text-medium-emphasis mb-4">
                        Nhập chủ thể bất kỳ để kiểm chứng DNA 5 phân vùng ở cột trái
                      </div>

                      <div class="mb-3">
                        <div class="text-caption text-medium-emphasis mb-2">
                          Gợi ý chủ thể thử nhanh:
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                          <VChip
                            v-for="preset in SUBJECT_PRESETS"
                            :key="preset"
                            size="small"
                            variant="tonal"
                            color="primary"
                            class="cursor-pointer"
                            :disabled="labRunning || !isUsable"
                            @click="labForm.subject = preset"
                          >
                            {{ preset }}
                          </VChip>
                        </div>
                      </div>

                      <AppTextarea
                        v-model="labForm.subject"
                        label="Chủ thể muốn tạo ảnh *"
                        placeholder="Mô tả chủ thể, hành động hoặc cảnh vật bạn muốn áp phong cách DNA này..."
                        rows="3"
                        :disabled="!isUsable || labRunning"
                        class="mb-4"
                      />

                      <VRow class="mb-1">
                        <VCol
                          cols="12"
                          sm="6"
                        >
                          <AppSelect
                            v-model="labForm.aspectRatio"
                            label="Tỷ lệ khung hình"
                            :items="aspectRatioItems"
                            :disabled="!isUsable || labRunning"
                          />
                        </VCol>
                        <VCol
                          cols="12"
                          sm="6"
                        >
                          <AppSelect
                            v-model="labForm.aiModelId"
                            label="Model sinh ảnh"
                            placeholder="Mặc định hệ thống"
                            :items="imageModelItems"
                            clearable
                            :disabled="!isUsable || labRunning"
                          />
                        </VCol>
                      </VRow>

                      <AppSelect
                        v-if="shotItems.length"
                        v-model="labForm.shotCode"
                        label="Góc chụp theo kênh (tùy chọn)"
                        placeholder="Để Agent tự chọn phù hợp"
                        :items="shotItems"
                        clearable
                        :disabled="!isUsable || labRunning"
                        class="mb-4"
                      />

                      <div class="mb-4">
                        <VSwitch
                          v-model="labForm.useReference"
                          label="Giữ ảnh tham chiếu mẫu khi sinh ảnh"
                          color="primary"
                          density="compact"
                          hide-details
                          :disabled="!isUsable || labRunning || !hasReferenceImage"
                        />
                        <div class="text-caption text-medium-emphasis mt-1">
                          {{ hasReferenceImage ? 'Bật để AI tham khảo bố cục/ánh sáng trực tiếp từ ảnh mẫu.' : 'Hồ sơ chưa gắn ảnh tham chiếu — Agent sẽ chỉ dùng DNA văn bản.' }}
                        </div>
                      </div>

                      <AppTextarea
                        v-model="labForm.instructions"
                        label="Chỉ dẫn bổ sung (tùy chọn)"
                        placeholder="Ví dụ: nhấn ánh sáng ven vàng ấm, thêm khoảng trống bên phải..."
                        rows="2"
                        :disabled="!isUsable || labRunning"
                        class="mb-5"
                      />

                      <div class="d-flex flex-wrap gap-3">
                        <VBtn
                          color="primary"
                          variant="flat"
                          prepend-icon="tabler-sparkles"
                          :loading="labRunning"
                          :disabled="!canRunLab"
                          @click="handleTriggerLab"
                        >
                          Sinh ảnh thử DNA
                        </VBtn>
                        <VBtn
                          variant="tonal"
                          color="secondary"
                          prepend-icon="tabler-copy"
                          :disabled="!labBriefPreview"
                          @click="copyText(labBriefPreview, 'Yêu cầu thử DNA')"
                        >
                          Chép kịch bản
                        </VBtn>
                      </div>
                    </div>
                  </VCol>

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
                          <VChip
                            v-if="labRunning"
                            size="x-small"
                            color="warning"
                            variant="tonal"
                          >
                            {{ labStatus === 'running' ? 'Agent đang xử lý' : 'Đang trong hàng đợi' }}
                          </VChip>
                          <VChip
                            v-else-if="activeGenerated"
                            size="x-small"
                            color="success"
                            variant="tonal"
                          >
                            Media #{{ activeGenerated.media_asset_id }}
                          </VChip>
                        </div>
                        <div class="text-body-2 text-medium-emphasis">
                          Agent <code>visual_style.art_director</code> đọc DNA của <strong>{{ styleItem.name }}</strong> để tạo ảnh lưu vào thư viện Media
                        </div>
                      </div>

                      <!-- Trạng thái lỗi hoặc cảnh báo -->
                      <VAlert
                        v-if="labError"
                        type="error"
                        variant="tonal"
                      >
                        {{ labError }}
                      </VAlert>

                      <VAlert
                        v-else-if="labWarning"
                        type="warning"
                        variant="tonal"
                      >
                        {{ labWarning }}
                      </VAlert>

                      <!-- Trạng thái đang chạy bất đồng bộ -->
                      <div
                        v-if="labRunning"
                        class="border rounded pa-6 text-center bg-var-theme-background"
                      >
                        <VProgressLinear
                          indeterminate
                          color="primary"
                          class="mb-4"
                        />
                        <div class="text-body-1 font-weight-medium mb-1">
                          AI Agent đang biên soạn prompt &amp; sinh ảnh thử DNA...
                        </div>
                        <div class="text-body-2 text-medium-emphasis">
                          {{ labStatus === 'running' ? 'Đang gọi tool đọc DNA và sinh ảnh trên CoreAi.' : 'Đang chờ queue worker ai-agent tiếp nhận.' }}
                        </div>
                      </div>

                      <!-- Kết quả ảnh đã sinh -->
                      <div
                        v-else-if="activeGenerated && activeGenerated.url"
                        class="d-flex flex-column gap-3"
                      >
                        <div class="border rounded overflow-hidden bg-var-theme-background text-center">
                          <VImg
                            :src="activeGenerated.url"
                            :alt="activeGenerated.title || styleItem.name"
                            max-height="420"
                            contain
                          />
                        </div>

                        <div class="d-flex flex-wrap align-center justify-space-between gap-2">
                          <div class="d-flex flex-wrap gap-2">
                            <VChip
                              v-if="activeGenerated.aspect_ratio"
                              size="x-small"
                              color="primary"
                              variant="tonal"
                            >
                              {{ activeGenerated.aspect_ratio }}
                            </VChip>
                            <VChip
                              v-if="activeGenerated.model"
                              size="x-small"
                              color="info"
                              variant="tonal"
                            >
                              {{ activeGenerated.model }}
                            </VChip>
                            <VChip
                              v-if="activeGenerated.folder"
                              size="x-small"
                              color="secondary"
                              variant="tonal"
                              prepend-icon="tabler-folder"
                            >
                              {{ activeGenerated.folder }}
                            </VChip>
                          </div>
                          <div class="d-flex flex-wrap gap-2">
                            <VBtn
                              size="small"
                              variant="tonal"
                              color="secondary"
                              prepend-icon="tabler-copy"
                              @click="copyText(activeGenerated.url, 'URL ảnh')"
                            >
                              Chép URL
                            </VBtn>
                            <VBtn
                              size="small"
                              variant="tonal"
                              color="primary"
                              prepend-icon="tabler-external-link"
                              :href="activeGenerated.url"
                              target="_blank"
                              rel="noopener noreferrer"
                            >
                              Mở ảnh gốc
                            </VBtn>
                          </div>
                        </div>

                        <div
                          v-if="activeGenerated.compiled_prompt"
                          class="border rounded pa-3"
                        >
                          <div class="d-flex align-center justify-space-between gap-2 mb-1">
                            <div class="d-flex align-center flex-wrap gap-2">
                              <span class="text-caption text-medium-emphasis font-weight-medium">
                                Prompt tiếng Anh đầy đủ gửi Model sinh ảnh:
                              </span>
                              <VChip
                                size="x-small"
                                variant="tonal"
                                color="secondary"
                              >
                                {{ activeGenerated.compiled_prompt.length }} ký tự
                              </VChip>
                            </div>
                            <VBtn
                              size="x-small"
                              variant="text"
                              color="primary"
                              prepend-icon="tabler-copy"
                              @click="copyText(activeGenerated.compiled_prompt, 'Prompt sinh ảnh')"
                            >
                              Sao chép
                            </VBtn>
                          </div>
                          <div class="text-body-2 prompt-block">
                            {{ activeGenerated.compiled_prompt }}
                          </div>
                          <div
                            v-if="activeGenerated.negative_prompt"
                            class="mt-3 pt-2 border-t"
                          >
                            <div class="text-caption text-error font-weight-medium mb-1">
                              Negative Prompt gửi kèm:
                            </div>
                            <div class="text-caption text-medium-emphasis prompt-block">
                              {{ activeGenerated.negative_prompt }}
                            </div>
                          </div>
                        </div>
                      </div>

                      <!-- Trạng thái chưa chạy -->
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
                            icon="tabler-photo-spark"
                            size="28"
                          />
                        </VAvatar>
                        <div class="text-body-1 font-weight-medium mb-1">
                          Sẵn sàng chạy thử DNA
                        </div>
                        <div class="text-body-2 text-medium-emphasis">
                          Nhập chủ thể ở khung bên trái rồi bấm <strong>Sinh ảnh thử DNA</strong> để kiểm thử phong cách này.
                        </div>
                      </div>

                      <!-- Tóm tắt kịch bản đang soạn -->
                      <div
                        v-if="labBriefPreview && !activeGenerated && !labRunning && !hasLabActivity"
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
                        v-if="currentStyleHistory.length > 1"
                        class="border rounded pa-3"
                      >
                        <div class="text-caption text-medium-emphasis font-weight-medium mb-2">
                          Lịch sử thử trong phiên ({{ currentStyleHistory.length }}):
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                          <div
                            v-for="item in currentStyleHistory"
                            :key="item.task_run_id"
                            class="lab-history-thumb rounded border overflow-hidden cursor-pointer"
                            :class="{ 'border-primary border-2': labResult?.task_run_id === item.task_run_id }"
                            :title="item.subject || ''"
                            @click="selectHistoryRun(item)"
                          >
                            <VImg
                              v-if="item.generated?.thumb_url || item.generated?.url"
                              :src="item.generated.thumb_url || item.generated.url"
                              width="64"
                              height="64"
                              cover
                            />
                            <div
                              v-else
                              class="d-flex align-center justify-center text-caption text-medium-emphasis"
                              style="inline-size: 64px; block-size: 64px;"
                            >
                              <VIcon
                                icon="tabler-photo-off"
                                size="18"
                              />
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
                  </VCol>
                </VRow>

                <!-- NHẬT KÝ TƯƠNG TÁC AI AGENT CHI TIẾT -->
                <div
                  v-if="hasLabActivity"
                  class="border rounded pa-5 mt-5"
                >
                  <div class="d-flex flex-wrap align-center justify-space-between gap-3 mb-4">
                    <div>
                      <div class="d-flex align-center gap-2">
                        <VIcon
                          icon="tabler-robot"
                          size="20"
                          color="primary"
                        />
                        <span class="text-subtitle-1 font-weight-medium">
                          Nhật ký tương tác AI Agent
                        </span>
                        <VChip
                          size="x-small"
                          variant="tonal"
                          color="secondary"
                        >
                          {{ labResult?.agent_code || 'visual_style.art_director' }}
                        </VChip>
                      </div>
                      <div class="text-caption text-medium-emphasis mt-1">
                        Theo dõi từng bước Agent đọc DNA, gửi tham số công cụ và nhận phản hồi từ hệ thống
                      </div>
                    </div>

                    <div class="d-flex flex-wrap align-center gap-2">
                      <VChip
                        v-if="labResult?.agent_model"
                        size="small"
                        variant="tonal"
                        color="info"
                        prepend-icon="tabler-brain"
                      >
                        {{ labResult.agent_provider ? `${labResult.agent_provider} / ${labResult.agent_model}` : labResult.agent_model }}
                      </VChip>
                      <VChip
                        v-if="labResult?.duration_ms !== null && labResult?.duration_ms !== undefined"
                        size="small"
                        variant="tonal"
                        color="secondary"
                        prepend-icon="tabler-clock"
                      >
                        {{ formatDuration(labResult.duration_ms) }}
                      </VChip>
                      <VChip
                        v-if="labResult?.usage"
                        size="small"
                        variant="tonal"
                        color="primary"
                        prepend-icon="tabler-coins"
                      >
                        {{ labResult.usage.input_units + labResult.usage.output_units }} tokens
                      </VChip>
                      <VBtn
                        v-if="allTraceKeys.length"
                        size="small"
                        variant="tonal"
                        color="secondary"
                        :prepend-icon="allTracesExpanded ? 'tabler-fold-up' : 'tabler-fold-down'"
                        @click="toggleExpandAllTraces"
                      >
                        {{ allTracesExpanded ? 'Thu gọn tất cả' : 'Mở tất cả chi tiết' }}
                      </VBtn>
                    </div>
                  </div>

                  <VTimeline
                    side="end"
                    density="compact"
                    align="start"
                    truncate-line="both"
                    class="agent-trace-timeline"
                  >
                    <!-- Bước mở đầu: Hệ thống gửi brief tới Agent -->
                    <VTimelineItem
                      dot-color="primary"
                      size="small"
                      icon="tabler-send"
                    >
                      <div class="border rounded pa-3 bg-var-theme-background mb-2">
                        <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-1">
                          <div class="d-flex align-center flex-wrap gap-2">
                            <span class="text-body-2 font-weight-medium">
                              Yêu cầu gửi tới AI Agent
                            </span>
                            <VChip
                              size="x-small"
                              variant="tonal"
                              color="primary"
                            >
                              Đầu vào
                            </VChip>
                          </div>
                          <div class="d-flex align-center gap-2">
                            <span
                              v-if="labResult?.started_at"
                              class="text-caption text-medium-emphasis"
                            >
                              {{ formatTraceTime(labResult.started_at) }}
                            </span>
                            <VBtn
                              v-if="labResult?.input_prompt || labBriefPreview"
                              size="x-small"
                              variant="text"
                              color="primary"
                              :prepend-icon="isTraceExpanded('input') ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                              @click="toggleTraceStep('input')"
                            >
                              {{ isTraceExpanded('input') ? 'Ẩn prompt gửi' : 'Xem prompt gửi' }}
                            </VBtn>
                          </div>
                        </div>

                        <div class="text-body-2 text-medium-emphasis">
                          Chủ thể: <strong>{{ labResult?.subject || labForm.subject }}</strong>
                          · Tỷ lệ <strong>{{ labResult?.aspect_ratio || labForm.aspectRatio }}</strong>
                          · Ảnh tham chiếu: <strong>{{ (labResult ? labResult.use_reference : (hasReferenceImage && labForm.useReference)) ? 'Có' : 'Không' }}</strong>
                        </div>

                        <div
                          v-if="isTraceExpanded('input') && (labResult?.input_prompt || labBriefPreview)"
                          class="mt-3 pt-3 border-t"
                        >
                          <div class="d-flex align-center justify-space-between mb-1">
                            <span class="text-caption text-medium-emphasis font-weight-medium">
                              Nội dung chỉ dẫn gửi Agent:
                            </span>
                            <VBtn
                              size="x-small"
                              variant="text"
                              color="primary"
                              prepend-icon="tabler-copy"
                              @click="copyText(labResult?.input_prompt || labBriefPreview, 'Prompt gửi Agent')"
                            >
                              Sao chép
                            </VBtn>
                          </div>
                          <pre class="trace-code-block text-caption pa-3 rounded border">{{ labResult?.input_prompt || labBriefPreview }}</pre>
                        </div>
                      </div>
                    </VTimelineItem>

                    <!-- Các bước gọi Tool của AI Agent -->
                    <VTimelineItem
                      v-for="(trace, idx) in activeTraces"
                      :key="`${trace.tool_key}-${idx}`"
                      :dot-color="traceStatusMeta(trace.status).color"
                      size="small"
                      :icon="traceStatusMeta(trace.status).icon"
                    >
                      <div class="border rounded pa-3 mb-2">
                        <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-1">
                          <div class="d-flex align-center flex-wrap gap-2">
                            <span class="text-body-2 font-weight-medium">
                              Bước {{ trace.step || idx + 1 }}: {{ toolLabel(trace.tool_key) }}
                            </span>
                            <code class="text-caption px-1 rounded bg-var-theme-background">{{ trace.tool_key }}</code>
                            <VChip
                              size="x-small"
                              variant="tonal"
                              :color="traceStatusMeta(trace.status).color"
                            >
                              {{ traceStatusMeta(trace.status).label }}
                            </VChip>
                          </div>

                          <div class="d-flex align-center gap-2">
                            <span
                              v-if="trace.latency_ms !== undefined"
                              class="text-caption text-medium-emphasis"
                            >
                              {{ formatDuration(trace.latency_ms) }}
                            </span>
                            <span
                              v-if="trace.at"
                              class="text-caption text-medium-emphasis"
                            >
                              {{ formatTraceTime(trace.at) }}
                            </span>
                            <VBtn
                              v-if="hasTraceArgs(trace) || trace.result_data || trace.result_preview || trace.error"
                              size="x-small"
                              variant="text"
                              color="primary"
                              :prepend-icon="isTraceExpanded(`step-${trace.step || idx + 1}`) ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                              @click="toggleTraceStep(`step-${trace.step || idx + 1}`)"
                            >
                              {{ isTraceExpanded(`step-${trace.step || idx + 1}`) ? 'Thu gọn' : 'Chi tiết gửi/nhận' }}
                            </VBtn>
                          </div>
                        </div>

                        <div
                          v-if="trace.summary"
                          class="text-body-2"
                          :class="trace.status === 'ok' ? 'text-medium-emphasis' : 'text-error'"
                        >
                          {{ trace.summary }}
                        </div>

                        <!-- Chi tiết tương tác 2 chiều của bước -->
                        <div
                          v-if="isTraceExpanded(`step-${trace.step || idx + 1}`)"
                          class="mt-3 pt-3 border-t"
                        >
                          <VRow>
                            <VCol
                              v-if="hasTraceArgs(trace)"
                              cols="12"
                              :md="trace.result_data || trace.result_preview || trace.error ? 6 : 12"
                            >
                              <div class="d-flex align-center justify-space-between mb-1">
                                <span class="text-caption font-weight-medium text-primary">
                                  AI Agent gửi vào Tool (Arguments)
                                </span>
                                <VBtn
                                  size="x-small"
                                  variant="text"
                                  color="secondary"
                                  prepend-icon="tabler-copy"
                                  @click="copyText(formatTracePayload(trace.arguments), 'Arguments')"
                                >
                                  Chép
                                </VBtn>
                              </div>
                              <pre class="trace-code-block text-caption pa-3 rounded border">{{ formatTracePayload(trace.arguments) }}</pre>
                            </VCol>

                            <VCol
                              v-if="trace.error || trace.result_data || trace.result_preview"
                              cols="12"
                              :md="hasTraceArgs(trace) ? 6 : 12"
                            >
                              <div class="d-flex align-center justify-space-between mb-1">
                                <span
                                  class="text-caption font-weight-medium"
                                  :class="trace.error ? 'text-error' : 'text-success'"
                                >
                                  {{ trace.error ? 'Lỗi trả về cho AI Agent' : 'Hệ thống trả về cho AI Agent' }}
                                </span>
                                <VBtn
                                  size="x-small"
                                  variant="text"
                                  color="secondary"
                                  prepend-icon="tabler-copy"
                                  @click="copyText(trace.error || formatTracePayload(trace.result_data || trace.result_preview), 'Kết quả Tool')"
                                >
                                  Chép
                                </VBtn>
                              </div>
                              <VAlert
                                v-if="trace.error"
                                type="error"
                                variant="tonal"
                                density="compact"
                              >
                                {{ trace.error }}
                              </VAlert>
                              <pre
                                v-else
                                class="trace-code-block text-caption pa-3 rounded border"
                              >{{ formatTracePayload(trace.result_data || trace.result_preview) }}</pre>
                            </VCol>
                          </VRow>
                        </div>
                      </div>
                    </VTimelineItem>

                    <!-- Bước đang chờ khi job còn chạy -->
                    <VTimelineItem
                      v-if="labRunning"
                      dot-color="warning"
                      size="small"
                      icon="tabler-loader-2"
                    >
                      <div class="border rounded pa-3 bg-var-theme-background d-flex align-center gap-3">
                        <VProgressCircular
                          indeterminate
                          size="18"
                          width="2"
                          color="warning"
                        />
                        <span class="text-body-2 text-medium-emphasis">
                          {{ labStatus === 'running' ? 'AI Agent đang suy luận và gọi công cụ tiếp theo...' : 'Đang chờ queue worker ai-agent bắt đầu xử lý...' }}
                        </span>
                      </div>
                    </VTimelineItem>

                    <!-- Bước kết thúc: Phản hồi cuối của Agent hoặc lỗi -->
                    <VTimelineItem
                      v-if="!labRunning && (labResult?.output_text || labError)"
                      :dot-color="labError ? 'error' : 'success'"
                      size="small"
                      :icon="labError ? 'tabler-alert-circle' : 'tabler-message-check'"
                    >
                      <div class="border rounded pa-3 bg-var-theme-background">
                        <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-1">
                          <span class="text-body-2 font-weight-medium">
                            {{ labError ? 'Phiên chạy kết thúc với lỗi' : 'Phản hồi tổng kết từ AI Agent' }}
                          </span>
                          <span
                            v-if="labResult?.completed_at"
                            class="text-caption text-medium-emphasis"
                          >
                            {{ formatTraceTime(labResult.completed_at) }}
                          </span>
                        </div>
                        <VAlert
                          v-if="labError"
                          type="error"
                          variant="tonal"
                          density="compact"
                          class="mt-2"
                        >
                          {{ labError }}
                        </VAlert>
                        <div
                          v-else
                          class="text-body-2 prompt-block text-medium-emphasis"
                        >
                          {{ labResult.output_text }}
                        </div>
                      </div>
                    </VTimelineItem>
                  </VTimeline>
                </div>
              </VWindowItem>
            </VWindow>
          </VCol>
        </VRow>
      </VCardText>

      <!-- Footer cố định chuẩn AppDialogLayout -->
      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="labRunning"
            @click="requestClose"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-pencil"
            :disabled="labRunning"
            @click="emit('edit', styleItem)"
          >
            Chỉnh sửa hồ sơ
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.dna-sidebar {
  position: sticky;
  inset-block-start: 0;
}

.detail-thumb-placeholder {
  aspect-ratio: 1;
}

.detail-swatch {
  display: inline-block;
  inline-size: 14px;
  block-size: 14px;
  border-radius: 50%;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.prompt-block {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.trace-code-block {
  margin: 0;
  background-color: rgba(var(--v-theme-on-surface), 0.03);
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  max-block-size: 240px;
  overflow-y: auto;
}

.agent-trace-timeline :deep(.v-timeline-item__body) {
  inline-size: 100%;
}
</style>
