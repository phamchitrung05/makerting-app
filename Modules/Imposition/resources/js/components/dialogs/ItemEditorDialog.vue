<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Chỉnh sửa riêng từng mẫu tem (`ItemEditorDialog`)
  gồm 2 cột rộng kiểu Studio:
  - Trái: Khung xem ảnh & đường bế phóng lớn (Zoom/Pan, chuyển nền,
    Chấm màu trực tiếp trên ảnh & chế độ Cọ Mask tích hợp thẳng).
  - Phải: 3 khối gọn (1) Tách nền, (2) Gia viền nền đồng màu, (3) Đường bế
    & Preflight + Tải PNG duyệt.
  =====================================================================
-->
<script setup>
import { computed, nextTick, reactive, shallowRef, useTemplateRef, watch } from 'vue'
import CutlinePreflightCard from '../studio/CutlinePreflightCard.vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  item: { type: Object, default: null },
  projectOffsetMm: { type: Number, default: -0.5 },
  processedUrl: { type: String, default: null },
  originalUrl: { type: String, default: null },
  maskUrl: { type: String, default: null },
  analyzing: { type: Boolean, default: false },
  downloadingProof: { type: String, default: null },
  aiBgAvailable: { type: Boolean, default: false },
})

const emit = defineEmits([
  'update:modelValue',
  'applyPreview',
  'applyAndClose',
  'saveMask',
  'downloadProof',
])

const dialogOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

// Chế độ con trỏ trên canvas lớn: 'view' | 'pick_border' | 'pick_bg' | 'mask_brush'
const toolMode = shallowRef('view')
const previewBackdrop = shallowRef('checker') // 'checker' | 'light' | 'dark'
const showCutline = shallowRef(true)
const showAdvancedCutline = shallowRef(false)
const zoom = shallowRef(1)
const panX = shallowRef(0)
const panY = shallowRef(0)
const isPanning = shallowRef(false)
const hasAppliedChanges = shallowRef(false)

// Kính lúp màu khi rê chuột ở chế độ Chấm màu
const hoverColor = shallowRef(null)
const hoverCoords = reactive({ x: 0, y: 0, visible: false })

// Trạng thái Cọ Mask tích hợp
const maskCanvasRef = useTemplateRef('maskDisplayCanvas')
const brushMode = shallowRef('keep') // 'keep' | 'erase'
const brushSize = shallowRef(24)
const loadingMask = shallowRef(false)
const canUndoMask = shallowRef(false)
const canRedoMask = shallowRef(false)

let panStart = { x: 0, y: 0, panX: 0, panY: 0 }
let sampleCanvas = null
let sampleCtx = null
let sampleLoadedUrl = null

// Trạng thái nội bộ cho Cọ Mask
let maskOffscreen = null
let maskOffCtx = null
let maskArtImg = null
let maskInitialSnap = null
let maskHistory = []
let maskHistoryIdx = -1
let isDrawingMask = false
let lastMaskPt = null

const form = reactive({
  bg_removal_mode: 'none',
  bg_tolerance: 15,
  bg_seed_color: '',
  bg_seed_point: null,
  remove_inner_holes: false,
  border_mm: 0,
  border_color: '#FFFFFF',
  border_size_mode: 'keep_size',
  dimension_mode: 'artwork_size',
  cut_mode: 'single_outer',
  close_gap_mm: 0,
  bezier_error_mm: 0.18,
})

const quickBorders = [0, 1, 1.5, 2, 3]
const quickColors = ['#FFFFFF', '#FAF7EB', '#FEF3C7', '#F3F4F6', '#000000']

const dimensionModeOptions = [
  { title: 'Khóa hình in (Artwork)', value: 'artwork_size' },
  { title: 'Khóa thành phẩm (Cut)', value: 'cut_size' },
  { title: 'Gọn trong khung (Fit Box)', value: 'fit_box' },
]

const cutModeOptions = [
  { title: '1 tem liền (Single Outer)', value: 'single_outer' },
  { title: 'Bế rời từng đối tượng', value: 'split_objects' },
]

const SHAPE_LABELS = {
  circle: 'Tròn',
  rectangle: 'Vuông/CN',
  ellipse: 'Elip',
  freeform: 'Bế theo viền',
}

function syncFormFromItem(item) {
  if (!item)
    return

  form.bg_removal_mode = item.bg_removal_mode || 'none'
  form.bg_tolerance = Number(item.bg_tolerance ?? 15)
  form.bg_seed_color = ''
  form.bg_seed_point = null
  form.remove_inner_holes = Boolean(item.remove_inner_holes)
  form.border_mm = Number(item.border_mm ?? 0)
  form.border_color = String(item.border_color || '#FFFFFF').toUpperCase()
  form.border_size_mode = item.border_size_mode || 'keep_size'
  form.dimension_mode = item.dimension_mode || 'artwork_size'
  form.cut_mode = item.cut_mode || 'single_outer'
  form.close_gap_mm = Number(item.close_gap_mm ?? 0)
  form.bezier_error_mm = Number(item.bezier_error_mm ?? 0.18)
}

watch(
  () => [props.modelValue, props.item?.id],
  ([open]) => {
    if (open && props.item) {
      syncFormFromItem(props.item)
      toolMode.value = 'view'
      zoom.value = 1
      panX.value = 0
      panY.value = 0
      hasAppliedChanges.value = false
    }
  },
  { immediate: true },
)

const activeImageUrl = computed(() => {
  if (toolMode.value === 'pick_bg' && props.originalUrl)
    return props.originalUrl

  return props.processedUrl || props.originalUrl || null
})

watch(activeImageUrl, url => {
  sampleLoadedUrl = null
  if (url && (toolMode.value === 'pick_border' || toolMode.value === 'pick_bg'))
    prepareSampleCanvas(url)
})

watch(toolMode, async nextMode => {
  hoverCoords.visible = false
  if (nextMode === 'pick_border' || nextMode === 'pick_bg') {
    if (activeImageUrl.value)
      await prepareSampleCanvas(activeImageUrl.value)
  } else if (nextMode === 'mask_brush') {
    await nextTick()
    await initMaskCanvas()
  }
})

const backdropClass = computed(() => {
  if (previewBackdrop.value === 'dark')
    return 'editor-bg--dark'
  if (previewBackdrop.value === 'light')
    return 'editor-bg--light'

  return 'editor-bg--checker'
})

const svgViewBox = computed(() => {
  const it = props.item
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
  const pad = Math.max(spanW, spanH) * 0.08

  return `${(minX - pad).toFixed(2)} ${(minY - pad).toFixed(2)} ${(spanW + pad * 2).toFixed(2)} ${(spanH + pad * 2).toFixed(2)}`
})

const contourTransform = computed(() => {
  const ox = Number(props.item?.contour_origin_mm?.x ?? 0)
  const oy = Number(props.item?.contour_origin_mm?.y ?? 0)

  return `translate(${ox.toFixed(3)} ${oy.toFixed(3)})`
})

const effectiveCutOffsetSummary = computed(() => {
  const b = Number(form.border_mm) || 0
  const off = Number(props.projectOffsetMm) || 0
  if (b <= 0.01)
    return null

  const visibleBorder = b + off
  const safetyMargin = Math.max(0, -off)
  if (off < 0) {
    return `Với Offset bế ${off} mm: đường bế nằm ngoài hình gốc ${visibleBorder >= 0 ? `+${visibleBorder.toFixed(1)}` : visibleBorder.toFixed(1)} mm và dư ${safetyMargin.toFixed(1)} mm nền màu chống lẹm dao.`
  }

  return `Lớp nền màu bọc quanh hình +${b.toFixed(1)} mm, đường bế nằm cách thêm +${off.toFixed(1)} mm.`
})

const isEyedropperMode = computed(() => toolMode.value === 'pick_border' || toolMode.value === 'pick_bg')

function dpiColor(status) {
  if (status === 'good')
    return 'success'
  if (status === 'medium')
    return 'warning'

  return 'error'
}

function loadHtmlImage(url) {
  return new Promise((resolve, reject) => {
    const img = new Image()
    img.crossOrigin = 'anonymous'
    img.onload = () => resolve(img)
    img.onerror = reject
    img.src = url
  })
}

async function prepareSampleCanvas(url) {
  if (!url || sampleLoadedUrl === url)
    return

  try {
    const img = await loadHtmlImage(url)
    const w = img.naturalWidth || 512
    const h = img.naturalHeight || 512
    sampleCanvas = document.createElement('canvas')
    sampleCanvas.width = w
    sampleCanvas.height = h
    sampleCtx = sampleCanvas.getContext('2d', { willReadFrequently: true })
    sampleCtx.drawImage(img, 0, 0, w, h)
    sampleLoadedUrl = url
  } catch {
    sampleCanvas = null
    sampleCtx = null
  }
}

function rgbToHex(r, g, b) {
  return `#${[r, g, b].map(v => Math.max(0, Math.min(255, Math.round(v))).toString(16).padStart(2, '0')).join('').toUpperCase()}`
}

function sampleColorAtSvgEvent(event) {
  if (!sampleCanvas || !sampleCtx || !props.item)
    return null

  const svg = event.currentTarget
  if (!svg || typeof svg.getScreenCTM !== 'function')
    return null

  const pt = svg.createSVGPoint()
  pt.x = event.clientX
  pt.y = event.clientY
  const ctm = svg.getScreenCTM()
  if (!ctm)
    return null

  const local = pt.matrixTransform(ctm.inverse())
  const aw = Number(props.item.artwork_width_mm) || 100
  const ah = Number(props.item.artwork_height_mm) || 100
  const nx = local.x / aw
  const ny = local.y / ah
  if (nx < 0 || nx > 1 || ny < 0 || ny > 1)
    return null

  const px = Math.min(sampleCanvas.width - 1, Math.max(0, Math.floor(nx * sampleCanvas.width)))
  const py = Math.min(sampleCanvas.height - 1, Math.max(0, Math.floor(ny * sampleCanvas.height)))
  const data = sampleCtx.getImageData(px, py, 1, 1).data
  if (data[3] < 10)
    return null

  return {
    hex: rgbToHex(data[0], data[1], data[2]),
    norm: [Number(nx.toFixed(4)), Number(ny.toFixed(4))],
  }
}

function onSvgPointerMove(event) {
  if (isEyedropperMode.value) {
    const sampled = sampleColorAtSvgEvent(event)
    if (sampled) {
      hoverColor.value = sampled.hex
      hoverCoords.x = event.clientX + 16
      hoverCoords.y = event.clientY - 12
      hoverCoords.visible = true
    } else {
      hoverCoords.visible = false
    }
    return
  }

  if (isPanning.value) {
    panX.value = panStart.panX + (event.clientX - panStart.x)
    panY.value = panStart.panY + (event.clientY - panStart.y)
  }
}

function onSvgPointerDown(event) {
  if (isEyedropperMode.value) {
    const sampled = sampleColorAtSvgEvent(event)
    if (!sampled)
      return

    if (toolMode.value === 'pick_border') {
      form.border_color = sampled.hex
      if (Number(form.border_mm) <= 0.01)
        form.border_mm = 1.5
    } else if (toolMode.value === 'pick_bg') {
      form.bg_removal_mode = 'flood_fill'
      form.bg_seed_color = sampled.hex
      form.bg_seed_point = sampled.norm
    }
    toolMode.value = 'view'
    hoverCoords.visible = false
    return
  }

  isPanning.value = true
  panStart = { x: event.clientX, y: event.clientY, panX: panX.value, panY: panY.value }
}

function onSvgPointerUp() {
  isPanning.value = false
}

function onViewportWheel(event) {
  if (toolMode.value === 'mask_brush')
    return

  event.preventDefault()
  const delta = event.deltaY < 0 ? 1.12 : 0.89
  zoom.value = Math.max(0.5, Math.min(6, Number((zoom.value * delta).toFixed(3))))
}

function resetZoom() {
  zoom.value = 1
  panX.value = 0
  panY.value = 0
}

// =====================================================================
// CỌ MASK TÍCH HỢP TRỰC TIẾP TRONG DIALOG (không mở Dialog chồng Dialog)
// =====================================================================
function updateMaskHistoryFlags() {
  canUndoMask.value = maskHistoryIdx > 0
  canRedoMask.value = maskHistoryIdx >= 0 && maskHistoryIdx < maskHistory.length - 1
}

function pushMaskHistory() {
  if (!maskOffCtx || !maskOffscreen)
    return

  const snap = maskOffCtx.getImageData(0, 0, maskOffscreen.width, maskOffscreen.height)
  maskHistory = maskHistory.slice(0, maskHistoryIdx + 1)
  maskHistory.push(snap)
  if (maskHistory.length > 16)
    maskHistory.shift()
  maskHistoryIdx = maskHistory.length - 1
  updateMaskHistoryFlags()
}

function renderMaskDisplay() {
  const disp = maskCanvasRef.value
  if (!disp || !maskOffscreen || !maskArtImg)
    return

  const w = maskOffscreen.width
  const h = maskOffscreen.height
  if (disp.width !== w || disp.height !== h) {
    disp.width = w
    disp.height = h
  }

  const ctx = disp.getContext('2d')
  ctx.clearRect(0, 0, w, h)
  ctx.drawImage(maskArtImg, 0, 0, w, h)

  const maskData = maskOffCtx.getImageData(0, 0, w, h)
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

async function initMaskCanvas() {
  const artUrl = props.processedUrl || props.originalUrl
  if (!artUrl)
    return

  loadingMask.value = true
  try {
    maskArtImg = await loadHtmlImage(artUrl)
    const w = maskArtImg.naturalWidth || Number(props.item?.trim_width_px) || 512
    const h = maskArtImg.naturalHeight || Number(props.item?.trim_height_px) || 512

    maskOffscreen = document.createElement('canvas')
    maskOffscreen.width = w
    maskOffscreen.height = h
    maskOffCtx = maskOffscreen.getContext('2d', { willReadFrequently: true })
    maskOffCtx.fillStyle = '#000000'
    maskOffCtx.fillRect(0, 0, w, h)

    if (props.maskUrl) {
      const mImg = await loadHtmlImage(props.maskUrl)
      maskOffCtx.drawImage(mImg, 0, 0, w, h)
    } else {
      const tmp = document.createElement('canvas')
      tmp.width = w
      tmp.height = h
      const tCtx = tmp.getContext('2d', { willReadFrequently: true })
      tCtx.drawImage(maskArtImg, 0, 0, w, h)
      const imgData = tCtx.getImageData(0, 0, w, h)
      const outData = maskOffCtx.createImageData(w, h)
      for (let i = 0; i < imgData.data.length; i += 4) {
        const val = imgData.data[i + 3] > 127 ? 255 : 0
        outData.data[i] = val
        outData.data[i + 1] = val
        outData.data[i + 2] = val
        outData.data[i + 3] = 255
      }
      maskOffCtx.putImageData(outData, 0, 0)
    }

    maskInitialSnap = maskOffCtx.getImageData(0, 0, w, h)
    maskHistory = [maskInitialSnap]
    maskHistoryIdx = 0
    updateMaskHistoryFlags()
    await nextTick()
    renderMaskDisplay()
  } finally {
    loadingMask.value = false
  }
}

function getMaskPoint(event) {
  const disp = maskCanvasRef.value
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

function drawMaskStroke(from, to) {
  if (!maskOffCtx)
    return

  maskOffCtx.save()
  maskOffCtx.strokeStyle = brushMode.value === 'keep' ? '#ffffff' : '#000000'
  maskOffCtx.fillStyle = maskOffCtx.strokeStyle
  maskOffCtx.lineCap = 'round'
  maskOffCtx.lineJoin = 'round'
  maskOffCtx.lineWidth = Math.max(2, Number(brushSize.value))

  maskOffCtx.beginPath()
  maskOffCtx.moveTo(from.x, from.y)
  maskOffCtx.lineTo(to.x, to.y)
  maskOffCtx.stroke()
  maskOffCtx.restore()
  renderMaskDisplay()
}

function onMaskPointerDown(event) {
  const pt = getMaskPoint(event)
  if (!pt)
    return

  isDrawingMask = true
  lastMaskPt = pt
  drawMaskStroke(pt, { x: pt.x + 0.01, y: pt.y + 0.01 })
}

function onMaskPointerMove(event) {
  if (!isDrawingMask)
    return

  const pt = getMaskPoint(event)
  if (!pt || !lastMaskPt)
    return

  drawMaskStroke(lastMaskPt, pt)
  lastMaskPt = pt
}

function onMaskPointerUp() {
  if (!isDrawingMask)
    return

  isDrawingMask = false
  lastMaskPt = null
  pushMaskHistory()
}

function undoMask() {
  if (!canUndoMask.value || !maskOffCtx)
    return

  maskHistoryIdx -= 1
  maskOffCtx.putImageData(maskHistory[maskHistoryIdx], 0, 0)
  updateMaskHistoryFlags()
  renderMaskDisplay()
}

function redoMask() {
  if (!canRedoMask.value || !maskOffCtx)
    return

  maskHistoryIdx += 1
  maskOffCtx.putImageData(maskHistory[maskHistoryIdx], 0, 0)
  updateMaskHistoryFlags()
  renderMaskDisplay()
}

function resetMask() {
  if (!maskInitialSnap || !maskOffCtx)
    return

  maskOffCtx.putImageData(maskInitialSnap, 0, 0)
  pushMaskHistory()
  renderMaskDisplay()
}

function handleSaveMaskBrush() {
  if (!maskOffscreen || !props.item)
    return

  maskOffscreen.toBlob(blob => {
    if (!blob)
      return

    hasAppliedChanges.value = true
    emit('saveMask', {
      itemId: props.item.id,
      maskBlob: blob,
      options: buildAnalyzeOptions(false),
    })
    toolMode.value = 'view'
  }, 'image/png')
}

function buildAnalyzeOptions(autoPreview = false) {
  const cleanHex = /^#[0-9A-Fa-f]{6}$/.test(String(form.border_color || '').trim())
    ? String(form.border_color).trim().toUpperCase()
    : '#FFFFFF'

  return {
    bg_removal_mode: form.bg_removal_mode,
    bg_tolerance: Number(form.bg_tolerance ?? 15),
    bg_seed_color: form.bg_seed_color || undefined,
    bg_seed_point: form.bg_seed_point || undefined,
    remove_inner_holes: Boolean(form.remove_inner_holes),
    border_mm: Math.max(0, Math.min(10, Number(form.border_mm) || 0)),
    border_color: cleanHex,
    border_size_mode: form.border_size_mode || 'keep_size',
    dimension_mode: form.dimension_mode,
    cut_mode: form.cut_mode,
    close_gap_mm: Number(form.close_gap_mm ?? 0),
    bezier_error_mm: Number(form.bezier_error_mm ?? 0.18),
    auto_preview: autoPreview,
  }
}

function handlePreviewItemOnly() {
  if (!props.item)
    return

  hasAppliedChanges.value = true
  emit('applyPreview', {
    itemId: props.item.id,
    options: buildAnalyzeOptions(false),
  })
}

function handleApplyAndClose() {
  if (!props.item)
    return

  emit('applyAndClose', {
    itemId: props.item.id,
    options: buildAnalyzeOptions(true),
  })
}

function handleQuickBorderColor(hex) {
  form.border_color = hex
  if (Number(form.border_mm) <= 0.01)
    form.border_mm = 1.5
}
</script>

<template>
  <VDialog
    v-model="dialogOpen"
    max-width="1240"
    :persistent="analyzing"
    scrollable
  >
    <VCard
      v-if="item"
      class="item-editor-card d-flex flex-column"
    >
      <!-- Thanh tiêu đề -->
      <VCardTitle class="d-flex align-center justify-space-between gap-2 py-3 px-4 border-b flex-shrink-0">
        <div class="d-flex flex-wrap align-center gap-2 min-w-0">
          <VIcon
            icon="tabler-wand"
            color="primary"
            size="20"
          />
          <span class="text-subtitle-1 font-weight-semibold text-truncate">
            Chỉnh sửa mẫu tem: {{ item.label }}
          </span>
          <VChip
            size="x-small"
            variant="tonal"
            color="primary"
          >
            {{ SHAPE_LABELS[item.cut_shape || item.detected_shape] || 'Bế theo viền' }}
          </VChip>
          <VChip
            size="x-small"
            variant="tonal"
            :color="dpiColor(item.dpi_status)"
          >
            {{ item.effective_dpi ? `${Math.round(item.effective_dpi)} DPI` : 'Chưa đo DPI' }}
          </VChip>
          <VChip
            v-if="Number(form.border_mm) > 0.01"
            size="x-small"
            variant="tonal"
            color="warning"
          >
            <span
              class="color-dot mr-1"
              :style="{ backgroundColor: form.border_color }"
            />
            Gia viền +{{ Number(form.border_mm).toFixed(1) }} mm
          </VChip>
        </div>

        <VBtn
          icon="tabler-x"
          size="small"
          variant="text"
          :disabled="analyzing"
          @click="dialogOpen = false"
        />
      </VCardTitle>

      <!-- Thân 2 cột: Trái là Canvas lớn, Phải là bảng điều khiển -->
      <div class="editor-body d-flex flex-grow-1 min-h-0 overflow-hidden">
        <!-- CỘT TRÁI: Canvas phóng lớn + Chấm màu + Cọ Mask -->
        <div class="editor-canvas-col d-flex flex-column flex-grow-1 min-w-0 border-e">
          <!-- Thanh công cụ Canvas -->
          <div class="d-flex flex-wrap align-center justify-space-between gap-2 px-3 py-2 border-b bg-surface flex-shrink-0">
            <div class="d-flex flex-wrap align-center gap-1">
              <VBtn
                size="x-small"
                :variant="toolMode === 'view' ? 'flat' : 'tonal'"
                :color="toolMode === 'view' ? 'primary' : 'secondary'"
                prepend-icon="tabler-hand-move"
                @click="toolMode = 'view'"
              >
                Xem &amp; Zoom
              </VBtn>
              <VBtn
                size="x-small"
                :variant="toolMode === 'pick_border' ? 'flat' : 'tonal'"
                :color="toolMode === 'pick_border' ? 'warning' : 'secondary'"
                prepend-icon="tabler-color-picker"
                @click="toolMode = toolMode === 'pick_border' ? 'view' : 'pick_border'"
              >
                Chấm màu viền
              </VBtn>
              <VBtn
                size="x-small"
                :variant="toolMode === 'mask_brush' ? 'flat' : 'tonal'"
                :color="toolMode === 'mask_brush' ? 'primary' : 'secondary'"
                prepend-icon="tabler-brush"
                @click="toolMode = toolMode === 'mask_brush' ? 'view' : 'mask_brush'"
              >
                Cọ Mask
              </VBtn>
            </div>

            <div class="d-flex align-center gap-1">
              <template v-if="toolMode !== 'mask_brush'">
                <VBtn
                  size="x-small"
                  variant="tonal"
                  color="secondary"
                  icon="tabler-minus"
                  title="Thu nhỏ"
                  @click="zoom = Math.max(0.5, Number((zoom / 1.2).toFixed(2)))"
                />
                <span class="text-caption font-weight-medium px-1" style="min-width: 44px; text-align: center;">
                  {{ Math.round(zoom * 100) }}%
                </span>
                <VBtn
                  size="x-small"
                  variant="tonal"
                  color="secondary"
                  icon="tabler-plus"
                  title="Phóng to"
                  @click="zoom = Math.min(6, Number((zoom * 1.2).toFixed(2)))"
                />
                <VBtn
                  size="x-small"
                  variant="text"
                  color="secondary"
                  title="Vừa khung"
                  @click="resetZoom"
                >
                  Fit
                </VBtn>

                <VDivider vertical class="mx-1" />

                <VBtn
                  size="x-small"
                  :variant="showCutline ? 'tonal' : 'text'"
                  :color="showCutline ? 'pink' : 'secondary'"
                  prepend-icon="tabler-scissors"
                  @click="showCutline = !showCutline"
                >
                  Đường bế
                </VBtn>
              </template>

              <VDivider vertical class="mx-1" />

              <VBtn
                size="x-small"
                :variant="previewBackdrop === 'checker' ? 'flat' : 'tonal'"
                :color="previewBackdrop === 'checker' ? 'primary' : 'secondary'"
                icon="tabler-grid-dots"
                title="Nền ô cờ"
                @click="previewBackdrop = 'checker'"
              />
              <VBtn
                size="x-small"
                :variant="previewBackdrop === 'light' ? 'flat' : 'tonal'"
                :color="previewBackdrop === 'light' ? 'primary' : 'secondary'"
                icon="tabler-sun"
                title="Nền sáng"
                @click="previewBackdrop = 'light'"
              />
              <VBtn
                size="x-small"
                :variant="previewBackdrop === 'dark' ? 'flat' : 'tonal'"
                :color="previewBackdrop === 'dark' ? 'primary' : 'secondary'"
                icon="tabler-moon"
                title="Nền tối"
                @click="previewBackdrop = 'dark'"
              />
            </div>
          </div>

          <!-- Thanh phụ khi bật Chế độ Chấm màu -->
          <div
            v-if="isEyedropperMode"
            class="d-flex align-center justify-space-between gap-2 px-3 py-1.5 bg-warning-subtle border-b text-caption flex-shrink-0"
          >
            <div class="d-flex align-center gap-2">
              <VIcon icon="tabler-color-picker" size="16" color="warning" />
              <span v-if="toolMode === 'pick_border'">
                <strong>Đang chấm màu Gia viền:</strong> Click trực tiếp vào vùng màu nền trên ảnh (vd màu vàng kem) để lấy mã màu.
              </span>
              <span v-else>
                <strong>Đang chấm màu Nền cần tách:</strong> Click vào vùng màu nền ngoài cần xóa trên ảnh gốc.
              </span>
            </div>
            <VBtn
              size="x-small"
              variant="text"
              color="secondary"
              @click="toolMode = 'view'"
            >
              Hủy
            </VBtn>
          </div>

          <!-- Thanh phụ khi bật Cọ Mask -->
          <div
            v-if="toolMode === 'mask_brush'"
            class="d-flex flex-wrap align-center justify-space-between gap-2 px-3 py-1.5 bg-surface border-b flex-shrink-0"
          >
            <div class="d-flex align-center gap-1">
              <VBtn
                size="x-small"
                :variant="brushMode === 'keep' ? 'flat' : 'tonal'"
                color="success"
                prepend-icon="tabler-brush"
                @click="brushMode = 'keep'"
              >
                Tô giữ
              </VBtn>
              <VBtn
                size="x-small"
                :variant="brushMode === 'erase' ? 'flat' : 'tonal'"
                color="error"
                prepend-icon="tabler-eraser"
                @click="brushMode = 'erase'"
              >
                Tô xóa
              </VBtn>
              <span class="text-caption text-medium-emphasis ml-2">Cỡ cọ: {{ brushSize }}px</span>
              <VSlider
                v-model="brushSize"
                :min="4"
                :max="80"
                :step="2"
                hide-details
                density="compact"
                style="width: 110px;"
              />
            </div>

            <div class="d-flex align-center gap-1">
              <VBtn
                size="x-small"
                variant="tonal"
                color="secondary"
                icon="tabler-arrow-back-up"
                :disabled="!canUndoMask"
                title="Hoàn tác"
                @click="undoMask"
              />
              <VBtn
                size="x-small"
                variant="tonal"
                color="secondary"
                icon="tabler-arrow-forward-up"
                :disabled="!canRedoMask"
                title="Làm lại"
                @click="redoMask"
              />
              <VBtn
                size="x-small"
                variant="text"
                color="secondary"
                @click="resetMask"
              >
                Khôi phục
              </VBtn>
              <VBtn
                size="x-small"
                color="primary"
                variant="flat"
                prepend-icon="tabler-check"
                :loading="analyzing"
                @click="handleSaveMaskBrush"
              >
                Lưu Mask
              </VBtn>
            </div>
          </div>

          <!-- Vùng hiển thị ảnh & đường bế lớn -->
          <div
            class="editor-viewport flex-grow-1 position-relative d-flex align-center justify-center overflow-hidden"
            :class="[
              backdropClass,
              {
                'cursor-eyedropper': isEyedropperMode,
                'cursor-grab': toolMode === 'view' && !isPanning,
                'cursor-grabbing': toolMode === 'view' && isPanning,
              },
            ]"
            @wheel="onViewportWheel"
          >
            <!-- Loading overlay -->
            <div
              v-if="analyzing || loadingMask"
              class="editor-loading-overlay d-flex flex-column align-center justify-center gap-2"
            >
              <VProgressCircular indeterminate color="primary" size="36" />
              <span class="text-body-2 font-weight-medium">
                {{ loadingMask ? 'Đang nạp lớp Mask...' : 'Đang xử lý ảnh & dựng đường bế...' }}
              </span>
            </div>

            <!-- Chế độ Cọ Mask -->
            <div
              v-if="toolMode === 'mask_brush'"
              class="w-100 h-100 d-flex align-center justify-center pa-4 overflow-auto"
            >
              <canvas
                ref="maskDisplayCanvas"
                class="mask-edit-canvas"
                @pointerdown.prevent="onMaskPointerDown"
                @pointermove.prevent="onMaskPointerMove"
                @pointerup="onMaskPointerUp"
                @pointerleave="onMaskPointerUp"
              />
            </div>

            <!-- Chế độ Xem / Zoom / Chấm màu -->
            <div
              v-else
              class="editor-stage"
              :style="{
                transform: `translate(${panX}px, ${panY}px) scale(${zoom})`,
              }"
            >
              <svg
                v-if="activeImageUrl"
                :viewBox="svgViewBox"
                preserveAspectRatio="xMidYMid meet"
                class="editor-svg"
                @pointerdown="onSvgPointerDown"
                @pointermove="onSvgPointerMove"
                @pointerup="onSvgPointerUp"
                @pointerleave="() => { onSvgPointerUp(); hoverCoords.visible = false }"
              >
                <image
                  :href="activeImageUrl"
                  x="0"
                  y="0"
                  :width="Number(item.artwork_width_mm) || Number(item.contour_viewbox_mm?.width) || 100"
                  :height="Number(item.artwork_height_mm) || Number(item.contour_viewbox_mm?.height) || 100"
                  preserveAspectRatio="none"
                />
                <path
                  v-if="showCutline && item.contour_svg_path && toolMode !== 'pick_bg'"
                  :d="item.contour_svg_path"
                  :transform="contourTransform"
                  fill="none"
                  stroke="#ec4899"
                  stroke-width="0.35"
                  vector-effect="non-scaling-stroke"
                  style="stroke-width: 2px;"
                />
              </svg>
            </div>

            <!-- Tooltip kính lúp mã màu khi rê chuột ở chế độ Chấm màu -->
            <Teleport to="body">
              <div
                v-if="isEyedropperMode && hoverCoords.visible && hoverColor"
                class="eyedropper-pill elevation-4"
                :style="{ left: `${hoverCoords.x}px`, top: `${hoverCoords.y}px` }"
              >
                <span
                  class="eyedropper-swatch"
                  :style="{ backgroundColor: hoverColor }"
                />
                <span class="text-caption font-weight-semibold">{{ hoverColor }}</span>
              </div>
            </Teleport>
          </div>
        </div>

        <!-- CỘT PHẢI: 3 khối điều khiển rõ ràng -->
        <div class="editor-controls-col pa-4 overflow-y-auto flex-shrink-0">
          <!-- KHỐI 1: TÁCH NỀN -->
          <div class="mb-4">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-primary">
                1. Tách nền ảnh
              </span>
              <span class="text-caption text-medium-emphasis">
                Bước 1
              </span>
            </div>

            <div class="mode-grid-3 mb-3">
              <VBtn
                size="small"
                :variant="form.bg_removal_mode === 'none' ? 'flat' : 'tonal'"
                :color="form.bg_removal_mode === 'none' ? 'primary' : 'secondary'"
                @click="form.bg_removal_mode = 'none'"
              >
                Giữ gốc
              </VBtn>
              <VBtn
                size="small"
                :variant="form.bg_removal_mode === 'flood_fill' ? 'flat' : 'tonal'"
                :color="form.bg_removal_mode === 'flood_fill' ? 'primary' : 'secondary'"
                @click="form.bg_removal_mode = 'flood_fill'"
              >
                Tách biên
              </VBtn>
              <VBtn
                size="small"
                :variant="form.bg_removal_mode === 'ai_rembg' ? 'flat' : 'tonal'"
                :color="form.bg_removal_mode === 'ai_rembg' ? 'primary' : 'secondary'"
                :disabled="!aiBgAvailable"
                :title="aiBgAvailable ? 'Tách nền bằng AI' : 'Chưa bật AI trên máy chủ'"
                @click="form.bg_removal_mode = 'ai_rembg'"
              >
                AI
              </VBtn>
            </div>

            <template v-if="form.bg_removal_mode === 'flood_fill'">
              <div class="d-flex align-center justify-space-between text-caption mb-1">
                <span>Ngưỡng tách màu nền</span>
                <strong class="text-high-emphasis">{{ form.bg_tolerance }}</strong>
              </div>
              <VSlider
                v-model="form.bg_tolerance"
                :min="0"
                :max="60"
                :step="1"
                color="primary"
                hide-details
                density="compact"
                class="mb-2"
              />

              <div class="d-flex align-center justify-space-between gap-2 mb-2">
                <span class="text-caption text-medium-emphasis">Màu nền cần xóa:</span>
                <div class="d-flex align-center gap-1">
                  <input
                    v-model="form.bg_seed_color"
                    type="color"
                    class="color-picker-input"
                    title="Chọn màu nền cần xóa"
                  >
                  <VBtn
                    size="x-small"
                    :variant="toolMode === 'pick_bg' ? 'flat' : 'tonal'"
                    :color="toolMode === 'pick_bg' ? 'warning' : 'secondary'"
                    prepend-icon="tabler-color-picker"
                    @click="toolMode = toolMode === 'pick_bg' ? 'view' : 'pick_bg'"
                  >
                    Chấm nền
                  </VBtn>
                  <VBtn
                    v-if="form.bg_seed_color"
                    size="x-small"
                    variant="text"
                    icon="tabler-x"
                    title="Tự động góc ảnh"
                    @click="form.bg_seed_color = ''; form.bg_seed_point = null"
                  />
                </div>
              </div>

              <VSwitch
                v-model="form.remove_inner_holes"
                label="Tách lỗ trắng bên trong"
                density="compact"
                color="primary"
                hide-details
              />
            </template>
          </div>

          <VDivider class="my-4" />

          <!-- KHỐI 2: GIA VIỀN NỀN (TÍNH NĂNG MỚI) -->
          <div class="mb-4">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-primary">
                2. Gia viền nền xung quanh
              </span>
              <VChip
                size="x-small"
                :color="Number(form.border_mm) > 0.01 ? 'success' : 'secondary'"
                variant="tonal"
              >
                {{ Number(form.border_mm) > 0.01 ? `+${Number(form.border_mm).toFixed(1)} mm` : 'Đang tắt' }}
              </VChip>
            </div>

            <div class="d-flex flex-wrap gap-1 mb-2">
              <VChip
                v-for="mm in quickBorders"
                :key="mm"
                size="x-small"
                :variant="Math.abs(Number(form.border_mm) - mm) < 0.05 ? 'flat' : 'tonal'"
                :color="Math.abs(Number(form.border_mm) - mm) < 0.05 ? 'primary' : 'secondary'"
                class="cursor-pointer"
                @click="form.border_mm = mm"
              >
                {{ mm === 0 ? 'Tắt' : `+${mm} mm` }}
              </VChip>
            </div>

            <div class="d-flex align-center gap-2 mb-3">
              <VSlider
                v-model="form.border_mm"
                :min="0"
                :max="5"
                :step="0.1"
                color="primary"
                hide-details
                density="compact"
                class="flex-grow-1"
              />
              <VTextField
                v-model.number="form.border_mm"
                type="number"
                min="0"
                max="10"
                step="0.1"
                suffix="mm"
                density="compact"
                variant="outlined"
                hide-details
                style="max-width: 92px;"
              />
            </div>

            <div
              v-if="Number(form.border_mm) > 0.01"
              class="border-config-box rounded pa-3"
            >
              <!-- Chọn màu viền + Chấm màu trực tiếp -->
              <div class="text-caption font-weight-medium mb-1.5">
                Màu lớp nền gia viền
              </div>
              <div class="d-flex align-center gap-2 mb-2">
                <input
                  v-model="form.border_color"
                  type="color"
                  class="color-picker-input color-picker-input--lg"
                  title="Chọn màu viền"
                >
                <VTextField
                  v-model="form.border_color"
                  density="compact"
                  variant="outlined"
                  hide-details
                  placeholder="#FAF7EB"
                  style="max-width: 108px;"
                />
                <VBtn
                  size="small"
                  :variant="toolMode === 'pick_border' ? 'flat' : 'tonal'"
                  :color="toolMode === 'pick_border' ? 'warning' : 'primary'"
                  prepend-icon="tabler-color-picker"
                  class="flex-grow-1"
                  @click="toolMode = toolMode === 'pick_border' ? 'view' : 'pick_border'"
                >
                  Chấm ảnh
                </VBtn>
              </div>

              <!-- Chấm màu nhanh -->
              <div class="d-flex align-center gap-1.5 mb-3">
                <span class="text-caption text-disabled">Nhanh:</span>
                <button
                  v-for="hex in quickColors"
                  :key="hex"
                  type="button"
                  class="quick-swatch"
                  :class="{ 'quick-swatch--active': form.border_color.toUpperCase() === hex }"
                  :style="{ backgroundColor: hex }"
                  :title="hex"
                  @click="handleQuickBorderColor(hex)"
                />
              </div>

              <!-- Chế độ giữ kích thước hay mở rộng -->
              <div class="text-caption font-weight-medium mb-1">
                Xử lý kích thước tem
              </div>
              <VRadioGroup
                v-model="form.border_size_mode"
                density="compact"
                hide-details
                class="mb-2"
              >
                <VRadio
                  value="keep_size"
                  density="compact"
                >
                  <template #label>
                    <span class="text-caption">
                      <strong>Giữ nguyên cỡ tem đã nhập</strong> (thu nhẹ ruột vào)
                    </span>
                  </template>
                </VRadio>
                <VRadio
                  value="expand"
                  density="compact"
                >
                  <template #label>
                    <span class="text-caption">
                      <strong>Mở rộng thêm ra ngoài</strong> (+{{ (Number(form.border_mm) * 2).toFixed(1) }} mm)
                    </span>
                  </template>
                </VRadio>
              </VRadioGroup>

              <VAlert
                v-if="effectiveCutOffsetSummary"
                type="info"
                variant="tonal"
                density="compact"
                class="text-caption pa-2"
              >
                {{ effectiveCutOffsetSummary }}
              </VAlert>
            </div>
          </div>

          <VDivider class="my-4" />

          <!-- KHỐI 3: ĐƯỜNG BẾ & PREFLIGHT -->
          <div>
            <div
              class="d-flex align-center justify-space-between cursor-pointer mb-2"
              @click="showAdvancedCutline = !showAdvancedCutline"
            >
              <span class="text-caption font-weight-bold text-uppercase text-primary">
                3. Tinh chỉnh đường bế &amp; Preflight
              </span>
              <VIcon
                :icon="showAdvancedCutline ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                size="16"
              />
            </div>

            <div
              v-if="showAdvancedCutline"
              class="d-flex flex-column gap-2 mb-3"
            >
              <VSelect
                v-model="form.dimension_mode"
                :items="dimensionModeOptions"
                label="Cách tính kích thước"
                density="compact"
                variant="outlined"
                hide-details
              />
              <VSelect
                v-model="form.cut_mode"
                :items="cutModeOptions"
                label="Chế độ đường bế"
                density="compact"
                variant="outlined"
                hide-details
              />
              <div class="d-flex gap-2">
                <VTextField
                  v-model.number="form.close_gap_mm"
                  type="number"
                  min="0"
                  max="10"
                  step="0.5"
                  label="Đóng khe (mm)"
                  density="compact"
                  variant="outlined"
                  hide-details
                />
                <VTextField
                  v-model.number="form.bezier_error_mm"
                  type="number"
                  min="0.03"
                  max="1"
                  step="0.03"
                  label="Độ mượt (mm)"
                  density="compact"
                  variant="outlined"
                  hide-details
                />
              </div>
            </div>

            <CutlinePreflightCard
              :validation="item.validation"
              class="mb-2"
            />

            <div class="d-flex gap-2">
              <VBtn
                size="x-small"
                variant="tonal"
                color="success"
                prepend-icon="tabler-photo"
                class="flex-grow-1"
                :loading="downloadingProof === 'client_preview'"
                @click="emit('downloadProof', { item, variant: 'client_preview' })"
              >
                PNG sạch
              </VBtn>
              <VBtn
                size="x-small"
                variant="tonal"
                color="info"
                prepend-icon="tabler-vector-bezier"
                class="flex-grow-1"
                :loading="downloadingProof === 'tech_proof'"
                @click="emit('downloadProof', { item, variant: 'tech_proof' })"
              >
                PNG đường bế
              </VBtn>
            </div>
          </div>
        </div>
      </div>

      <!-- Footer -->
      <VCardActions class="d-flex flex-wrap align-center justify-space-between gap-2 px-4 py-3 border-t flex-shrink-0">
        <div class="text-caption text-medium-emphasis">
          Hình in:
          <strong class="text-high-emphasis">
            {{ item.artwork_width_mm ? `${Number(item.artwork_width_mm).toFixed(1)} × ${Number(item.artwork_height_mm).toFixed(1)} mm` : '—' }}
          </strong>
          <span class="mx-1">·</span>
          Đường bế:
          <strong class="text-high-emphasis">
            {{ item.cut_width_mm ? `${Number(item.cut_width_mm).toFixed(1)} × ${Number(item.cut_height_mm).toFixed(1)} mm` : '—' }}
          </strong>
          <span v-if="item.anchor_count" class="mx-1">· {{ item.anchor_count }} điểm neo</span>
        </div>

        <div class="d-flex align-center gap-2">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="analyzing"
            @click="dialogOpen = false"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="tonal"
            color="primary"
            prepend-icon="tabler-refresh"
            :loading="analyzing"
            @click="handlePreviewItemOnly"
          >
            Xem trước thay đổi
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-check"
            :loading="analyzing"
            @click="handleApplyAndClose"
          >
            Áp dụng &amp; Quay lại bình bài
          </VBtn>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.item-editor-card {
  height: 88vh;
  max-height: 88vh;
}

.editor-body {
  min-height: 0;
}

.editor-controls-col {
  width: 360px;
  max-width: 100%;
  background: rgb(var(--v-theme-surface));
}

.editor-viewport {
  user-select: none;
}

.editor-bg--checker {
  background-color: #f3f4f6;
  background-image:
    linear-gradient(45deg, #e5e7eb 25%, transparent 25%),
    linear-gradient(-45deg, #e5e7eb 25%, transparent 25%),
    linear-gradient(45deg, transparent 75%, #e5e7eb 75%),
    linear-gradient(-45deg, transparent 75%, #e5e7eb 75%);
  background-size: 16px 16px;
  background-position: 0 0, 0 8px, 8px -8px, -8px 0;
}

.editor-bg--light {
  background-color: #ffffff;
}

.editor-bg--dark {
  background-color: #18181b;
}

.editor-stage {
  width: 100%;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  transform-origin: center center;
  transition: transform 0.04s linear;
}

.editor-svg {
  max-width: 100%;
  max-height: 100%;
  width: 100%;
  height: 100%;
}

.mask-edit-canvas {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
  cursor: crosshair;
  border-radius: 6px;
  box-shadow: 0 4px 18px rgba(0, 0, 0, 0.14);
}

.editor-loading-overlay {
  position: absolute;
  inset: 0;
  z-index: 10;
  background: rgba(var(--v-theme-surface), 0.72);
  backdrop-filter: blur(2px);
}

.cursor-eyedropper {
  cursor: crosshair;
}

.cursor-grab {
  cursor: grab;
}

.cursor-grabbing {
  cursor: grabbing;
}

.mode-grid-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 6px;
}

.border-config-box {
  background: rgba(var(--v-theme-primary), 0.04);
  border: 1px solid rgba(var(--v-theme-primary), 0.15);
}

.color-picker-input {
  width: 30px;
  height: 28px;
  padding: 1px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  background: transparent;
  cursor: pointer;
}

.color-picker-input--lg {
  width: 38px;
  height: 36px;
}

.quick-swatch {
  width: 22px;
  height: 22px;
  border-radius: 999px;
  border: 1px solid rgba(0, 0, 0, 0.22);
  cursor: pointer;
  transition: transform 0.12s ease;
}

.quick-swatch:hover {
  transform: scale(1.12);
}

.quick-swatch--active {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

.color-dot {
  display: inline-block;
  width: 10px;
  height: 10px;
  border-radius: 999px;
  border: 1px solid rgba(0, 0, 0, 0.25);
}

.eyedropper-pill {
  position: fixed;
  z-index: 9999;
  pointer-events: none;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 8px;
  border-radius: 999px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.eyedropper-swatch {
  width: 14px;
  height: 14px;
  border-radius: 999px;
  border: 1px solid rgba(0, 0, 0, 0.25);
}

@media (max-width: 960px) {
  .item-editor-card {
    height: 94vh;
    max-height: 94vh;
  }

  .editor-body {
    flex-direction: column;
  }

  .editor-canvas-col {
    min-height: 300px;
    border-inline-end: none !important;
    border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  }

  .editor-controls-col {
    width: 100%;
  }
}
</style>
