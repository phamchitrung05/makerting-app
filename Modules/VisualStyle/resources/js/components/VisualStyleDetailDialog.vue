<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết hồ sơ Visual Style kèm Phòng thử DNA.
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout`
  (`docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §2, §3.5, §4):
  - Rộng `max-width="1440"`, Header cố định + nút đóng nổi `DialogCloseBtn`,
  Body cuộn duy nhất, Footer cố định.
  - Bố cục 2 cột tỷ lệ 3 / 9:
  + Cột trái (`lg="3"`): Ảnh tham chiếu + 5 phân vùng DNA thị giác xếp gọn.
  + Cột phải (`lg="9"`): 2 tab chuyển đổi mượt:
  1. Tab **Thông tin**: Mô tả tổng quan, danh mục/thẻ, danh sách toàn bộ
  Định dạng theo kênh (shots), Quy tắc chủ thể, Negative Prompt và
  Prompt 7 lớp tham chiếu.
  2. Tab **Thử DNA**: Phòng thử nghiệm rộng rãi chia 2 khung (nhập chủ thể/
  định dạng bên trái — xem ảnh sinh thật & 7 lớp Prompt bên phải).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - requestClose(): Đóng dialog khi không đang sinh ảnh.
  - resetAfterLeave(): Dọn state Phòng thử DNA và đặt lại tab sau khi đóng.
  - stopPolling(): Hủy timer & AbortController polling sinh ảnh.
  - selectShotForLab(): Chọn nhanh 1 định dạng kênh ở tab Thông tin và chuyển sang tab Thử DNA.
  - handlePreviewPrompt(): Gọi API biên dịch trước Prompt 7 lớp (tức thì).
  - handleGenerateImage(): Gọi API sinh ảnh thử 202 và bắt đầu poll kết quả.
  - pollGenerationStatus(): Poll định kỳ tới khi job sinh ảnh hoàn tất hoặc lỗi.
  - copyText(): Sao chép chuỗi prompt vào clipboard kèm snackbar phản hồi.
  - Computed: statusMeta, isUsable, shotsList, shotOptions, aspectRatioItems, canRunLab, activeLayers.
  - Watcher: Đồng bộ shot & tỷ lệ mặc định khi đổi styleItem hoặc đổi shotId.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `styleItem` (Object card đã map), `dnaFields`, `aspectRatios`.
  - OUTPUT: Emit `update:modelValue`, `edit(styleItem)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, reactive, ref, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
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
    default: () => ['16:9', '9:16', '1:1', '4:5'],
  },
})

const emit = defineEmits(['edit'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useVisualStyleStore()
const labFormId = useId()

const POLL_INTERVAL_MS = 2000
const POLL_MAX_ATTEMPTS = 90

const STATUS_META_MAP = {
  active: { label: 'Hoạt động', color: 'success' },
  analyzed: { label: 'Đã giải mã', color: 'info' },
  analyzing: { label: 'Đang giải mã', color: 'warning' },
  draft: { label: 'Nháp', color: 'secondary' },
  archived: { label: 'Lưu trữ', color: 'secondary' },
  failed: { label: 'Thất bại', color: 'error' },
}

const LAYER_LABELS = {
  '1_subject_identity': 'Lớp 1 — Chủ thể & Ý đồ',
  '2_style_dna': 'Lớp 2 — 5 Phân vùng DNA',
  '3_category_adaptation': 'Lớp 3 — Ngữ cảnh phân loại',
  '4_shot_recipe': 'Lớp 4 — Định dạng kênh (Shot)',
  '5_user_instructions': 'Lớp 5 — Chỉ dẫn bổ sung',
  '6_preservation_constraint': 'Lớp 6 — Quy tắc bảo toàn & Ảnh mẫu',
  '7_negative_layer': 'Lớp 7 — Loại trừ & Tỷ lệ khung hình',
}

const SUBJECT_PRESETS = [
  'Quán cà phê hiện đại bên phố lúc hoàng hôn',
  'Sản phẩm chai thủy tinh đặt trên mặt bàn đá tự nhiên',
  'Chuyên gia công nghệ thuyết trình trên sân khấu hiện đại',
]

const activeTab = ref('info') // 'info' | 'lab'

const labForm = reactive({
  subject: '',
  shotId: null,
  aspectRatio: '16:9',
  instructions: '',
})

const previewingPrompt = ref(false)
const generating = ref(false)
const labError = ref('')
const compiledPreview = ref(null)
const activeGenerated = ref(null)
const sessionHistory = ref([])
const showPromptLayers = ref(true)

let pollTimer = null
let pollController = null

const statusMeta = computed(() => {
  return STATUS_META_MAP[props.styleItem?.status] || { label: 'Nháp', color: 'secondary' }
})

const isUsable = computed(() => {
  const status = props.styleItem?.status
  const enabled = props.styleItem?._raw?.is_enabled !== false

  return ['analyzed', 'active'].includes(status) && enabled
})

const shotsList = computed(() => {
  return Array.isArray(props.styleItem?.shots) ? props.styleItem.shots : []
})

const shotOptions = computed(() => {
  const base = [{ title: 'Mặc định theo DNA gốc (không áp định dạng)', value: null }]

  return [
    ...base,
    ...shotsList.value.map(shot => ({
      title: `${shot.name} (${shot.suggested_aspect_ratio || '16:9'})`,
      value: shot.id,
    })),
  ]
})

const aspectRatioItems = computed(() => {
  const list = Array.isArray(props.aspectRatios) && props.aspectRatios.length
    ? props.aspectRatios
    : ['16:9', '9:16', '1:1', '4:5']

  return list.map(ratio => ({ title: ratio, value: ratio }))
})

const canRunLab = computed(() => {
  return Boolean(
    props.styleItem?.id
    && isUsable.value
    && labForm.subject.trim().length >= 3
    && !generating.value,
  )
})

const activeLayers = computed(() => {
  const layers = activeGenerated.value?.layers || compiledPreview.value?.layers || null
  if (!layers || typeof layers !== 'object')
    return []

  return Object.entries(layers)
    .filter(([, value]) => typeof value === 'string' && value.trim().length > 0)
    .map(([key, value]) => ({
      key,
      label: LAYER_LABELS[key] || key,
      value,
    }))
})

const sectionLabel = (section, fallback) => dnaSectionLabel(props.dnaFields, section, fallback)

/**
 * =====================================================================
 * CHỨC NĂNG: Hủy timer và AbortController polling sinh ảnh hiện tại
 * =====================================================================
 * INPUT: không.
 * OUTPUT: void.
 * SIDE EFFECT: Dừng polling, giải phóng AbortController.
 * =====================================================================
 */
function stopPolling() {
  if (pollTimer) {
    clearTimeout(pollTimer)
    pollTimer = null
  }
  if (pollController) {
    pollController.abort()
    pollController = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Yêu cầu đóng dialog (khóa đóng khi đang chờ sinh ảnh AI)
 * =====================================================================
 * INPUT: không.
 * OUTPUT: void.
 * =====================================================================
 */
function requestClose() {
  if (!generating.value)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Dọn dẹp state Phòng thử DNA và đặt lại tab sau khi đóng xong
 * =====================================================================
 * INPUT: không.
 * OUTPUT: void.
 * SIDE EFFECT: Reset form thử nghiệm, kết quả, lịch sử phiên và dừng poll.
 * =====================================================================
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  stopPolling()
  activeTab.value = 'info'
  labForm.subject = ''
  labForm.instructions = ''
  labForm.shotId = null
  labForm.aspectRatio = '16:9'
  previewingPrompt.value = false
  generating.value = false
  labError.value = ''
  compiledPreview.value = null
  activeGenerated.value = null
  sessionHistory.value = []
  showPromptLayers.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Khởi tạo giá trị định dạng & tỷ lệ mặc định theo styleItem
 * =====================================================================
 * INPUT: item (Object|null).
 * OUTPUT: void.
 * =====================================================================
 */
function initLabDefaults(item) {
  stopPolling()
  activeTab.value = 'info'
  generating.value = false
  labError.value = ''
  compiledPreview.value = null
  activeGenerated.value = null
  sessionHistory.value = []
  showPromptLayers.value = true

  const shots = Array.isArray(item?.shots) ? item.shots : []
  const defaultShot = shots.find(s => s?.is_active !== false) || shots[0] || null

  labForm.shotId = defaultShot?.id ?? null
  labForm.aspectRatio = defaultShot?.suggested_aspect_ratio || '16:9'
}

watch(() => props.styleItem?.id, (newId, oldId) => {
  if (newId && newId !== oldId)
    initLabDefaults(props.styleItem)
}, { immediate: true })

watch(() => labForm.shotId, shotId => {
  if (!shotId)
    return

  const found = shotsList.value.find(shot => shot.id === shotId)
  if (found?.suggested_aspect_ratio)
    labForm.aspectRatio = found.suggested_aspect_ratio
})

/**
 * =====================================================================
 * CHỨC NĂNG: Chọn nhanh 1 định dạng kênh ở tab Thông tin và mở tab Thử DNA
 * =====================================================================
 * INPUT: shot (Object VisualStyleShot).
 * OUTPUT: void.
 * =====================================================================
 */
function selectShotForLab(shot) {
  if (!shot?.id)
    return

  labForm.shotId = shot.id
  if (shot.suggested_aspect_ratio)
    labForm.aspectRatio = shot.suggested_aspect_ratio
  activeTab.value = 'lab'
  snackbar.info(`Đã nạp định dạng "${shot.name}" (${shot.suggested_aspect_ratio || '16:9'}) sang Phòng thử DNA.`)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tạo payload gửi API preview-prompt / generate
 * =====================================================================
 * INPUT: không (đọc labForm).
 * OUTPUT: Object payload chuẩn GenerateDnaImageRequest.
 * =====================================================================
 */
function buildLabPayload() {
  const selectedShot = shotsList.value.find(s => s.id === labForm.shotId) || null
  const validPurposes = ['thumbnail', 'hero', 'b_roll', 'portrait']

  const purpose = selectedShot && validPurposes.includes(selectedShot.code)
    ? selectedShot.code
    : undefined

  return {
    subject: labForm.subject.trim(),
    shot_id: labForm.shotId || undefined,
    aspect_ratio: labForm.aspectRatio || undefined,
    instructions: labForm.instructions.trim() || undefined,
    purpose,
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Biên dịch trước Prompt 7 lớp từ Backend (không gọi AI)
 * =====================================================================
 * INPUT: không.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi POST /styles/{id}/preview-prompt, cập nhật compiledPreview.
 * =====================================================================
 */
async function handlePreviewPrompt() {
  if (!canRunLab.value || previewingPrompt.value)
    return

  labError.value = ''
  previewingPrompt.value = true
  try {
    const res = await store.previewPrompt(props.styleItem.id, buildLabPayload())

    compiledPreview.value = res
    showPromptLayers.value = true
  } catch (err) {
    labError.value = firstErrorMessage(err) || 'Không thể biên dịch trước Prompt 7 lớp.'
    snackbar.error(labError.value)
  } finally {
    previewingPrompt.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Poll định kỳ GET /styles/generations/{taskRunId} tới khi xong
 * =====================================================================
 * INPUT: runId (string UUID), attempt (number).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật activeGenerated, sessionHistory hoặc labError.
 * =====================================================================
 */
async function pollGenerationStatus(runId, attempt = 0) {
  if (!pollController || pollController.signal.aborted)
    return

  try {
    const res = await store.fetchGenerationStatus(runId, { signal: pollController.signal })
    if (!pollController || pollController.signal.aborted)
      return

    if (res?.status === 'completed' && res?.result) {
      generating.value = false
      labError.value = ''
      stopPolling()

      const entry = {
        id: runId,
        mediaAssetId: res.result.media_asset_id,
        previewUrl: res.result.preview_url,
        promptUsed: res.result.prompt_used,
        aspectRatio: res.result.aspect_ratio,
        aiRunId: res.result.ai_run_id,
        model: res.model || '',
        provider: res.provider || '',
        layers: res.layers || null,
        subject: labForm.subject.trim(),
      }

      activeGenerated.value = entry
      sessionHistory.value = [entry, ...sessionHistory.value].slice(0, 8)
      snackbar.success(`Đã sinh ảnh thử thành công và lưu vào Thư viện Media (#${entry.mediaAssetId}).`)

      return
    }

    if (res?.status === 'failed' || res?.status === 'cancelled') {
      generating.value = false
      labError.value = res?.error_message || 'Sinh ảnh thử thất bại. Vui lòng kiểm tra cấu hình model sinh ảnh AI và thử lại.'
      stopPolling()
      snackbar.error(labError.value)

      return
    }

    if (attempt + 1 >= POLL_MAX_ATTEMPTS) {
      generating.value = false
      labError.value = 'Quá thời gian chờ sinh ảnh thử. Bạn có thể kiểm tra tiến độ ở Tác vụ hệ thống hoặc thử lại.'
      stopPolling()
      snackbar.warning(labError.value)

      return
    }

    pollTimer = setTimeout(() => {
      pollGenerationStatus(runId, attempt + 1)
    }, POLL_INTERVAL_MS)
  } catch (err) {
    if (err?.name === 'AbortError' || pollController?.signal.aborted)
      return

    generating.value = false
    labError.value = firstErrorMessage(err) || 'Mất kết nối khi theo dõi tiến độ sinh ảnh thử.'
    stopPolling()
    snackbar.error(labError.value)
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đẩy yêu cầu sinh ảnh thử từ DNA lên queue `ai-media` (202)
 * =====================================================================
 * INPUT: không.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi POST /styles/{id}/generate và khởi chạy polling.
 * =====================================================================
 */
async function handleGenerateImage() {
  if (!canRunLab.value)
    return

  stopPolling()
  labError.value = ''
  generating.value = true

  try {
    const res = await store.generateImage(props.styleItem.id, buildLabPayload())
    const runId = String(res?.task_run_id || '')
    if (!runId)
      throw new Error('Không nhận được mã phiên sinh ảnh từ máy chủ.')

    snackbar.info('Đã đưa yêu cầu sinh ảnh thử vào hàng đợi xử lý nền.')

    pollController = new AbortController()
    pollTimer = setTimeout(() => {
      pollGenerationStatus(runId, 0)
    }, POLL_INTERVAL_MS)
  } catch (err) {
    generating.value = false
    labError.value = firstErrorMessage(err) || 'Không thể khởi chạy sinh ảnh thử từ DNA.'
    snackbar.error(labError.value)
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Quy đổi chuỗi tỷ lệ 'W:H' thành giá trị số cho VImg
 * =====================================================================
 * INPUT: ratio (string).
 * OUTPUT: number.
 * =====================================================================
 */
function ratioToNumber(ratio) {
  const [w, h] = String(ratio || '16:9').split(':').map(Number)
  if (!w || !h)
    return 16 / 9

  return w / h
}

/**
 * =====================================================================
 * CHỨC NĂNG: Sao chép văn bản vào clipboard và báo snackbar
 * =====================================================================
 * INPUT: text (string), label (string).
 * OUTPUT: Promise<void>.
 * =====================================================================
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

onBeforeUnmount(() => {
  stopPolling()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1440"
    width="95vw"
    scrollable
    :persistent="generating"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      v-if="styleItem"
      :close-disabled="generating"
      close-label="Đóng chi tiết Visual Style"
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
              <span class="text-subtitle-1 font-weight-medium">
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
            <div class="text-body-2 text-medium-emphasis">
              Độ tin cậy {{ styleItem.confidence }}% • {{ styleItem.shotsCount }} định dạng theo kênh
              <span v-if="styleItem.analysisModel"> • Model giải mã: {{ styleItem.analysisModel }}</span>
            </div>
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
                      5. {{ sectionLabel('color_mood', 'Màu sắc') }}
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

          <!-- CỘT PHẢI (9/12): Tab Thông tin & Tab Thử DNA -->
          <VCol
            cols="12"
            lg="9"
          >
            <VTabs
              v-model="activeTab"
              color="primary"
              class="mb-4"
            >
              <VTab value="info">
                <VIcon
                  icon="tabler-info-circle"
                  size="18"
                  class="me-2"
                />
                Thông tin
              </VTab>
              <VTab value="lab">
                <VIcon
                  icon="tabler-flask"
                  size="18"
                  class="me-2"
                />
                Thử DNA
                <VChip
                  v-if="sessionHistory.length"
                  size="x-small"
                  variant="tonal"
                  color="primary"
                  class="ms-2"
                >
                  {{ sessionHistory.length }}
                </VChip>
              </VTab>
            </VTabs>

            <VDivider class="mb-5" />

            <VWindow
              v-model="activeTab"
              class="disable-tab-transition"
            >
              <!-- TAB 1: THÔNG TIN HỒ SƠ -->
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
                  <div class="text-caption text-medium-emphasis mb-3">
                    <span v-if="styleItem.slug">Slug: {{ styleItem.slug }} • </span>
                    Cập nhật: {{ styleItem.updatedAt }}
                  </div>
                  <div class="d-flex flex-wrap gap-2">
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
                      v-for="tag in styleItem.taxonomyTags"
                      :key="tag"
                      size="small"
                      variant="tonal"
                      color="secondary"
                    >
                      #{{ tag }}
                    </VChip>
                  </div>
                </div>

                <!-- 2. Định dạng theo kênh (Shots) -->
                <div class="mb-5">
                  <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
                    <div class="d-flex align-center gap-2">
                      <VIcon
                        icon="tabler-frame"
                        size="18"
                        color="primary"
                      />
                      <span class="text-subtitle-1 font-weight-medium">
                        Định dạng theo kênh ({{ shotsList.length }})
                      </span>
                    </div>
                    <span class="text-caption text-medium-emphasis">
                      Bấm "Thử ngay" để nạp định dạng sang tab Thử DNA
                    </span>
                  </div>

                  <VRow v-if="shotsList.length">
                    <VCol
                      v-for="shot in shotsList"
                      :key="shot.id || shot.code"
                      cols="12"
                      md="6"
                    >
                      <div
                        class="border rounded pa-3 h-100 d-flex align-center justify-space-between gap-3 shot-row"
                        :class="{ 'shot-row--active': labForm.shotId === shot.id }"
                        @click="selectShotForLab(shot)"
                      >
                        <div class="min-w-0">
                          <div class="d-flex align-center flex-wrap gap-2">
                            <span class="text-body-2 font-weight-medium">
                              {{ shot.name }}
                            </span>
                            <VChip
                              size="x-small"
                              variant="tonal"
                              color="primary"
                            >
                              {{ shot.suggested_aspect_ratio || '16:9' }}
                            </VChip>
                            <VChip
                              size="x-small"
                              variant="tonal"
                              color="secondary"
                            >
                              {{ shot.code }}
                            </VChip>
                          </div>
                          <div
                            v-if="shot.prompt_suffix || shot.description"
                            class="text-caption text-medium-emphasis mt-1"
                          >
                            {{ shot.prompt_suffix || shot.description }}
                          </div>
                        </div>

                        <VBtn
                          size="small"
                          variant="tonal"
                          color="primary"
                          class="flex-shrink-0"
                          @click.stop="selectShotForLab(shot)"
                        >
                          Thử ngay
                        </VBtn>
                      </div>
                    </VCol>
                  </VRow>

                  <div
                    v-else
                    class="border rounded pa-3 text-body-2 text-medium-emphasis"
                  >
                    Chưa cấu hình định dạng kênh riêng — Phòng thử DNA sẽ áp dụng trực tiếp DNA gốc.
                  </div>
                </div>

                <!-- 3. Quy tắc chủ thể & Loại trừ -->
                <div class="border rounded pa-4 mb-5">
                  <div class="text-subtitle-1 font-weight-medium mb-3">
                    Quy tắc chủ thể &amp; Loại trừ
                  </div>

                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <div class="text-caption text-success font-weight-medium mb-2">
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
                          color="success"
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

                <!-- 4. Prompt 7 lớp tham chiếu -->
                <div class="border rounded pa-4">
                  <div class="d-flex align-center justify-space-between gap-2 mb-2">
                    <span class="text-subtitle-1 font-weight-medium">
                      Prompt 7 lớp tham chiếu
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
                  Hồ sơ cần ở trạng thái <strong>Đã giải mã</strong> hoặc <strong>Hoạt động</strong> để chạy Phòng thử DNA.
                </VAlert>

                <VRow>
                  <!-- Khung nhập cấu hình thử nghiệm (5/12 của cột phải) -->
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

                      <VForm
                        :id="labFormId"
                        @submit.prevent="handleGenerateImage"
                      >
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
                          rows="4"
                          :disabled="!isUsable || generating"
                          class="mb-4"
                        />

                        <AppSelect
                          v-model="labForm.shotId"
                          label="Định dạng kênh"
                          :items="shotOptions"
                          :disabled="!isUsable || generating"
                          class="mb-4"
                        />

                        <AppSelect
                          v-model="labForm.aspectRatio"
                          label="Tỷ lệ khung hình"
                          :items="aspectRatioItems"
                          :disabled="!isUsable || generating"
                          class="mb-4"
                        />

                        <AppTextField
                          v-model="labForm.instructions"
                          label="Chỉ dẫn bổ sung (tùy chọn)"
                          placeholder="Ví dụ: đặt chủ thể lệch phải, chừa khoảng trống chèn chữ..."
                          :disabled="!isUsable || generating"
                          class="mb-5"
                        />

                        <div class="d-flex flex-wrap gap-3">
                          <VBtn
                            variant="tonal"
                            color="secondary"
                            prepend-icon="tabler-code"
                            :loading="previewingPrompt"
                            :disabled="!canRunLab"
                            @click="handlePreviewPrompt"
                          >
                            Xem Prompt 7 lớp
                          </VBtn>

                          <VBtn
                            type="submit"
                            :form="labFormId"
                            variant="flat"
                            color="primary"
                            prepend-icon="tabler-sparkles"
                            :loading="generating"
                            :disabled="!canRunLab"
                          >
                            Sinh ảnh thử
                          </VBtn>
                        </div>
                      </VForm>
                    </div>
                  </VCol>

                  <!-- Khung hiển thị kết quả ảnh sinh & 7 lớp Prompt (7/12 của cột phải) -->
                  <VCol
                    cols="12"
                    md="7"
                  >
                    <div class="border rounded pa-5 h-100 d-flex flex-column gap-4">
                      <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                        <div>
                          <div class="text-subtitle-1 font-weight-medium">
                            Kết quả Phòng thử DNA
                          </div>
                          <div class="text-caption text-medium-emphasis">
                            Ảnh sinh thử được lưu tự động vào Thư viện Media (thư mục visual-styles/generated)
                          </div>
                        </div>
                      </div>

                      <!-- Đang sinh ảnh -->
                      <VAlert
                        v-if="generating"
                        type="info"
                        variant="tonal"
                      >
                        <div class="d-flex align-center gap-3">
                          <VProgressCircular
                            indeterminate
                            size="22"
                            width="2"
                            color="info"
                          />
                          <div>
                            <div class="text-body-2 font-weight-medium">
                              Đang sinh ảnh thử trên hàng đợi nền…
                            </div>
                            <div class="text-caption">
                              Hệ thống đang gửi Prompt 7 lớp và ảnh tham chiếu tới model sinh ảnh AI.
                            </div>
                          </div>
                        </div>
                      </VAlert>

                      <!-- Lỗi Phòng thử -->
                      <VAlert
                        v-if="labError"
                        type="error"
                        variant="tonal"
                      >
                        {{ labError }}
                      </VAlert>

                      <!-- Kết quả ảnh đã sinh -->
                      <div
                        v-if="activeGenerated"
                        class="border rounded pa-4"
                      >
                        <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
                          <div class="d-flex align-center gap-2">
                            <span class="text-body-1 font-weight-medium">
                              Ảnh sinh thử #{{ activeGenerated.mediaAssetId }}
                            </span>
                            <VChip
                              size="x-small"
                              variant="tonal"
                              color="primary"
                            >
                              {{ activeGenerated.aspectRatio }}
                            </VChip>
                            <VChip
                              v-if="activeGenerated.model"
                              size="x-small"
                              variant="tonal"
                              color="secondary"
                            >
                              {{ activeGenerated.model }}
                            </VChip>
                          </div>

                          <div class="d-flex gap-2">
                            <VBtn
                              v-if="activeGenerated.previewUrl"
                              size="small"
                              variant="tonal"
                              color="primary"
                              prepend-icon="tabler-external-link"
                              :href="activeGenerated.previewUrl"
                              target="_blank"
                              rel="noopener noreferrer"
                            >
                              Mở ảnh gốc
                            </VBtn>
                            <VBtn
                              size="small"
                              variant="tonal"
                              color="secondary"
                              prepend-icon="tabler-copy"
                              @click="copyText(activeGenerated.promptUsed, 'Prompt đã sinh ảnh')"
                            >
                              Copy prompt
                            </VBtn>
                          </div>
                        </div>

                        <VImg
                          v-if="activeGenerated.previewUrl"
                          :src="activeGenerated.previewUrl"
                          :alt="activeGenerated.subject"
                          :aspect-ratio="ratioToNumber(activeGenerated.aspectRatio)"
                          cover
                          class="rounded mb-3"
                        />

                        <div class="text-body-2 text-medium-emphasis">
                          Chủ thể: {{ activeGenerated.subject }}
                        </div>

                        <!-- Lịch sử ảnh thử trong phiên -->
                        <div
                          v-if="sessionHistory.length > 1"
                          class="mt-4 pt-3 border-t"
                        >
                          <div class="text-caption text-medium-emphasis mb-2">
                            Lịch sử ảnh thử trong phiên ({{ sessionHistory.length }}):
                          </div>
                          <div class="d-flex flex-wrap gap-2">
                            <div
                              v-for="hist in sessionHistory"
                              :key="hist.id"
                              class="history-thumb rounded overflow-hidden cursor-pointer"
                              :class="{ 'history-thumb--active': activeGenerated.id === hist.id }"
                              @click="activeGenerated = hist"
                            >
                              <VImg
                                :src="hist.previewUrl"
                                :alt="hist.subject"
                                :aspect-ratio="1"
                                cover
                              />
                            </div>
                          </div>
                        </div>
                      </div>

                      <!-- Khối xem 7 lớp Prompt đã biên dịch -->
                      <div
                        v-if="activeLayers.length"
                        class="border rounded pa-4"
                      >
                        <div class="d-flex align-center justify-space-between gap-2 mb-3">
                          <span class="text-subtitle-1 font-weight-medium">
                            Prompt 7 lớp đã biên dịch ({{ activeGenerated?.aspectRatio || compiledPreview?.aspect_ratio }})
                          </span>
                          <div class="d-flex align-center gap-1">
                            <VBtn
                              size="small"
                              variant="tonal"
                              color="primary"
                              prepend-icon="tabler-copy"
                              @click="copyText(activeGenerated?.promptUsed || compiledPreview?.prompt, 'Prompt 7 lớp')"
                            >
                              Sao chép
                            </VBtn>
                            <VBtn
                              size="small"
                              variant="text"
                              color="secondary"
                              :icon="showPromptLayers ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                              @click="showPromptLayers = !showPromptLayers"
                            />
                          </div>
                        </div>

                        <div
                          v-if="showPromptLayers"
                          class="d-flex flex-column gap-2"
                        >
                          <div
                            v-for="layer in activeLayers"
                            :key="layer.key"
                            class="border rounded pa-3"
                          >
                            <div class="text-caption text-primary font-weight-medium mb-1">
                              {{ layer.label }}
                            </div>
                            <div class="text-body-2 prompt-block">
                              {{ layer.value }}
                            </div>
                          </div>
                        </div>
                      </div>

                      <!-- Trạng thái trống trước khi chạy thử -->
                      <div
                        v-if="!generating && !activeGenerated && !activeLayers.length && !labError"
                        class="flex-grow-1 d-flex flex-column align-center justify-center text-center py-10 text-medium-emphasis"
                      >
                        <VAvatar
                          color="primary"
                          variant="tonal"
                          size="56"
                          class="mb-4"
                        >
                          <VIcon
                            icon="tabler-flask"
                            size="28"
                          />
                        </VAvatar>
                        <div class="text-subtitle-1 font-weight-medium text-high-emphasis mb-1">
                          Sẵn sàng thử nghiệm DNA
                        </div>
                        <div class="text-body-2">
                          Chọn chủ thể ở khung bên trái rồi bấm <strong>Xem Prompt 7 lớp</strong> để kiểm tra câu lệnh ghép, hoặc bấm <strong>Sinh ảnh thử</strong> để tạo ảnh thực tế.
                        </div>
                      </div>
                    </div>
                  </VCol>
                </VRow>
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
            :disabled="generating"
            @click="requestClose"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-pencil"
            :disabled="generating"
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

.shot-row {
  cursor: pointer;
  transition: box-shadow 0.15s ease, background-color 0.15s ease;
}

.shot-row:hover {
  box-shadow: inset 0 0 0 1px rgb(var(--v-theme-primary));
}

.shot-row--active {
  box-shadow: inset 0 0 0 1px rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.06);
}

.prompt-block {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.history-thumb {
  inline-size: 64px;
  block-size: 64px;
  border: 2px solid transparent;
}

.history-thumb--active {
  border-color: rgb(var(--v-theme-primary));
}
</style>
