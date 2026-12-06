<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chính trang danh sách Visual Style (DNA ảnh) nối API thật.
  =====================================================================

  Hiển thị và quản lý danh sách hồ sơ Visual Style nạp trực tiếp từ Backend
  `/v1/admin/visual-style/styles` & `/v1/admin/visual-style/styles/options`:
  - Page Header chuẩn Vuexy kèm nút CTA Tạo Visual Style.
  - Hàng 4 thẻ KPI tổng quan và số lượng từng tab trạng thái từ `status_counts` server.
  - Bộ lọc server-side: tab trạng thái, tìm kiếm (debounce 350ms), tỷ lệ khung hình,
  nhóm ánh sáng (đọc động từ `config/dna_field.php`) và sắp xếp.
  - Lưới 6 cột thẻ `VisualDnaCard` kèm skeleton khi tải, trạng thái lỗi/rỗng và
  `TablePagination` server-side.
  - Hộp thoại xem chi tiết 5 phân vùng DNA + quy tắc chủ thể + shots + tóm tắt DNA,
  cùng thao tác thật: Nhân bản (`POST /styles`), Lưu trữ/Khôi phục (`PUT /styles/{id}`)
  và Xóa (`DELETE /styles/{id}` có hộp thoại xác nhận).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - mapStyleToCard(): Chuyển VisualStyleResource sang model hiển thị cho Card & Preview.
  - loadStyles(): Gọi API danh sách có AbortController hủy request cũ.
  - resetFilters(): Đưa toàn bộ bộ lọc và trang hiện tại về mặc định.
  - openPreview(): Mở hộp thoại xem chi tiết 5 phân vùng DNA của thẻ được chọn.
  - handleDuplicate(): Nhân bản hồ sơ thành bản nháp mới qua `POST /styles`.
  - handleToggleArchive(): Chuyển đổi lưu trữ / khôi phục qua `PUT /styles/{id}`.
  - openDeleteDialog() & confirmDelete(): Xác nhận và xóa hồ sơ qua `DELETE /styles/{id}`.
  - goToCreate(): Điều hướng sang trang tạo mới `admin-visual-style-visual-styles-create`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/visual-style/visual-styles/list`, state `useVisualStyleStore`.
  - OUTPUT: Render hoàn chỉnh trang quản lý Visual Styles nối API thật.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import VisualDnaCard from '../components/VisualDnaCard.vue'
import VisualStyleDetailDialog from '../components/VisualStyleDetailDialog.vue'
import { useVisualStyleStore } from '../stores/visualStyle'
import {
  buildClientPromptPreview,
  confidenceToPercent,
  dnaFieldOptions,
  dnaValueLabel,
  hasCoreDnaValues,
  serializeDnaForApi,
} from '../utils/visualDna'

const router = useRouter()
const snackbar = useSnackbar()
const store = useVisualStyleStore()

const selectedStatus = ref('all')
const searchQuery = ref('')
const selectedRatio = ref(null)
const selectedLighting = ref(null)
const sortBy = ref('newest')
const page = ref(1)
const itemsPerPage = ref(12)

const initialLoaded = ref(false)
const loadError = ref('')
const actionBusyId = ref(null)

const previewDialog = ref(false)
const activePreviewItem = ref(null)

const deleteDialog = ref(false)
const deletingItem = ref(null)
const deleting = ref(false)

let listController = null
let searchDebounceTimer = null

const ASPECT_RATIO_LABELS = {
  '1:1': 'Vuông 1:1',
  '4:3': 'Ngang 4:3',
  '3:4': 'Dọc 3:4',
  '16:9': 'Ngang rộng 16:9',
  '9:16': 'Dọc dài 9:16',
}

const sortOptions = [
  { title: 'Mới nhất', value: 'newest' },
  { title: 'Độ tin cậy cao nhất', value: 'confidence' },
  { title: 'Tên A–Z', value: 'name' },
]

const dnaFields = computed(() => store.options?.dna_fields || {})

const rawAspectRatios = computed(() => {
  const fromMedia = store.options?.image_aspect_ratios
  if (Array.isArray(fromMedia) && fromMedia.length)
    return fromMedia.map(item => item.value).filter(Boolean)

  return Array.isArray(store.options?.aspect_ratios) && store.options.aspect_ratios.length
    ? store.options.aspect_ratios
    : ['1:1', '4:3', '3:4', '16:9', '9:16']
})

const aspectRatioOptions = computed(() => {
  const fromMedia = store.options?.image_aspect_ratios
  if (Array.isArray(fromMedia) && fromMedia.length) {
    return fromMedia.map(item => ({
      title: `${item.value} — ${item.label || ASPECT_RATIO_LABELS[item.value] || item.value}`,
      value: item.value,
    }))
  }

  return rawAspectRatios.value.map(ratio => ({
    title: ASPECT_RATIO_LABELS[ratio] || ratio,
    value: ratio,
  }))
})

const lightingOptions = computed(() => dnaFieldOptions(dnaFields.value, 'lighting', 'tone'))

/*
 * CHỨC NĂNG: Định dạng thời gian cập nhật ngắn gọn theo ngôn ngữ Việt.
 * INPUT: isoString (string|null).
 * OUTPUT: string.
 */
function formatUpdatedAt(isoString) {
  if (!isoString)
    return 'Chưa cập nhật'

  const date = new Date(isoString)
  if (Number.isNaN(date.getTime()))
    return 'Chưa cập nhật'

  const now = new Date()
  const isToday = date.toDateString() === now.toDateString()
  if (isToday) {
    return `Hôm nay, ${date.toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })}`
  }

  return date.toLocaleDateString('vi-VN', { day: '2-digit', month: '2-digit', year: 'numeric' })
}

/*
 * CHỨC NĂNG: Chuyển bản ghi API VisualStyleResource thành dữ liệu hiển thị cho VisualDnaCard & Dialog.
 * INPUT: raw (Object từ GET /styles).
 * OUTPUT: Object chuẩn cho Card + giữ nguyên `_raw` cho thao tác API.
 */
function mapStyleToCard(raw) {
  const dna = raw?.dna_json || {}
  const fields = dnaFields.value

  const compositionParts = [
    dnaValueLabel('composition', 'framing_rule', dna.composition?.framing_rule, fields),
    dnaValueLabel('composition', 'camera_angle', dna.composition?.camera_angle, fields),
    dnaValueLabel('composition', 'depth_of_field', dna.composition?.depth_of_field, fields),
    dnaValueLabel('composition', 'negative_space', dna.composition?.negative_space, fields),
  ].filter(Boolean)

  const cameraParts = [
    dnaValueLabel('camera', 'photography_style', dna.camera?.photography_style, fields),
    dnaValueLabel('camera', 'shot_medium', dna.camera?.shot_medium, fields),
    dnaValueLabel('camera', 'lens_type', dna.camera?.lens_type, fields),
    dnaValueLabel('camera', 'perspective', dna.camera?.perspective, fields),
  ].filter(Boolean)

  const lightingParts = [
    dnaValueLabel('lighting', 'tone', dna.lighting?.tone, fields),
    dnaValueLabel('lighting', 'key_light', dna.lighting?.key_light, fields),
    dnaValueLabel('lighting', 'shadow_style', dna.lighting?.shadow_style, fields),
  ].filter(Boolean)

  const environmentParts = [
    dnaValueLabel('environment', 'setting', dna.environment?.setting, fields),
    dnaValueLabel('environment', 'atmosphere', dna.environment?.atmosphere, fields),
    String(dna.environment?.backdrop || '').trim(),
  ].filter(Boolean)

  const colorParts = [
    dnaValueLabel('color_mood', 'color_aesthetic', dna.color_mood?.color_aesthetic, fields),
    dnaValueLabel('color_mood', 'temperature', dna.color_mood?.temperature, fields),
    dnaValueLabel('color_mood', 'contrast', dna.color_mood?.contrast, fields),
    dnaValueLabel('color_mood', 'grade', dna.color_mood?.grade, fields),
  ].filter(Boolean)

  const shots = Array.isArray(raw?.shots) ? raw.shots : []
  const activeShots = shots.filter(s => s?.is_active !== false)
  const ratiosSource = activeShots.length ? activeShots : shots
  const aspectRatios = [...new Set(ratiosSource.map(s => s?.suggested_aspect_ratio).filter(Boolean))]

  const categoryNames = Array.isArray(raw?.categories) ? raw.categories.map(c => c?.name).filter(Boolean) : []
  const tagNames = Array.isArray(raw?.tags) ? raw.tags.map(t => t?.name).filter(Boolean) : []
  const taxonomyTags = [...new Set([...categoryNames, ...tagNames])]

  const refMedia = raw?.reference_media || null
  const thumbnailUrl = refMedia?.conversions?.featured || refMedia?.url || refMedia?.thumb_url || ''

  const toneLabel = dnaValueLabel('lighting', 'tone', dna.lighting?.tone, fields)
  const lensLabel = dnaValueLabel('camera', 'lens_type', dna.camera?.lens_type, fields)
  const angleLabel = dnaValueLabel('composition', 'camera_angle', dna.composition?.camera_angle, fields)

  return {
    id: raw.id,
    name: raw.name || 'Hồ sơ chưa đặt tên',
    slug: raw.slug || '',
    description: raw.description || 'Chưa có mô tả tổng quan phong cách.',
    thumbnailUrl,
    version: Number(raw.version ?? 1),
    status: raw.status || 'draft',
    isEnabled: Boolean(raw.is_enabled ?? true),
    confidence: confidenceToPercent(dna.confidence),
    shotsCount: Number(raw.shots_count ?? shots.length),
    shots,
    aspectRatios,
    categories: categoryNames,
    tags: tagNames,
    taxonomyTags,
    accentColor: raw.status === 'failed' ? 'error' : 'primary',
    icon: 'tabler-photo-spark',
    updatedAt: formatUpdatedAt(raw.updated_at),
    negativePrompt: raw.negative_prompt || '',
    compiledPromptPreview: raw.compiled_prompt_preview
      || buildClientPromptPreview(dna, raw.name, raw.negative_prompt, fields),
    lastError: raw.analysis_meta_json?.last_error || '',
    analysisModel: raw.analysis_meta_json?.model || '',
    dna: {
      composition: {
        label: compositionParts.length ? compositionParts.join(' • ') : 'Chưa thiết lập',
      },
      camera: {
        lensLabel,
        angleLabel,
        summaryLabel: cameraParts.length ? cameraParts.join(' • ') : 'Chưa thiết lập',
      },
      lighting: {
        toneKey: dna.lighting?.tone || '',
        toneLabel,
        summaryLabel: lightingParts.length ? lightingParts.join(' • ') : 'Chưa thiết lập',
      },
      environment: {
        settingLabel: environmentParts.length ? environmentParts.join(' • ') : 'Chưa thiết lập',
      },
      colorMood: {
        moodLabel: colorParts.length ? colorParts.join(' • ') : 'Chưa thiết lập',
        paletteHex: Array.isArray(dna.color_mood?.palette_hex) ? dna.color_mood.palette_hex : [],
      },
      subjectRules: {
        preserve: Array.isArray(dna.subject_rules?.preserve) ? dna.subject_rules.preserve : [],
        forbidden: Array.isArray(dna.subject_rules?.forbidden) ? dna.subject_rules.forbidden : [],
      },
      styleConstraints: String(dna.style_constraints || '').trim(),
    },
    _raw: raw,
  }
}

const styleCards = computed(() => store.items.map(mapStyleToCard))

const statusCounts = computed(() => store.statusCounts)

const hasActiveFilters = computed(() => Boolean(
  selectedStatus.value !== 'all'
  || searchQuery.value.trim()
  || selectedRatio.value
  || selectedLighting.value
  || sortBy.value !== 'newest',
))

/*
 * CHỨC NĂNG: Dữ liệu 4 thẻ KPI tổng quan phía trên danh sách từ statusCounts của server.
 * INPUT: statusCounts.value.
 * OUTPUT: Mảng 4 object KPI { label, value, color, icon }.
 */
const kpiCards = computed(() => [
  {
    label: 'Tổng hồ sơ DNA',
    value: statusCounts.value.all,
    color: 'primary',
    icon: 'tabler-photo-spark',
  },
  {
    label: 'Đang hoạt động',
    value: statusCounts.value.active,
    color: 'success',
    icon: 'tabler-circle-check',
  },
  {
    label: 'Chờ duyệt & Nháp',
    value: statusCounts.value.analyzed + statusCounts.value.pending,
    color: 'warning',
    icon: 'tabler-clock',
  },
  {
    label: 'Đã lưu trữ',
    value: statusCounts.value.archived,
    color: 'secondary',
    icon: 'tabler-archive',
  },
])

const statusTabs = computed(() => [
  { value: 'all', title: 'Tất cả', count: statusCounts.value.all, color: 'primary' },
  { value: 'active', title: 'Hoạt động', count: statusCounts.value.active, color: 'success' },
  { value: 'analyzed', title: 'Đã giải mã', count: statusCounts.value.analyzed, color: 'info' },
  { value: 'pending', title: 'Nháp & Xử lý', count: statusCounts.value.pending, color: 'warning' },
  { value: 'archived', title: 'Lưu trữ', count: statusCounts.value.archived, color: 'secondary' },
])

/*
 * CHỨC NĂNG: Dựng query params sạch để gửi tới GET /v1/admin/visual-style/styles.
 * INPUT: các ref bộ lọc, sắp xếp và phân trang.
 * OUTPUT: Object query params.
 */
function buildQueryParams() {
  const params = {
    page: page.value,
    per_page: itemsPerPage.value,
    sort: sortBy.value,
  }

  if (selectedStatus.value && selectedStatus.value !== 'all')
    params.status = selectedStatus.value
  if (searchQuery.value.trim())
    params.search = searchQuery.value.trim()
  if (selectedRatio.value)
    params.aspect_ratio = selectedRatio.value
  if (selectedLighting.value)
    params.lighting_tone = selectedLighting.value

  return params
}

/*
 * CHỨC NĂNG: Gọi API lấy danh sách Visual Style từ Backend, tự hủy request cũ nếu người dùng đổi filter nhanh.
 * INPUT: không.
 * OUTPUT: Promise<void>.
 */
async function loadStyles() {
  if (listController)
    listController.abort()

  listController = new AbortController()
  loadError.value = ''

  try {
    await store.fetchStyles(buildQueryParams(), { signal: listController.signal })
    initialLoaded.value = true
  } catch (err) {
    if (err?.name === 'AbortError' || listController?.signal.aborted)
      return

    loadError.value = firstErrorMessage(err) || 'Không thể tải danh sách Visual Style. Vui lòng thử lại.'
    initialLoaded.value = true
  }
}

watch([selectedStatus, selectedRatio, selectedLighting, sortBy], () => {
  if (page.value !== 1)
    page.value = 1
  else
    loadStyles()
})

watch(page, () => {
  loadStyles()
})

watch(searchQuery, () => {
  if (searchDebounceTimer)
    clearTimeout(searchDebounceTimer)

  searchDebounceTimer = setTimeout(() => {
    if (page.value !== 1)
      page.value = 1
    else
      loadStyles()
  }, 350)
})

/*
 * CHỨC NĂNG: Đặt lại toàn bộ bộ lọc tìm kiếm về trạng thái mặc định.
 * INPUT: không có tham số.
 * OUTPUT: void.
 */
function resetFilters() {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
    searchDebounceTimer = null
  }
  selectedStatus.value = 'all'
  searchQuery.value = ''
  selectedRatio.value = null
  selectedLighting.value = null
  sortBy.value = 'newest'
  page.value = 1
  loadStyles()
}

/*
 * CHỨC NĂNG: Mở hộp thoại xem trước chi tiết 5 phân vùng DNA của thẻ được chọn.
 * INPUT: item (Object card Visual Style).
 * OUTPUT: void.
 */
function openPreview(item) {
  activePreviewItem.value = item
  previewDialog.value = true
}

/*
 * CHỨC NĂNG: Nhân bản một hồ sơ Visual Style thật vào DB (trạng thái Nháp, slug tự sinh mới).
 * INPUT: item (Object card hồ sơ nguồn).
 * OUTPUT: Promise<void>.
 */
async function handleDuplicate(item) {
  if (actionBusyId.value)
    return

  const raw = item?._raw
  if (!raw)
    return

  actionBusyId.value = item.id
  try {
    const payload = {
      name: `${raw.name} (Bản sao)`,
      description: raw.description || null,
      reference_media_id: raw.reference_media_id || null,
      dna_json: raw.dna_json ? serializeDnaForApi(raw.dna_json) : null,
      negative_prompt: raw.negative_prompt || null,
      status: 'draft',
      is_enabled: true,
      category_ids: Array.isArray(raw.categories) ? raw.categories.map(c => c.id) : [],
      tag_ids: Array.isArray(raw.tags) ? raw.tags.map(t => t.id) : [],
      shots: Array.isArray(raw.shots)
        ? raw.shots.map((shot, idx) => ({
          code: shot.code,
          name: shot.name,
          description: shot.description || null,
          composition_override_json: shot.composition_override_json || null,
          camera_override_json: shot.camera_override_json || null,
          prompt_suffix: shot.prompt_suffix || null,
          suggested_aspect_ratio: shot.suggested_aspect_ratio || '16:9',
          sort_order: shot.sort_order ?? idx * 10,
          is_active: shot.is_active !== false,
        }))
        : [],
    }

    await store.createStyle(payload)
    snackbar.success(`Đã nhân bản hồ sơ "${raw.name}" ở trạng thái Nháp.`)
    await loadStyles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể nhân bản hồ sơ "${raw.name}".`)
  } finally {
    actionBusyId.value = null
  }
}

/*
 * CHỨC NĂNG: Chuyển đổi trạng thái giữa Lưu trữ và Hoạt động/Nháp qua API PUT /styles/{id}.
 * INPUT: item (Object card hồ sơ cần chuyển trạng thái).
 * OUTPUT: Promise<void>.
 */
async function handleToggleArchive(item) {
  if (actionBusyId.value)
    return

  const raw = item?._raw
  if (!raw)
    return

  const isRestoring = raw.status === 'archived'
  const restoredStatus = hasCoreDnaValues(raw.dna_json) ? 'active' : 'draft'
  const nextStatus = isRestoring ? restoredStatus : 'archived'

  actionBusyId.value = item.id
  try {
    await store.updateStyle(item.id, { status: nextStatus })
    snackbar.info(
      nextStatus === 'archived'
        ? `Đã chuyển "${item.name}" vào kho lưu trữ.`
        : (nextStatus === 'active'
          ? `Đã khôi phục "${item.name}" về trạng thái Hoạt động.`
          : `Đã khôi phục "${item.name}" về trạng thái Nháp (hồ sơ chưa có thông số DNA để kích hoạt).`),
    )
    if (activePreviewItem.value?.id === item.id)
      previewDialog.value = false
    await loadStyles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể cập nhật trạng thái cho "${item.name}".`)
  } finally {
    actionBusyId.value = null
  }
}

/*
 * CHỨC NĂNG: Mở hộp thoại xác nhận trước khi xóa vĩnh viễn hồ sơ Visual Style.
 * INPUT: item (Object card hồ sơ cần xóa).
 * OUTPUT: void.
 */
function openDeleteDialog(item) {
  deletingItem.value = item
  deleteDialog.value = true
}

/*
 * CHỨC NĂNG: Đóng dialog xác nhận xóa nếu không đang gọi API.
 * INPUT: không.
 * OUTPUT: void.
 */
function closeDeleteDialog() {
  if (!deleting.value)
    deleteDialog.value = false
}

/*
 * CHỨC NĂNG: Dọn dữ liệu mục đang xóa sau khi hiệu ứng đóng dialog hoàn tất.
 * INPUT: không.
 * OUTPUT: void.
 */
function resetDeleteAfterLeave() {
  if (!deleteDialog.value)
    deletingItem.value = null
}

/*
 * CHỨC NĂNG: Gọi API DELETE /styles/{id} sau khi người dùng xác nhận xóa.
 * INPUT: không.
 * OUTPUT: Promise<void>.
 */
async function confirmDelete() {
  const target = deletingItem.value
  if (!target || deleting.value)
    return

  deleting.value = true
  try {
    await store.deleteStyle(target.id)
    deleteDialog.value = false

    if (activePreviewItem.value?.id === target.id)
      previewDialog.value = false

    snackbar.success(`Đã xóa hồ sơ "${target.name}".`)

    if (store.items.length === 0 && page.value > 1)
      page.value -= 1
    else
      await loadStyles()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể xóa hồ sơ "${target.name}".`)
  } finally {
    deleting.value = false
  }
}

/*
 * CHỨC NĂNG: Điều hướng tới trang tạo mới Visual Style.
 * INPUT: không.
 * OUTPUT: Promise điều hướng qua Vue Router.
 */
function goToCreate() {
  router.push({ name: 'admin-visual-style-visual-styles-create' })
}

/*
 * CHỨC NĂNG: Điều hướng tới trang chỉnh sửa hồ sơ Visual Style theo ID.
 * INPUT: item (Object card hồ sơ).
 * OUTPUT: void.
 */
function handleEditStyle(item) {
  const id = item?.id || item?._raw?.id
  if (!id)
    return

  previewDialog.value = false
  router.push({
    name: 'admin-visual-style-visual-styles-edit-id',
    params: { id: String(id) },
  })
}

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions(),
    loadStyles(),
  ])
})

onBeforeUnmount(() => {
  if (listController)
    listController.abort()
  if (searchDebounceTimer)
    clearTimeout(searchDebounceTimer)
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Visual Styles
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý hồ sơ DNA phong cách thị giác 5 phân vùng phục vụ phân tích ảnh và điều phối sinh ảnh qua AI Agent
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="store.loading && initialLoaded"
          @click="loadStyles"
        >
          Làm mới
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate"
        >
          Tạo Visual Style
        </VBtn>
      </div>
    </div>

    <!-- 4 KPI Cards -->
    <VRow class="mb-6">
      <VCol
        v-for="kpi in kpiCards"
        :key="kpi.label"
        cols="12"
        sm="6"
        md="3"
      >
        <VCard class="h-100">
          <VCardText class="d-flex align-center">
            <VAvatar
              :color="kpi.color"
              variant="tonal"
              size="44"
              rounded
              class="me-3"
            >
              <VIcon
                :icon="kpi.icon"
                size="24"
              />
            </VAvatar>

            <div>
              <div class="text-body-2 text-medium-emphasis">
                {{ kpi.label }}
              </div>
              <div class="text-h4 font-weight-medium">
                {{ kpi.value }}
              </div>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Bộ lọc trạng thái & thanh tìm kiếm -->
    <VCard class="mb-6">
      <VProgressLinear
        v-if="store.loading && initialLoaded"
        indeterminate
        color="primary"
        height="2"
      />
      <VCardText>
        <VTabs
          v-model="selectedStatus"
          show-arrows
        >
          <VTab
            v-for="tab in statusTabs"
            :key="tab.value"
            :value="tab.value"
          >
            {{ tab.title }}
            <VChip
              size="x-small"
              variant="tonal"
              :color="tab.color"
              class="ms-2"
            >
              {{ tab.count }}
            </VChip>
          </VTab>
        </VTabs>

        <VDivider class="my-4" />

        <VRow>
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model="searchQuery"
              label="Tìm kiếm hồ sơ"
              placeholder="Tìm theo tên, mô tả, danh mục hoặc thẻ..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppSelect
              v-model="selectedRatio"
              label="Tỷ lệ khung hình"
              :items="aspectRatioOptions"
              placeholder="Tất cả tỷ lệ"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="selectedLighting"
              label="Nhóm ánh sáng"
              :items="lightingOptions"
              placeholder="Tất cả"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="sortBy"
              label="Sắp xếp"
              :items="sortOptions"
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Trạng thái lỗi kết nối API -->
    <VAlert
      v-if="loadError"
      type="error"
      variant="tonal"
      class="mb-6"
    >
      <div class="d-flex align-center justify-space-between flex-wrap gap-3">
        <span>{{ loadError }}</span>
        <VBtn
          size="small"
          color="error"
          variant="flat"
          prepend-icon="tabler-refresh"
          @click="loadStyles"
        >
          Thử lại
        </VBtn>
      </div>
    </VAlert>

    <!-- Skeleton khi tải dữ liệu lần đầu -->
    <div
      v-if="store.loading && !initialLoaded"
      class="visual-style-grid"
    >
      <VCard
        v-for="n in 6"
        :key="`skeleton-${n}`"
        class="overflow-hidden"
      >
        <VSkeletonLoader type="image, article" />
      </VCard>
    </div>

    <!-- Lưới thẻ Visual Style -->
    <div
      v-else-if="styleCards.length"
      class="visual-style-grid"
    >
      <VisualDnaCard
        v-for="item in styleCards"
        :key="item.id"
        :style-item="item"
        @preview="openPreview"
        @edit="handleEditStyle"
        @duplicate="handleDuplicate"
        @toggle-archive="handleToggleArchive"
        @delete="openDeleteDialog"
      />
    </div>

    <!-- Trạng thái rỗng: chưa có bản ghi nào hoặc không khớp bộ lọc -->
    <VCard v-else-if="!loadError">
      <VCardText class="text-center py-12">
        <VAvatar
          color="primary"
          variant="tonal"
          size="64"
          class="mb-4"
        >
          <VIcon
            icon="tabler-photo-spark"
            size="32"
          />
        </VAvatar>

        <template v-if="statusCounts.all === 0 && !hasActiveFilters">
          <div class="text-subtitle-1 font-weight-medium mb-2">
            Chưa có hồ sơ Visual Style nào
          </div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            Hãy tải lên một ảnh mẫu để Vision AI giải mã 5 phân vùng DNA hoặc tự thiết lập phong cách đầu tiên của bạn.
          </div>

          <VBtn
            color="primary"
            prepend-icon="tabler-plus"
            @click="goToCreate"
          >
            Tạo Visual Style đầu tiên
          </VBtn>
        </template>

        <template v-else>
          <div class="text-subtitle-1 font-weight-medium mb-2">
            Không tìm thấy hồ sơ Visual Style phù hợp
          </div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            Hãy thử thay đổi từ khóa tìm kiếm, tab trạng thái hoặc bỏ lọc tỷ lệ khung hình / ánh sáng.
          </div>

          <VBtn
            variant="tonal"
            color="primary"
            prepend-icon="tabler-refresh"
            @click="resetFilters"
          >
            Xóa bộ lọc
          </VBtn>
        </template>
      </VCardText>
    </VCard>

    <!-- Phân trang server-side -->
    <VCard
      v-if="store.total > itemsPerPage"
      class="mt-6"
    >
      <TablePagination
        v-model:page="page"
        :items-per-page="itemsPerPage"
        :total-items="store.total"
      />
    </VCard>

    <!-- Hộp thoại xem chi tiết Visual Style (chuẩn AppDialogLayout) -->
    <VisualStyleDetailDialog
      v-model="previewDialog"
      :style-item="activePreviewItem"
      :dna-fields="dnaFields"
      @edit="handleEditStyle"
    />

    <!-- Hộp thoại xác nhận xóa hồ sơ (chuẩn AppDialogLayout 3 vùng) -->
    <VDialog
      v-model="deleteDialog"
      max-width="480"
      scrollable
      :persistent="deleting"
      @after-leave="resetDeleteAfterLeave"
    >
      <AppDialogLayout
        v-if="deletingItem"
        :close-disabled="deleting"
        close-label="Đóng hộp thoại xác nhận xóa"
        @close="closeDeleteDialog"
      >
        <template #header>
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="error"
                variant="tonal"
                rounded
              >
                <VIcon icon="tabler-trash" />
              </VAvatar>
            </template>
            <template #title>
              <span class="text-subtitle-1 font-weight-medium">
                Xác nhận xóa hồ sơ
              </span>
            </template>
            <template #subtitle>
              <span class="text-body-2 text-medium-emphasis">
                Thao tác xóa vĩnh viễn và giải phóng slug
              </span>
            </template>
          </VCardItem>
        </template>

        <VCardText class="text-body-1">
          Bạn có chắc muốn xóa vĩnh viễn hồ sơ Visual Style <strong>"{{ deletingItem.name }}"</strong>? Toàn bộ định dạng kênh kèm theo sẽ bị xóa và không thể hoàn tác.
        </VCardText>

        <template #footer>
          <VCardActions class="justify-end">
            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="deleting"
              @click="closeDeleteDialog"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="error"
              prepend-icon="tabler-trash"
              :loading="deleting"
              @click="confirmDelete"
            >
              Xóa hồ sơ
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </div>
</template>

<style scoped>
.visual-style-grid {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 16px;
}

@media (max-width: 1199px) {
  .visual-style-grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (max-width: 959px) {
  .visual-style-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 767px) {
  .visual-style-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 479px) {
  .visual-style-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
