<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái Studio gọn nhẹ — Quản lý danh sách mẫu ảnh tem
  (A, B, C...), nhập số lượng tách tờ và mở `ItemEditorDialog` để xử lý
  Tách nền / Gia viền nền / Cọ Mask / Đường bế trên khung ảnh lớn.
  =====================================================================
  PROPS : items, activeItemId, itemsPerSheet, analyzing, downloadingProof, getPreviewUrl.
  EMITS : select-item, upload-files, update-item, delete-item, open-item-editor,
          focus-issue, download-proof.
  =====================================================================
-->
<script setup>
import { computed, shallowRef, useTemplateRef } from 'vue'
import CutlinePreflightCard from './CutlinePreflightCard.vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
  activeItemId: { type: Number, default: null },
  itemsPerSheet: { type: Number, default: 0 },
  analyzing: { type: Boolean, default: false },
  downloadingProof: { type: String, default: null },
  getPreviewUrl: { type: Function, required: true },
})

const emit = defineEmits([
  'selectItem',
  'uploadFiles',
  'updateItem',
  'deleteItem',
  'openItemEditor',
  'focusIssue',
  'downloadProof',
])

const fileInputRef = useTemplateRef('fileInput')
const isDraggingOver = shallowRef(false)

const activeItem = computed(() =>
  props.items.find(i => i.id === props.activeItemId) ?? props.items[0] ?? null,
)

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
  const pad = Math.max(spanW, spanH) * 0.1

  return `${(minX - pad).toFixed(2)} ${(minY - pad).toFixed(2)} ${(spanW + pad * 2).toFixed(2)} ${(spanH + pad * 2).toFixed(2)}`
})

const activeContourTransform = computed(() => {
  const ox = Number(activeItem.value?.contour_origin_mm?.x ?? 0)
  const oy = Number(activeItem.value?.contour_origin_mm?.y ?? 0)

  return `translate(${ox.toFixed(3)} ${oy.toFixed(3)})`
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
          {{ analyzing ? 'Đang xử lý ảnh & dựng đường bế...' : 'Kéo thả hoặc chọn ảnh PNG / JPG / WEBP' }}
        </div>
        <div class="text-caption text-disabled">
          Hỗ trợ nhiều mẫu A, B, C cùng kích thước
        </div>
      </div>
    </div>

    <!-- Danh sách mẫu tem -->
    <div class="sidebar-scroll flex-grow-1 pa-2">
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
              <VTooltip text="Chỉnh sửa tách nền, gia viền & đường bế">
                <template #activator="{ props: tip }">
                  <VBtn
                    v-bind="tip"
                    icon="tabler-wand"
                    size="x-small"
                    variant="tonal"
                    color="primary"
                    class="flex-shrink-0"
                    @click.stop="emit('openItemEditor', item.id)"
                  />
                </template>
              </VTooltip>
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

              <VChip
                v-if="Number(item.border_mm) > 0.01"
                size="x-small"
                color="warning"
                variant="tonal"
                class="sidebar-chip"
              >
                <span
                  class="border-dot mr-1"
                  :style="{ backgroundColor: item.border_color || '#FFFFFF' }"
                />
                +{{ Number(item.border_mm).toFixed(1) }}mm
              </VChip>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Thẻ tóm tắt mẫu đang chọn & nút mở Dialog Chỉnh sửa ảnh -->
    <div
      v-if="activeItem"
      class="sidebar-section pa-3 border-t bg-surface flex-shrink-0"
    >
      <div class="d-flex align-center justify-space-between gap-2 mb-1.5 min-w-0">
        <span class="text-caption font-weight-semibold text-uppercase text-truncate min-w-0">
          Mẫu đang chọn
        </span>
        <VChip
          v-if="activeItem.cut_shape || activeItem.detected_shape"
          size="x-small"
          variant="tonal"
          class="sidebar-chip flex-shrink-0"
          :color="(activeItem.cut_shape || activeItem.detected_shape) === 'freeform' ? 'primary' : 'secondary'"
        >
          {{ shapeLabel(activeItem.cut_shape || activeItem.detected_shape) }}
        </VChip>
      </div>

      <!-- Khung xem nhanh (bấm trực tiếp để mở Dialog phóng lớn) -->
      <div
        class="inspector-preview checkerboard rounded mb-2 d-flex align-center justify-center position-relative overflow-hidden cursor-pointer"
        title="Bấm để mở khung chỉnh sửa phóng lớn"
        @click="emit('openItemEditor', activeItem.id)"
      >
        <svg
          v-if="activePreviewUrl"
          :viewBox="activeViewBox"
          preserveAspectRatio="xMidYMid meet"
          class="inspector-svg"
        >
          <image
            :href="activePreviewUrl"
            x="0"
            y="0"
            :width="Number(activeItem.artwork_width_mm) || Number(activeItem.contour_viewbox_mm?.width) || 100"
            :height="Number(activeItem.artwork_height_mm) || Number(activeItem.contour_viewbox_mm?.height) || 100"
            preserveAspectRatio="none"
          />
          <path
            v-if="activeItem.contour_svg_path"
            :d="activeItem.contour_svg_path"
            :transform="activeContourTransform"
            fill="none"
            stroke="#ec4899"
            vector-effect="non-scaling-stroke"
            style="stroke-width: 1.5px;"
          />
        </svg>
        <div class="inspector-hover-hint text-caption">
          <VIcon icon="tabler-arrows-maximize" size="13" class="mr-1" />
          Chỉnh sửa
        </div>
      </div>

      <VBtn
        block
        size="small"
        color="primary"
        variant="flat"
        prepend-icon="tabler-wand"
        class="mb-2"
        @click="emit('openItemEditor', activeItem.id)"
      >
        Chỉnh sửa tem &amp; Gia viền
      </VBtn>

      <CutlinePreflightCard
        :validation="activeItem.validation"
        class="mb-2"
        @focus-issue="emit('focusIssue', $event)"
      />

      <div class="sidebar-btn-grid">
        <VBtn
          size="x-small"
          variant="tonal"
          color="success"
          prepend-icon="tabler-photo"
          class="sidebar-action-btn"
          :loading="downloadingProof === 'client_preview'"
          @click="emit('downloadProof', { item: activeItem, variant: 'client_preview' })"
        >
          PNG sạch
        </VBtn>
        <VBtn
          size="x-small"
          variant="tonal"
          color="info"
          prepend-icon="tabler-vector-bezier"
          class="sidebar-action-btn"
          :loading="downloadingProof === 'tech_proof'"
          @click="emit('downloadProof', { item: activeItem, variant: 'tech_proof' })"
        >
          PNG đường bế
        </VBtn>
      </div>
    </div>
  </div>
</template>

<style scoped>
.imposition-sidebar {
  background: rgb(var(--v-theme-surface));
  min-inline-size: 0;
  max-inline-size: 100%;
}

.sidebar-section {
  min-inline-size: 0;
  max-inline-size: 100%;
}

.sidebar-scroll {
  min-inline-size: 0;
  max-inline-size: 100%;
}

.sidebar-chip {
  max-inline-size: 100%;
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

.inspector-svg {
  width: 94%;
  height: 94%;
}

.inspector-hover-hint {
  position: absolute;
  right: 6px;
  bottom: 6px;
  display: inline-flex;
  align-items: center;
  padding: 2px 7px;
  border-radius: 999px;
  background: rgba(15, 23, 42, 0.72);
  color: #ffffff;
  font-size: 11px;
  opacity: 0.85;
}

.border-dot {
  display: inline-block;
  width: 9px;
  height: 9px;
  border-radius: 999px;
  border: 1px solid rgba(0, 0, 0, 0.25);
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
