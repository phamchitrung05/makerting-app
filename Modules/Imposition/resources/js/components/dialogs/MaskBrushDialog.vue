<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại Cọ sửa Mask nhị phân thủ công (Tô giữ / Tô
  xóa / Khôi phục / Undo-Redo / Chuyển nền Ô cờ·Sáng·Tối).
  =====================================================================
  - Chỉ chỉnh lớp `mask` dùng dựng đường bế, tuyệt đối không làm hỏng
    kênh alpha mềm của hình in gốc.
  - Xuất ảnh `mask.png` nhị phân (0/255) gửi lại Laravel → Python tính
    lại đường bế & Preflight tức thì (< 15ms).
  =====================================================================
-->
<script setup>
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  item: { type: Object, default: null },
  processedUrl: { type: String, default: null },
  maskUrl: { type: String, default: null },
  saving: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'saveMask'])

const displayCanvasRef = useTemplateRef('displayCanvas')
const brushMode = shallowRef('keep') // 'keep' | 'erase'
const brushSize = shallowRef(24)
const backdrop = shallowRef('checker') // 'checker' | 'light' | 'dark'
const loadingCanvas = shallowRef(false)
const canUndo = shallowRef(false)
const canRedo = shallowRef(false)

let maskCanvas = null
let maskCtx = null
let artImg = null
let initialMaskSnapshot = null
let historyStack = []
let historyIdx = -1
let isDrawing = false
let lastPt = null

const dialogOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const backdropClass = computed(() => {
  if (backdrop.value === 'dark')
    return 'mask-bg--dark'
  if (backdrop.value === 'light')
    return 'mask-bg--light'

  return 'mask-bg--checker'
})

function loadHtmlImage(url) {
  return new Promise((resolve, reject) => {
    const img = new Image()
    img.crossOrigin = 'anonymous'
    img.onload = () => resolve(img)
    img.onerror = reject
    img.src = url
  })
}

function updateHistoryFlags() {
  canUndo.value = historyIdx > 0
  canRedo.value = historyIdx >= 0 && historyIdx < historyStack.length - 1
}

function pushHistory() {
  if (!maskCtx || !maskCanvas)
    return

  const snap = maskCtx.getImageData(0, 0, maskCanvas.width, maskCanvas.height)
  historyStack = historyStack.slice(0, historyIdx + 1)
  historyStack.push(snap)
  if (historyStack.length > 16)
    historyStack.shift()
  historyIdx = historyStack.length - 1
  updateHistoryFlags()
}

function renderDisplay() {
  const disp = displayCanvasRef.value
  if (!disp || !maskCanvas || !artImg)
    return

  const w = maskCanvas.width
  const h = maskCanvas.height
  if (disp.width !== w || disp.height !== h) {
    disp.width = w
    disp.height = h
  }

  const ctx = disp.getContext('2d')
  ctx.clearRect(0, 0, w, h)
  ctx.drawImage(artImg, 0, 0, w, h)

  // Phủ lớp màu hồng bán trong suốt lên vùng mask = trắng (vùng được giữ để bế)
  const maskData = maskCtx.getImageData(0, 0, w, h)
  const overlay = ctx.createImageData(w, h)
  const src = maskData.data
  const dst = overlay.data
  for (let i = 0; i < src.length; i += 4) {
    if (src[i] > 127) {
      dst[i] = 236
      dst[i + 1] = 72
      dst[i + 2] = 153
      dst[i + 3] = 88
    }
  }

  const tmp = document.createElement('canvas')
  tmp.width = w
  tmp.height = h
  tmp.getContext('2d').putImageData(overlay, 0, 0)
  ctx.drawImage(tmp, 0, 0)
}

async function initEditor() {
  if (!props.processedUrl)
    return

  loadingCanvas.value = true
  try {
    artImg = await loadHtmlImage(props.processedUrl)
    const w = artImg.naturalWidth || Number(props.item?.trim_width_px) || 512
    const h = artImg.naturalHeight || Number(props.item?.trim_height_px) || 512

    maskCanvas = document.createElement('canvas')
    maskCanvas.width = w
    maskCanvas.height = h
    maskCtx = maskCanvas.getContext('2d', { willReadFrequently: true })
    maskCtx.fillStyle = '#000000'
    maskCtx.fillRect(0, 0, w, h)

    if (props.maskUrl) {
      const mImg = await loadHtmlImage(props.maskUrl)
      maskCtx.drawImage(mImg, 0, 0, w, h)
    } else {
      // Fallback dựng mask nhị phân từ kênh alpha của ảnh đã tách nền
      const tmp = document.createElement('canvas')
      tmp.width = w
      tmp.height = h
      const tCtx = tmp.getContext('2d', { willReadFrequently: true })
      tCtx.drawImage(artImg, 0, 0, w, h)
      const imgData = tCtx.getImageData(0, 0, w, h)
      const outData = maskCtx.createImageData(w, h)
      for (let i = 0; i < imgData.data.length; i += 4) {
        const val = imgData.data[i + 3] > 127 ? 255 : 0
        outData.data[i] = val
        outData.data[i + 1] = val
        outData.data[i + 2] = val
        outData.data[i + 3] = 255
      }
      maskCtx.putImageData(outData, 0, 0)
    }

    initialMaskSnapshot = maskCtx.getImageData(0, 0, w, h)
    historyStack = [initialMaskSnapshot]
    historyIdx = 0
    updateHistoryFlags()
    await nextTick()
    renderDisplay()
  } finally {
    loadingCanvas.value = false
  }
}

watch(
  () => [props.modelValue, props.processedUrl, props.maskUrl],
  ([open]) => {
    if (open)
      initEditor()
  },
)

function canvasPointFromEvent(event) {
  const disp = displayCanvasRef.value
  if (!disp)
    return null

  const rect = disp.getBoundingClientRect()
  if (rect.width <= 0 || rect.height <= 0)
    return null

  return {
    x: ((event.clientX - rect.left) / rect.width) * disp.width,
    y: ((event.clientY - rect.top) / rect.height) * disp.height,
  }
}

function drawStroke(from, to) {
  if (!maskCtx || !maskCanvas)
    return

  const disp = displayCanvasRef.value
  const scaleFactor = disp ? (maskCanvas.width / Math.max(1, disp.getBoundingClientRect().width)) : 1
  const radiusPx = Math.max(2, brushSize.value * scaleFactor)

  maskCtx.save()
  maskCtx.lineCap = 'round'
  maskCtx.lineJoin = 'round'
  maskCtx.lineWidth = radiusPx
  maskCtx.strokeStyle = brushMode.value === 'keep' ? '#ffffff' : '#000000'
  maskCtx.fillStyle = maskCtx.strokeStyle
  maskCtx.beginPath()
  maskCtx.moveTo(from.x, from.y)
  maskCtx.lineTo(to.x, to.y)
  maskCtx.stroke()
  maskCtx.beginPath()
  maskCtx.arc(to.x, to.y, radiusPx * 0.5, 0, Math.PI * 2)
  maskCtx.fill()
  maskCtx.restore()
  renderDisplay()
}

function onPointerDown(event) {
  if (event.button !== 0 || !maskCtx)
    return

  event.currentTarget?.setPointerCapture?.(event.pointerId)
  const pt = canvasPointFromEvent(event)
  if (!pt)
    return

  isDrawing = true
  lastPt = pt
  drawStroke(pt, pt)
}

function onPointerMove(event) {
  if (!isDrawing || !lastPt)
    return

  const pt = canvasPointFromEvent(event)
  if (!pt)
    return

  drawStroke(lastPt, pt)
  lastPt = pt
}

function onPointerUp() {
  if (!isDrawing)
    return

  isDrawing = false
  lastPt = null
  pushHistory()
}

function handleUndo() {
  if (!canUndo.value || !maskCtx)
    return

  historyIdx--
  maskCtx.putImageData(historyStack[historyIdx], 0, 0)
  updateHistoryFlags()
  renderDisplay()
}

function handleRedo() {
  if (!canRedo.value || !maskCtx)
    return

  historyIdx++
  maskCtx.putImageData(historyStack[historyIdx], 0, 0)
  updateHistoryFlags()
  renderDisplay()
}

function handleRestore() {
  if (!initialMaskSnapshot || !maskCtx)
    return

  maskCtx.putImageData(initialMaskSnapshot, 0, 0)
  pushHistory()
  renderDisplay()
}

function handleSave() {
  if (!maskCanvas)
    return

  maskCanvas.toBlob(blob => {
    if (blob)
      emit('saveMask', blob)
  }, 'image/png')
}
</script>

<template>
  <VDialog
    v-model="dialogOpen"
    max-width="820"
    persistent
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-4 pb-2">
        <div class="d-flex align-center gap-2">
          <VIcon
            icon="tabler-brush"
            color="primary"
          />
          <span class="text-subtitle-1 font-weight-semibold">
            Chỉnh sửa Mask đường bế · {{ item?.label || 'Mẫu tem' }}
          </span>
        </div>
        <VBtn
          icon="tabler-x"
          size="small"
          variant="text"
          @click="dialogOpen = false"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <!-- Thanh công cụ cọ -->
        <div class="d-flex flex-wrap align-center justify-space-between gap-3 mb-3">
          <VBtnToggle
            v-model="brushMode"
            mandatory
            density="compact"
            color="primary"
            variant="outlined"
          >
            <VBtn
              value="keep"
              size="small"
              prepend-icon="tabler-plus"
            >
              Tô giữ vùng bế
            </VBtn>
            <VBtn
              value="erase"
              size="small"
              prepend-icon="tabler-eraser"
            >
              Tô xóa vùng thừa
            </VBtn>
          </VBtnToggle>

          <div
            class="d-flex align-center gap-2"
            style="min-width: 170px;"
          >
            <span class="text-caption text-medium-emphasis">Cỡ cọ:</span>
            <VSlider
              v-model="brushSize"
              :min="4"
              :max="80"
              :step="2"
              density="compact"
              hide-details
              color="primary"
            />
            <span class="text-caption font-weight-medium">{{ brushSize }}px</span>
          </div>

          <div class="d-flex align-center gap-1">
            <VBtnToggle
              v-model="backdrop"
              mandatory
              density="compact"
              variant="outlined"
            >
              <VBtn
                value="checker"
                size="x-small"
              >
                Ô cờ
              </VBtn>
              <VBtn
                value="light"
                size="x-small"
              >
                Sáng
              </VBtn>
              <VBtn
                value="dark"
                size="x-small"
              >
                Tối
              </VBtn>
            </VBtnToggle>

            <VBtn
              icon="tabler-arrow-back-up"
              size="small"
              variant="tonal"
              :disabled="!canUndo"
              title="Hoàn tác (Undo)"
              @click="handleUndo"
            />
            <VBtn
              icon="tabler-arrow-forward-up"
              size="small"
              variant="tonal"
              :disabled="!canRedo"
              title="Làm lại (Redo)"
              @click="handleRedo"
            />
            <VBtn
              size="small"
              variant="text"
              color="secondary"
              prepend-icon="tabler-restore"
              @click="handleRestore"
            >
              Khôi phục
            </VBtn>
          </div>
        </div>

        <!-- Vùng vẽ Canvas -->
        <div
          class="mask-canvas-stage rounded border d-flex align-center justify-center position-relative overflow-hidden"
          :class="backdropClass"
        >
          <VProgressCircular
            v-if="loadingCanvas"
            indeterminate
            color="primary"
          />
          <canvas
            v-show="!loadingCanvas"
            ref="displayCanvas"
            class="mask-canvas-el"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointercancel="onPointerUp"
          />
        </div>

        <div class="text-caption text-medium-emphasis mt-2">
          Vùng phủ <strong>màu hồng</strong> là phần mask được giữ để tính đường bế. Sửa mask không làm biến dạng hình in gốc.
        </div>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="text"
          color="secondary"
          @click="dialogOpen = false"
        >
          Hủy
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-check"
          :loading="saving"
          @click="handleSave"
        >
          Áp dụng Mask & Dựng lại đường bế
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.mask-canvas-stage {
  height: 440px;
  touch-action: none;
}

.mask-canvas-el {
  max-width: 100%;
  max-height: 100%;
  cursor: crosshair;
  display: block;
}

.mask-bg--checker {
  background-color: #f1f5f9;
  background-image:
    linear-gradient(45deg, #cbd5e1 25%, transparent 25%),
    linear-gradient(-45deg, #cbd5e1 25%, transparent 25%),
    linear-gradient(45deg, transparent 75%, #cbd5e1 75%),
    linear-gradient(-45deg, transparent 75%, #cbd5e1 75%);
  background-size: 16px 16px;
  background-position: 0 0, 0 8px, 8px -8px, -8px 0;
}

.mask-bg--light {
  background-color: #ffffff;
}

.mask-bg--dark {
  background-color: #0f172a;
}
</style>
