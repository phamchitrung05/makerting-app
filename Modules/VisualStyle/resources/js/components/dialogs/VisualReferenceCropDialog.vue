<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn vùng thiết kế (Crop theo tỷ lệ chuẩn 0..1)
  hỗ trợ kéo chuột vẽ trực tiếp trên ảnh, nắm dịch chuyển khung, phím
  mũi tên bàn phím và các nút chọn nhanh (tương thích 100% dữ liệu cũ).
  =====================================================================
-->
<script setup>
import { computed, useTemplateRef } from 'vue'
import { useVisualCropDrag } from '../../composables/useVisualCropDrag'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  reference: {
    type: Object,
    default: null,
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'save'])

// Form của component cha, sửa trực tiếp từng trường (liên kết 2 chiều)
const form = defineModel('form', { type: Object, required: true })

const surfaceEl = useTemplateRef('surfaceEl')

const {
  dragMode,
  liveAnnouncement,
  onSurfacePointerDown,
  onSurfacePointerMove,
  onLostPointerCapture,
  onHandleKeyDown,
  applyPreset,
} = useVisualCropDrag(form, surfaceEl)

const imageUrl = computed(() =>
  props.reference?.media?.url || props.reference?.media?.thumb_url || '',
)

const cropOverlayStyle = computed(() => ({
  left: `${Math.max(0, Math.min(100, (Number(form.value.x) || 0) * 100))}%`,
  top: `${Math.max(0, Math.min(100, (Number(form.value.y) || 0) * 100))}%`,
  width: `${Math.max(1, Math.min(100, (Number(form.value.width) || 1) * 100))}%`,
  height: `${Math.max(1, Math.min(100, (Number(form.value.height) || 1) * 100))}%`,
}))
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="640"
    :persistent="loading"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <AppDialogLayout
      title="Chọn vùng chất liệu / thiết kế (Kéo chuột để Crop)"
      :close-disabled="loading"
      @close="emit('update:modelValue', false)"
    >
      <VCardText>
        <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
          <span class="text-caption text-medium-emphasis">
            Kéo chuột trên ảnh để khoanh đúng cụm chữ / họa tiết cần học, hoặc kéo bên trong khung xanh để dịch chuyển.
          </span>
          <div class="d-flex flex-wrap gap-1">
            <VBtn
              type="button"
              size="x-small"
              variant="tonal"
              color="secondary"
              @click="applyPreset('full')"
            >
              Toàn ảnh
            </VBtn>
            <VBtn
              type="button"
              size="x-small"
              variant="tonal"
              color="primary"
              @click="applyPreset('center80')"
            >
              Giữa 80%
            </VBtn>
            <VBtn
              type="button"
              size="x-small"
              variant="tonal"
              color="info"
              @click="applyPreset('top_half')"
            >
              Nửa trên
            </VBtn>
            <VBtn
              type="button"
              size="x-small"
              variant="tonal"
              color="info"
              @click="applyPreset('bottom_half')"
            >
              Nửa dưới
            </VBtn>
          </div>
        </div>

        <div
          v-if="imageUrl"
          ref="surfaceEl"
          class="crop-surface position-relative mb-4 rounded overflow-hidden border"
          :class="{ 'crop-surface--drawing': dragMode === 'draw' }"
          @pointerdown="onSurfacePointerDown"
          @pointermove="onSurfacePointerMove"
          @lostpointercapture="onLostPointerCapture"
        >
          <img
            :src="imageUrl"
            alt="Ảnh xem trước chọn vùng crop"
            draggable="false"
            class="crop-img w-100 d-block"
          >

          <button
            type="button"
            data-crop-move-handle="1"
            class="crop-overlay position-absolute"
            :class="{ 'crop-overlay--dragging': dragMode === 'move' }"
            :style="cropOverlayStyle"
            aria-label="Khung vùng chọn thiết kế. Dùng phím mũi tên để dịch chuyển."
            @keydown="onHandleKeyDown"
          >
            <span class="crop-corner crop-corner--tl" />
            <span class="crop-corner crop-corner--tr" />
            <span class="crop-corner crop-corner--bl" />
            <span class="crop-corner crop-corner--br" />
          </button>
        </div>

        <div
          class="visually-hidden"
          aria-live="polite"
        >
          {{ liveAnnouncement }}
        </div>

        <VRow dense>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.x"
              type="number"
              step="0.02"
              min="0"
              max="0.96"
              label="Bắt đầu X (0–1)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.y"
              type="number"
              step="0.02"
              min="0"
              max="0.96"
              label="Bắt đầu Y (0–1)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.width"
              type="number"
              step="0.02"
              min="0.04"
              max="1"
              label="Chiều rộng (0–1)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.height"
              type="number"
              step="0.02"
              min="0.04"
              max="1"
              label="Chiều cao (0–1)"
            />
          </VCol>
        </VRow>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            type="button"
            variant="tonal"
            color="secondary"
            @click="emit('update:modelValue', false)"
          >
            Đóng
          </VBtn>
          <VBtn
            type="button"
            variant="tonal"
            color="info"
            :loading="loading"
            @click="emit('save', false)"
          >
            Chỉ lưu crop
          </VBtn>
          <VBtn
            type="button"
            color="primary"
            :loading="loading"
            @click="emit('save', true)"
          >
            Lưu &amp; Phân tích lại 8 DNA
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.crop-surface {
  cursor: crosshair;
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;
  max-block-size: 420px;
}

.crop-img {
  max-block-size: 420px;
  object-fit: contain;
  pointer-events: none;
}

.crop-overlay {
  padding: 0;
  border: 2px solid rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.16);
  box-shadow: 0 0 0 9999px rgba(0, 0, 0, 0.38);
  cursor: grab;
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;
}

.crop-overlay:focus-visible {
  outline: 3px solid rgb(var(--v-theme-warning));
  outline-offset: 2px;
}

.crop-overlay--dragging {
  cursor: grabbing;
}

.crop-corner {
  position: absolute;
  border: 2px solid #fff;
  border-radius: 50%;
  background-color: rgb(var(--v-theme-primary));
  block-size: 10px;
  inline-size: 10px;
}

.crop-corner--tl { inset-block-start: -5px; inset-inline-start: -5px; }
.crop-corner--tr { inset-block-start: -5px; inset-inline-end: -5px; }
.crop-corner--bl { inset-block-end: -5px; inset-inline-start: -5px; }
.crop-corner--br { inset-block-end: -5px; inset-inline-end: -5px; }

.visually-hidden {
  position: absolute;
  overflow: hidden;
  border: 0;
  margin: -1px;
  padding: 0;
  block-size: 1px;
  clip-path: inset(50%);
  inline-size: 1px;
  white-space: nowrap;
}
</style>
