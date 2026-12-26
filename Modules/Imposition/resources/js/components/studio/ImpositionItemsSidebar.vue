<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái Studio — Quản lý danh sách mẫu ảnh tem
  (A, B, C...), nhập số lượng tách tờ và chỉnh Tách nền Flood-Fill trực tiếp.
  =====================================================================
  PROPS : items, activeItemId, itemsPerSheet, analyzing, getPreviewUrl.
  EMITS : select-item, upload-files, update-item, delete-item, reanalyze-item.
  =====================================================================
-->
<script setup>
import { computed, reactive, shallowRef, useTemplateRef, watch } from 'vue'
import CutlinePreflightCard from './CutlinePreflightCard.vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
  activeItemId: { type: Number, default: null },
  itemsPerSheet: { type: Number, default: 0 },
  analyzing: { type: Boolean, default: false },
  downloadingProof: { type: String, default: null },
  aiBgAvailable: { type: Boolean, default: false },
  getPreviewUrl: { type: Function, required: true },
})

const emit = defineEmits([
  'selectItem',
  'uploadFiles',
  'updateItem',
  'deleteItem',
  'reanalyzeItem',
  'openMaskEditor',
  'focusIssue',
  'downloadProof',
])

const fileInputRef = useTemplateRef('fileInput')
const isDraggingOver = shallowRef(false)
const previewBackdrop = shallowRef('checker') // 'checker' | 'light' | 'dark'
const showAdvancedCutline = shallowRef(false)

const activeItem = computed(() =>
  props.items.find(i => i.id === props.activeItemId) ?? props.items[0] ?? null,
)

const bgForm = reactive({
  bg_removal_mode: 'none',
  bg_tolerance: 15,
  bg_seed_color: '',
  remove_inner_holes: false,
  dimension_mode: 'artwork_size',
  cut_mode: 'single_outer',
  close_gap_mm: 0,
  bezier_error_mm: 0.18,
})

const dimensionModeOptions = [
  { title: 'Khóa hình in (Artwork)', value: 'artwork_size' },
  { title: 'Khóa thành phẩm (Cut)', value: 'cut_size' },
  { title: 'Gọn trong khung (Fit Box)', value: 'fit_box' },
]

const cutModeOptions = [
  { title: '1 tem liền (Single Outer)', value: 'single_outer' },
  { title: 'Bế rời từng đối tượng', value: 'split_objects' },
]

watch(
  activeItem,
  item => {
    if (!item)
      return

    bgForm.bg_removal_mode = item.bg_removal_mode || 'none'
    bgForm.bg_tolerance = Number(item.bg_tolerance ?? 15)
    bgForm.remove_inner_holes = Boolean(item.remove_inner_holes)
    bgForm.dimension_mode = item.dimension_mode || 'artwork_size'
    bgForm.cut_mode = item.cut_mode || 'single_outer'
    bgForm.close_gap_mm = Number(item.close_gap_mm ?? 0)
    bgForm.bezier_error_mm = Number(item.bezier_error_mm ?? 0.18)
  },
  { immediate: true },
)

const previewBackdropClass = computed(() => {
  if (previewBackdrop.value === 'dark')
    return 'preview-bg--dark'
  if (previewBackdrop.value === 'light')
    return 'preview-bg--light'

  return 'checkerboard'
})

const activePreviewUrl = computed(() =>
  activeItem.value ? props.getPreviewUrl(activeItem.value.id, 'preview') : null,
)

const activeViewBox = computed(() => {
  const it = activeItem.value
  const aw = Number(it?.artwork_width_mm) || Number(it?.contour_viewbox_mm?.width) || 100
  const ah = Number(it?.artwork_height_mm) || Number(it?.contour_viewbox_mm?.height) || 100
  const cw = Number(it?.contour_viewbox_mm?.width) || aw
  const ch = Number(it?.contour_viewbox_mm?.height) || ah
  const ox = Number(it?.contour_origin_mm?.x ?? 0)
  const oy = Number(it?.contour_origin_mm?.y ?? 0)
  const minX = Math.min(0, ox)
  const minY = Math.min(0, oy)
  const maxX = Math.max(aw, ox + cw)
  const maxY = Math.max(ah, oy + ch)
  const spanW = Math.max(0.5, maxX - minX)
  const spanH = Math.max(0.5, maxY - minY)
  const pad = Math.max(spanW, spanH) * 0.12

  return `${(minX - pad).toFixed(2)} ${(minY - pad).toFixed(2)} ${(spanW + pad * 2).toFixed(2)} ${(spanH + pad * 2).toFixed(2)}`
})

const SHAPE_LABELS = {
  circle: 'Tròn',
  rectangle: 'Vuông/CN',
  ellipse: 'Elip',
  freeform: 'Bế theo viền',
}

function shapeLabel(code) {
  return SHAPE_LABELS[code] || code || ''
}

const activeContourTransform = computed(() => {
  const ox = Number(activeItem.value?.contour_origin_mm?.x ?? 0)
  const oy = Number(activeItem.value?.contour_origin_mm?.y ?? 0)

  return `translate(${ox.toFixed(3)} ${oy.toFixed(3)})`
})

function calcItemSheets(qty) {
  const per = Math.max(0, Number(props.itemsPerSheet) || 0)
  if (per <= 0)
    return 0

  return Math.ceil(Math.max(1, Number(qty) || 1) / per)
}

function dpiColor(status) {
  if (status === 'good')
    return 'success'
  if (status === 'medium')
    return 'warning'

  return 'error'
}

function dpiLabel(item) {
  const dpi = item.effective_dpi ? Math.round(item.effective_dpi) : null
  if (!dpi)
    return 'Chưa đo DPI'

  return `${dpi} DPI`
}

function triggerFilePick() {
  fileInputRef.value?.click()
}

function onFileChange(event) {
  const files = Array.from(event.target?.files ?? [])
  if (files.length)
    emit('uploadFiles', files)
  if (event.target)
    event.target.value = ''
}

function onDrop(event) {
  isDraggingOver.value = false
  const files = Array.from(event.dataTransfer?.files ?? []).filter(f =>
    /^image\/(png|jpeg|webp)$/i.test(f.type) || /\.(png|jpe?g|webp)$/i.test(f.name),
  )
  if (files.length)
    emit('uploadFiles', files)
}

function commitItemLabel(item, value) {
  const next = String(value ?? '').trim()
  if (next && next !== item.label)
    emit('updateItem', { itemId: item.id, patch: { label: next } })
}

function commitItemQty(item, value) {
  const next = Math.max(1, Math.round(Number(value) || 1))
  if (next !== Number(item.quantity))
    emit('updateItem', { itemId: item.id, patch: { quantity: next } })
}

function applyBgSettings() {
  if (!activeItem.value)
    return

  emit('reanalyzeItem', {
    itemId: activeItem.value.id,
    options: {
      bg_removal_mode: bgForm.bg_removal_mode,
      bg_tolerance: bgForm.bg_tolerance,
      bg_seed_color: bgForm.bg_seed_color || undefined,
      remove_inner_holes: bgForm.remove_inner_holes,
      dimension_mode: bgForm.dimension_mode,
      cut_mode: bgForm.cut_mode,
      close_gap_mm: bgForm.close_gap_mm,
      bezier_error_mm: bgForm.bezier_error_mm,
    },
  })
}
</script>

<template>
  <div class="imposition-sidebar d-flex flex-column h-100 min-h-0 overflow-y-auto overflow-x-hidden">
    <!-- Vùng kéo thả ảnh mẫu -->
    <div class="sidebar-section pa-3 border-b flex-shrink-0">
      <div class="d-flex flex-wrap align-center justify-space-between gap-1 mb-2">
        <span class="text-subtitle-2 font-weight-semibold text-truncate min-w-0">Mẫu tem ({{ items.length }})</span>
        <VChip
          size="x-small"
          color="primary"
          variant="tonal"
          class="sidebar-chip flex-shrink-0"
        >
          Tách tờ riêng
        </VChip>
      </div>

      <input
        ref="fileInput"
        type="file"
        accept="image/png,image/jpeg,image/webp"
        multiple
        class="d-none"
        @change="onFileChange"
      >

      <div
        class="upload-dropzone rounded pa-3 text-center cursor-pointer"
        :class="{ 'upload-dropzone--active': isDraggingOver }"
        @click="triggerFilePick"
        @dragover.prevent="isDraggingOver = true"
        @dragleave.prevent="isDraggingOver = false"
        @drop.prevent="onDrop"
      >
        <VProgressCircular
          v-if="analyzing"
          indeterminate
          size="22"
          width="2"
          color="primary"
          class="mb-1"
        />
        <VIcon
          v-else
          icon="tabler-photo-plus"
          size="22"
          color="primary"
          class="mb-1"
        />
        <div class="text-caption font-weight-medium">
          {{ analyzing ? 'Đang tách nền & dựng đường bế...' : 'Kéo thả hoặc chọn ảnh PNG / JPG / WEBP' }}
        </div>
        <div class="text-caption text-disabled">
          Hỗ trợ nhiều mẫu A, B, C cùng kích thước
        </div>
      </div>
    </div>

    <!-- Danh sách mẫu tem -->
    <div class="sidebar-scroll flex-grow-1 flex-shrink-0 pa-2">
      <div
        v-if="!items.length"
        class="pa-4 text-center text-caption text-medium-emphasis"
      >
        Chưa có mẫu ảnh nào. Kéo thả ảnh lên trên để bắt đầu bình file, hoặc chuyển sang chế độ <strong>Bình đường bế</strong> ở cột phải nếu chỉ cần tính khuôn không ảnh.
      </div>

      <div
        v-for="item in items"
        :key="item.id"
        class="item-row rounded pa-2 mb-2 cursor-pointer"
        :class="{ 'item-row--active': activeItem?.id === item.id }"
        @click="emit('selectItem', item.id)"
      >
        <div class="d-flex align-start gap-2">
          <!-- Thumbnail trên nền caro -->
          <div class="item-thumb checkerboard rounded flex-shrink-0 d-flex align-center justify-center overflow-hidden">
            <img
              v-if="getPreviewUrl(item.id, 'preview')"
              :src="getPreviewUrl(item.id, 'preview')"
              :alt="item.label"
              class="item-thumb-img"
            >
            <VIcon
              v-else
              icon="tabler-photo"
              size="18"
              color="secondary"
            />
          </div>

          <div class="flex-grow-1 min-w-0">
            <div class="d-flex align-center justify-space-between gap-1 min-w-0">
              <input
                :value="item.label"
                :title="item.label"
                class="inline-label-input flex-grow-1 min-w-0 text-body-2 font-weight-medium"
                aria-label="Tên mẫu"
                @click.stop
                @blur="commitItemLabel(item, $event.target.value)"
                @keydown.enter="$event.target.blur()"
              >
              <VBtn
                icon="tabler-trash"
                size="x-small"
                variant="text"
                color="error"
                class="flex-shrink-0"
                @click.stop="emit('deleteItem', item.id)"
              />
            </div>

            <div class="d-flex flex-wrap align-center gap-1 mt-1 min-w-0">
              <div
                class="d-flex align-center gap-1 flex-shrink-0"
                @click.stop
              >
                <span class="text-caption text-medium-emphasis">SL:</span>
                <input
                  type="number"
                  min="1"
                  :value="item.quantity"
                  class="inline-qty-input text-caption"
                  aria-label="Số lượng tem"
                  @blur="commitItemQty(item, $event.target.value)"
                  @keydown.enter="$event.target.blur()"
                >
              </div>

              <VChip
                v-if="itemsPerSheet > 0"
                size="x-small"
                color="info"
                variant="tonal"
                class="sidebar-chip"
              >
                {{ calcItemSheets(item.quantity) }} tờ
              </VChip>

              <VChip
                size="x-small"
                :color="dpiColor(item.dpi_status)"
                variant="tonal"
                class="sidebar-chip"
              >
                {{ dpiLabel(item) }}
              </VChip>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Bộ chỉnh tách nền Flood-Fill cho mẫu đang chọn -->
    <div
      v-if="activeItem"
      class="sidebar-section pa-3 border-t bg-surface flex-shrink-0"
    >
      <div class="d-flex align-center justify-space-between gap-2 mb-1 min-w-0">
        <span class="text-caption font-weight-semibold text-uppercase text-truncate min-w-0">
          Tách nền &amp; Đường bế
        </span>
        <VChip
          v-if="activeItem.cut_shape || activeItem.detected_shape"
          size="x-small"
          variant="tonal"
          class="sidebar-chip flex-shrink-0"
          :color="(activeItem.cut_shape || activeItem.detected_shape) === 'freeform' ? 'primary' : 'secondary'"
          :title="activeItem.detected_shape ? `Hình ảnh gốc nhận diện: ${shapeLabel(activeItem.detected_shape)}` : ''"
        >
          {{ shapeLabel(activeItem.cut_shape || activeItem.detected_shape) }}
        </VChip>
      </div>
      <div
        class="text-caption text-medium-emphasis text-truncate mb-2"
        :title="activeItem.label"
      >
        Mẫu: <strong class="text-high-emphasis">{{ activeItem.label }}</strong>
      </div>

      <!-- Preview lớn hơn với đường bế màu hồng phủ trùng khớp theo tọa độ mm thật -->
      <div
        class="inspector-preview rounded mb-2 d-flex align-center justify-center position-relative overflow-hidden"
        :class="previewBackdropClass"
      >
        <div class="preview-bg-switcher d-flex gap-1">
          <VBtn
            size="x-small"
            :variant="previewBackdrop === 'checker' ? 'flat' : 'tonal'"
            :color="previewBackdrop === 'checker' ? 'primary' : 'secondary'"
            class="px-1"
            style="min-width: 22px; height: 20px;"
            title="Nền ô cờ"
            @click="previewBackdrop = 'checker'"
          >
            <VIcon
              icon="tabler-grid-dots"
              size="12"
            />
          </VBtn>
          <VBtn
            size="x-small"
            :variant="previewBackdrop === 'light' ? 'flat' : 'tonal'"
            :color="previewBackdrop === 'light' ? 'primary' : 'secondary'"
            class="px-1"
            style="min-width: 22px; height: 20px;"
            title="Nền sáng"
            @click="previewBackdrop = 'light'"
          >
            <VIcon
              icon="tabler-sun"
              size="12"
            />
          </VBtn>
          <VBtn
            size="x-small"
            :variant="previewBackdrop === 'dark' ? 'flat' : 'tonal'"
            :color="previewBackdrop === 'dark' ? 'primary' : 'secondary'"
            class="px-1"
            style="min-width: 22px; height: 20px;"
            title="Nền tối"
            @click="previewBackdrop = 'dark'"
          >
            <VIcon
              icon="tabler-moon"
              size="12"
            />
          </VBtn>
        </div>

        <svg
          v-if="activePreviewUrl || activeItem.contour_svg_path"
          :viewBox="activeViewBox"
          class="inspector-contour-svg"
          preserveAspectRatio="xMidYMid meet"
        >
          <image
            v-if="activePreviewUrl"
            :href="activePreviewUrl"
            x="0"
            y="0"
            :width="activeItem.artwork_width_mm || activeItem.contour_viewbox_mm?.width || 100"
            :height="activeItem.artwork_height_mm || activeItem.contour_viewbox_mm?.height || 100"
            preserveAspectRatio="none"
          />
          <path
            v-if="activeItem.contour_svg_path"
            :d="activeItem.contour_svg_path"
            :transform="activeContourTransform"
            fill="none"
            stroke="#ec4899"
            stroke-width="0.6"
            vector-effect="non-scaling-stroke"
          />
        </svg>
      </div>

      <VAlert
        v-if="activeItem.dpi_warning"
        :type="activeItem.dpi_status === 'low' ? 'error' : 'warning'"
        variant="tonal"
        density="compact"
        class="sidebar-alert mb-2 text-caption"
      >
        {{ activeItem.dpi_warning }}
      </VAlert>

      <div
        class="bg-mode-grid mb-2"
        role="group"
        aria-label="Chế độ tách nền"
      >
        <VBtn
          size="x-small"
          :color="bgForm.bg_removal_mode === 'none' ? 'primary' : 'secondary'"
          :variant="bgForm.bg_removal_mode === 'none' ? 'flat' : 'tonal'"
          class="bg-mode-btn text-none"
          @click="bgForm.bg_removal_mode = 'none'"
        >
          Giữ gốc
        </VBtn>
        <VBtn
          size="x-small"
          :color="bgForm.bg_removal_mode === 'flood_fill' ? 'primary' : 'secondary'"
          :variant="bgForm.bg_removal_mode === 'flood_fill' ? 'flat' : 'tonal'"
          class="bg-mode-btn text-none"
          @click="bgForm.bg_removal_mode = 'flood_fill'"
        >
          Tách biên
        </VBtn>
        <VBtn
          size="x-small"
          :color="bgForm.bg_removal_mode === 'ai_rembg' ? 'primary' : 'secondary'"
          :variant="bgForm.bg_removal_mode === 'ai_rembg' ? 'flat' : 'tonal'"
          class="bg-mode-btn text-none"
          :disabled="!aiBgAvailable"
          :title="aiBgAvailable ? 'Tách nền thông minh AI' : 'Bật IMPOSITION_ENABLE_AI_BG=true và cài requirements-ai.txt để dùng AI'"
          @click="bgForm.bg_removal_mode = 'ai_rembg'"
        >
          AI
        </VBtn>
      </div>

      <div
        v-if="bgForm.bg_removal_mode === 'flood_fill' || bgForm.bg_removal_mode === 'ai_rembg'"
        class="mb-2"
      >
        <div class="d-flex justify-space-between align-center gap-2 text-caption min-w-0">
          <span class="text-truncate min-w-0">{{ bgForm.bg_removal_mode === 'ai_rembg' ? 'Độ lọc bóng mờ AI' : 'Ngưỡng tách màu nền' }}</span>
          <strong class="flex-shrink-0">{{ bgForm.bg_tolerance }}</strong>
        </div>
        <VSlider
          v-model="bgForm.bg_tolerance"
          :min="0"
          :max="80"
          :step="1"
          density="compact"
          hide-details
          color="primary"
        />

        <!-- Color Picker chọn màu nền cho Flood-Fill -->
        <div
          v-if="bgForm.bg_removal_mode === 'flood_fill'"
          class="d-flex flex-wrap align-center justify-space-between gap-2 mt-1 min-w-0"
        >
          <span class="text-caption text-medium-emphasis text-truncate min-w-0">Màu nền (Color Picker):</span>
          <div class="d-flex align-center gap-1 flex-shrink-0">
            <input
              type="color"
              :value="bgForm.bg_seed_color || '#ffffff'"
              class="color-picker-input"
              title="Chọn màu nền cần tách"
              @input="bgForm.bg_seed_color = $event.target.value"
            >
            <VBtn
              v-if="bgForm.bg_seed_color"
              icon="tabler-x"
              size="x-small"
              variant="text"
              title="Quay về tự nhận diện 4 biên"
              @click="bgForm.bg_seed_color = ''"
            />
          </div>
        </div>

        <VSwitch
          v-model="bgForm.remove_inner_holes"
          label="Tách lỗ trắng bên trong"
          density="compact"
          color="primary"
          hide-details
          class="sidebar-switch mt-1"
        />
      </div>

      <!-- Tùy chọn nâng cao đường bế (Khóa kích thước / Chế độ bế / Đóng khe / Độ mượt) -->
      <div class="mb-2">
        <VBtn
          block
          size="x-small"
          variant="text"
          color="secondary"
          :append-icon="showAdvancedCutline ? 'tabler-chevron-up' : 'tabler-chevron-down'"
          class="advanced-toggle-btn justify-space-between px-1 text-none"
          @click="showAdvancedCutline = !showAdvancedCutline"
        >
          <span class="text-truncate">Tùy chỉnh đường bế (Đóng khe, Độ mượt)</span>
        </VBtn>

        <div
          v-if="showAdvancedCutline"
          class="d-flex flex-column gap-2 pt-2"
        >
          <VSelect
            v-model="bgForm.dimension_mode"
            :items="dimensionModeOptions"
            label="Chế độ khóa kích thước"
            density="compact"
            variant="outlined"
            hide-details
          />
          <VSelect
            v-model="bgForm.cut_mode"
            :items="cutModeOptions"
            label="Chế độ đường bế"
            density="compact"
            variant="outlined"
            hide-details
          />
          <div>
            <div class="d-flex justify-space-between align-center gap-2 text-caption min-w-0">
              <span class="text-truncate min-w-0">Đóng khe mask (mm)</span>
              <strong class="flex-shrink-0">{{ bgForm.close_gap_mm }} mm</strong>
            </div>
            <VSlider
              v-model="bgForm.close_gap_mm"
              :min="0"
              :max="5"
              :step="0.2"
              density="compact"
              hide-details
              color="primary"
            />
          </div>
          <div>
            <div class="d-flex justify-space-between align-center gap-2 text-caption min-w-0">
              <span class="text-truncate min-w-0">Độ mượt Bezier (mm)</span>
              <strong class="flex-shrink-0">{{ bgForm.bezier_error_mm }} mm</strong>
            </div>
            <VSlider
              v-model="bgForm.bezier_error_mm"
              :min="0.05"
              :max="0.8"
              :step="0.05"
              density="compact"
              hide-details
              color="primary"
            />
          </div>
        </div>
      </div>

      <div class="sidebar-btn-grid">
        <VBtn
          size="small"
          color="primary"
          variant="tonal"
          prepend-icon="tabler-wand"
          class="sidebar-action-btn text-none"
          :loading="analyzing"
          @click="applyBgSettings"
        >
          <span class="text-truncate">Áp dụng</span>
        </VBtn>
        <VBtn
          size="small"
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-brush"
          class="sidebar-action-btn text-none"
          :disabled="!activePreviewUrl"
          title="Mở cọ sửa Mask thủ công (Tô giữ / Tô xóa)"
          @click="emit('openMaskEditor')"
        >
          <span class="text-truncate">Cọ Mask</span>
        </VBtn>
      </div>

      <CutlinePreflightCard
        :item="activeItem"
        @focus-issue="emit('focusIssue', $event)"
      />

      <!-- Nút tải 2 bản PNG duyệt khách (sinh on-demand khi bấm tải để không làm chậm thao tác Studio) -->
      <div
        v-if="activeItem.has_processed_image || activeItem.has_client_preview || activeItem.has_tech_proof"
        class="sidebar-btn-grid mt-2"
      >
        <VBtn
          size="x-small"
          variant="tonal"
          color="success"
          prepend-icon="tabler-photo-check"
          class="sidebar-action-btn text-none"
          :loading="downloadingProof === 'client_preview'"
          :disabled="Boolean(downloadingProof)"
          title="Tải bản PNG sạch (không đường dao) gửi khách duyệt"
          @click="emit('downloadProof', { item: activeItem, variant: 'client_preview' })"
        >
          <span class="text-truncate">PNG sạch</span>
        </VBtn>
        <VBtn
          size="x-small"
          variant="tonal"
          color="info"
          prepend-icon="tabler-vector-bezier-2"
          class="sidebar-action-btn text-none"
          :loading="downloadingProof === 'tech_proof'"
          :disabled="Boolean(downloadingProof)"
          title="Tải bản PNG kỹ thuật (có đường bế hồng + kích thước mm)"
          @click="emit('downloadProof', { item: activeItem, variant: 'tech_proof' })"
        >
          <span class="text-truncate">PNG đường bế</span>
        </VBtn>
      </div>
    </div>
  </div>
</template>

<style scoped>
.imposition-sidebar {
  min-block-size: 0;
  min-inline-size: 0;
  max-inline-size: 100%;
  overflow-x: hidden;
  overflow-y: auto;
  background: rgb(var(--v-theme-surface));
  border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.sidebar-section,
.sidebar-scroll {
  min-inline-size: 0;
  max-inline-size: 100%;
}

.sidebar-chip {
  max-inline-size: 100%;
}

.sidebar-chip :deep(.v-chip__content) {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.sidebar-alert {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.bg-mode-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 6px;
  inline-size: 100%;
  max-inline-size: 100%;
}

.bg-mode-btn {
  inline-size: 100%;
  min-inline-size: 0 !important;
  block-size: 30px !important;
  padding-inline: 6px !important;
  letter-spacing: 0;
}

.bg-mode-btn :deep(.v-btn__content) {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.sidebar-switch :deep(.v-label) {
  font-size: 0.78rem;
  line-height: 1.3;
  white-space: normal;
}

.advanced-toggle-btn {
  min-inline-size: 0 !important;
  max-inline-size: 100%;
}

.advanced-toggle-btn :deep(.v-btn__content) {
  min-inline-size: 0;
  overflow: hidden;
  justify-content: flex-start;
}

.sidebar-btn-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 6px;
  inline-size: 100%;
  max-inline-size: 100%;
}

.sidebar-action-btn {
  inline-size: 100%;
  min-inline-size: 0 !important;
  padding-inline: 8px !important;
}

.sidebar-action-btn :deep(.v-btn__content) {
  min-inline-size: 0;
  overflow: hidden;
}

.upload-dropzone {
  border: 1.5px dashed rgba(var(--v-theme-primary), 0.45);
  background: rgba(var(--v-theme-primary), 0.04);
  overflow-wrap: anywhere;
  transition: background-color 0.15s ease, border-color 0.15s ease;
}

.upload-dropzone:hover,
.upload-dropzone--active {
  border-color: rgb(var(--v-theme-primary));
  background: rgba(var(--v-theme-primary), 0.1);
}

.item-row {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.item-row:hover {
  background: rgba(var(--v-theme-primary), 0.04);
}

.item-row--active {
  border-color: rgb(var(--v-theme-primary));
  background: rgba(var(--v-theme-primary), 0.08);
}

.item-thumb {
  width: 46px;
  height: 46px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.item-thumb-img {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
}

.inspector-preview {
  height: 112px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.preview-bg-switcher {
  position: absolute;
  top: 4px;
  right: 4px;
  z-index: 2;
}

.preview-bg--light {
  background-color: #ffffff;
}

.preview-bg--dark {
  background-color: #0f172a;
}

.color-picker-input {
  width: 28px;
  height: 22px;
  padding: 0;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 4px;
  cursor: pointer;
  background: transparent;
}

.inspector-preview-img {
  max-width: 92%;
  max-height: 92%;
  object-fit: contain;
}

.inspector-contour-svg {
  position: absolute;
  inset: 4%;
  width: 92%;
  height: 92%;
  pointer-events: none;
}

.checkerboard {
  background-color: #f1f5f9;
  background-image:
    linear-gradient(45deg, #cbd5e1 25%, transparent 25%),
    linear-gradient(-45deg, #cbd5e1 25%, transparent 25%),
    linear-gradient(45deg, transparent 75%, #cbd5e1 75%),
    linear-gradient(-45deg, transparent 75%, #cbd5e1 75%);
  background-size: 12px 12px;
  background-position: 0 0, 0 6px, 6px -6px, -6px 0;
}

.inline-label-input {
  width: 100%;
  min-width: 0;
  background: transparent;
  border: 1px solid transparent;
  border-radius: 4px;
  padding: 1px 4px;
  color: inherit;
  outline: none;
  text-overflow: ellipsis;
}

.inline-label-input:focus {
  border-color: rgb(var(--v-theme-primary));
  background: rgb(var(--v-theme-surface));
}

.inline-qty-input {
  width: 52px;
  padding: 1px 5px;
  border-radius: 4px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  color: inherit;
  outline: none;
}

.inline-qty-input:focus {
  border-color: rgb(var(--v-theme-primary));
}
</style>
