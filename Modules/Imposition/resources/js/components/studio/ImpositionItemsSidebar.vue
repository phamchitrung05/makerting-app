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

const props = defineProps({
  items: { type: Array, default: () => [] },
  activeItemId: { type: Number, default: null },
  itemsPerSheet: { type: Number, default: 0 },
  analyzing: { type: Boolean, default: false },
  getPreviewUrl: { type: Function, required: true },
})

const emit = defineEmits([
  'selectItem',
  'uploadFiles',
  'updateItem',
  'deleteItem',
  'reanalyzeItem',
])

const fileInputRef = useTemplateRef('fileInput')
const isDraggingOver = shallowRef(false)

const activeItem = computed(() =>
  props.items.find(i => i.id === props.activeItemId) ?? props.items[0] ?? null,
)

const bgForm = reactive({
  bg_removal_mode: 'flood_fill',
  bg_tolerance: 15,
  remove_inner_holes: false,
  dimension_mode: 'cut_size',
})

watch(
  activeItem,
  item => {
    if (!item)
      return

    bgForm.bg_removal_mode = item.bg_removal_mode || 'flood_fill'
    bgForm.bg_tolerance = Number(item.bg_tolerance ?? 15)
    bgForm.remove_inner_holes = Boolean(item.remove_inner_holes)
  },
  { immediate: true },
)

const activePreviewUrl = computed(() =>
  activeItem.value ? props.getPreviewUrl(activeItem.value.id, 'processed') : null,
)

const activeViewBox = computed(() => {
  const it = activeItem.value
  const aw = Number(it?.artwork_width_mm) || Number(it?.contour_viewbox_mm?.width) || 100
  const ah = Number(it?.artwork_height_mm) || Number(it?.contour_viewbox_mm?.height) || 100
  const pad = Math.max(aw, ah) * 0.12

  return `${(-pad).toFixed(2)} ${(-pad).toFixed(2)} ${(aw + pad * 2).toFixed(2)} ${(ah + pad * 2).toFixed(2)}`
})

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
      remove_inner_holes: bgForm.remove_inner_holes,
      dimension_mode: bgForm.dimension_mode,
    },
  })
}
</script>

<template>
  <div class="imposition-sidebar d-flex flex-column h-100">
    <!-- Vùng kéo thả ảnh mẫu -->
    <div class="pa-3 border-b">
      <div class="d-flex align-center justify-space-between mb-2">
        <span class="text-subtitle-2 font-weight-semibold">Mẫu tem ({{ items.length }})</span>
        <VChip
          size="x-small"
          color="primary"
          variant="tonal"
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
    <div class="sidebar-scroll flex-grow-1 overflow-y-auto pa-2">
      <div
        v-if="!items.length"
        class="pa-4 text-center text-caption text-medium-emphasis"
      >
        Chưa tải ảnh nào. Bạn vẫn có thể thử thông số kích thước bên phải để xem sơ đồ bình bài ngay trên Artboard.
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
              v-if="getPreviewUrl(item.id, 'processed')"
              :src="getPreviewUrl(item.id, 'processed')"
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
            <div class="d-flex align-center justify-space-between gap-1">
              <input
                :value="item.label"
                class="inline-label-input text-body-2 font-weight-medium"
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
                @click.stop="emit('deleteItem', item.id)"
              />
            </div>

            <div class="d-flex align-center gap-2 mt-1">
              <div
                class="d-flex align-center gap-1"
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
              >
                {{ calcItemSheets(item.quantity) }} tờ
              </VChip>

              <VChip
                size="x-small"
                :color="dpiColor(item.dpi_status)"
                variant="tonal"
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
      class="pa-3 border-t bg-surface"
    >
      <div class="d-flex align-center justify-space-between mb-2">
        <span class="text-caption font-weight-semibold text-uppercase">Tách nền & Đường bế · {{ activeItem.label }}</span>
        <VChip
          v-if="activeItem.detected_shape"
          size="x-small"
          variant="tonal"
          color="secondary"
        >
          {{ activeItem.detected_shape }}
        </VChip>
      </div>

      <!-- Preview lớn hơn với đường bế màu hồng phủ trùng khớp theo tọa độ mm thật -->
      <div class="inspector-preview checkerboard rounded mb-2 d-flex align-center justify-center position-relative overflow-hidden">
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
        class="mb-2 text-caption"
      >
        {{ activeItem.dpi_warning }}
      </VAlert>

      <VBtnToggle
        v-model="bgForm.bg_removal_mode"
        mandatory
        density="compact"
        color="primary"
        variant="outlined"
        class="w-100 mb-2"
      >
        <VBtn
          value="flood_fill"
          size="x-small"
          class="flex-grow-1"
        >
          Tách nền biên
        </VBtn>
        <VBtn
          value="none"
          size="x-small"
          class="flex-grow-1"
        >
          Giữ nguyên gốc
        </VBtn>
      </VBtnToggle>

      <div
        v-if="bgForm.bg_removal_mode === 'flood_fill'"
        class="mb-2"
      >
        <div class="d-flex justify-space-between text-caption">
          <span>Ngưỡng tách trắng</span>
          <strong>{{ bgForm.bg_tolerance }}</strong>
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
        <VSwitch
          v-model="bgForm.remove_inner_holes"
          label="Tách lỗ trắng bên trong"
          density="compact"
          color="primary"
          hide-details
          class="mt-1"
        />
      </div>

      <VBtn
        block
        size="small"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-wand"
        :loading="analyzing"
        @click="applyBgSettings"
      >
        Áp dụng tách nền
      </VBtn>
    </div>
  </div>
</template>

<style scoped>
.imposition-sidebar {
  background: rgb(var(--v-theme-surface));
  border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.upload-dropzone {
  border: 1.5px dashed rgba(var(--v-theme-primary), 0.45);
  background: rgba(var(--v-theme-primary), 0.04);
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
  background: transparent;
  border: 1px solid transparent;
  border-radius: 4px;
  padding: 1px 4px;
  color: inherit;
  outline: none;
}

.inline-label-input:focus {
  border-color: rgb(var(--v-theme-primary));
  background: rgb(var(--v-theme-surface));
}

.inline-qty-input {
  width: 58px;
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
