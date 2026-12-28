<!--
  =====================================================================
  CHỨC NĂNG FILE: Vùng giữa Studio — Bàn bình file Artboard kiểu Adobe
  Illustrator với thước đo milimét (trên/trái), nền Pasteboard zoom/pan,
  4 dấu bon máy bế, khung an toàn, công tắc mắt từng Layer & tab mẫu A/B/C.
  =====================================================================
  PROPS : project, preset, items, activeItem, activeArtworkUrl, layout, loading.
  EMITS : select-item.
  =====================================================================
-->
<script setup>
import { computed, nextTick, onMounted, reactive, shallowRef, useTemplateRef, watch } from 'vue'
import { RULER_SIZE_PX, useArtboardViewport } from '../../composables/useArtboardViewport'

const props = defineProps({
  project: { type: Object, default: null },
  preset: { type: Object, default: null },
  items: { type: Array, default: () => [] },
  activeItem: { type: Object, default: null },
  activeArtworkUrl: { type: String, default: null },
  layout: { type: Object, default: null },
  studioMode: { type: String, default: 'artwork' },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['selectItem', 'switchMode'])

const stageRef = useTemplateRef('stageEl')

const sheetW = computed(() => Number(props.preset?.width_mm) || 330)
const sheetH = computed(() => Number(props.preset?.height_mm) || 420)

const {
  zoomPercent,
  pxPerMm,
  panX,
  panY,
  isPanning,
  spacePressed,
  cursorMmX,
  cursorMmY,
  fitToContainer,
  setZoom,
  zoomIn,
  zoomOut,
  focusSheetPoint,
  onWheel,
  onPointerDown,
  onPointerMove,
} = useArtboardViewport(stageRef, sheetW, sheetH)

const layers = reactive({
  print: true,
  cut: true,
  marks: true,
  bleed: true,
  snake: false,
})

// Chế độ nền tờ giấy ('light' | 'dark' | 'checker') & công cụ đo khoảng cách mm
const sheetBackdrop = shallowRef('light')
const measureMode = shallowRef(false)
const measureStart = shallowRef(null)
const measureEnd = shallowRef(null)
const highlightedIssue = shallowRef(null)
let isMeasuring = false

const measureInfo = computed(() => {
  if (!measureStart.value || !measureEnd.value)
    return null

  const dx = measureEnd.value.x - measureStart.value.x
  const dy = measureEnd.value.y - measureStart.value.y
  const dist = Math.hypot(dx, dy)

  return {
    dx: Math.abs(dx).toFixed(2),
    dy: Math.abs(dy).toFixed(2),
    dist: dist.toFixed(2),
    midX: (measureStart.value.x + measureEnd.value.x) * 0.5,
    midY: (measureStart.value.y + measureEnd.value.y) * 0.5,
  }
})

function toggleMeasureMode() {
  measureMode.value = !measureMode.value
  if (!measureMode.value) {
    measureStart.value = null
    measureEnd.value = null
    isMeasuring = false
  }
}

function sheetCoordsFromPointer(event) {
  const el = stageRef.value
  if (!el)
    return null

  const rect = el.getBoundingClientRect()
  const localX = event.clientX - rect.left - RULER_SIZE_PX - panX.value
  const localY = event.clientY - rect.top - RULER_SIZE_PX - panY.value

  return {
    x: Math.round((localX / pxPerMm.value) * 100) / 100,
    y: Math.round((localY / pxPerMm.value) * 100) / 100,
  }
}

function handleStagePointerDown(event) {
  if (measureMode.value && event.button === 0 && !spacePressed.value) {
    const pt = sheetCoordsFromPointer(event)
    if (pt) {
      isMeasuring = true
      measureStart.value = pt
      measureEnd.value = pt
      event.preventDefault()
      return
    }
  }
  onPointerDown(event)
}

function handleStagePointerMove(event) {
  if (isMeasuring && measureMode.value) {
    const pt = sheetCoordsFromPointer(event)
    if (pt)
      measureEnd.value = pt
  }
  onPointerMove(event)
}

function handleStagePointerUp() {
  if (isMeasuring)
    isMeasuring = false
}

function focusItemPoint(issue) {
  if (!issue || !Number.isFinite(Number(issue.x_mm)) || !Number.isFinite(Number(issue.y_mm)))
    return

  const first = placements.value[0]
  const { cutTx, cutTy, scale } = itemFitLayout.value
  const localX = cutTx + Number(issue.x_mm) * scale
  const localY = cutTy + Number(issue.y_mm) * scale

  let sheetX = sheetW.value * 0.5
  let sheetY = sheetH.value * 0.5
  if (first) {
    const baseX = Number(first.x_mm ?? first.x) || 0
    const baseY = Number(first.y_mm ?? first.y) || 0
    sheetX = baseX + localX
    sheetY = baseY + localY
  }

  highlightedIssue.value = {
    x: sheetX,
    y: sheetY,
    severity: issue.severity || 'warning',
    message: issue.message || '',
  }
  focusSheetPoint(sheetX, sheetY, 2.8)
}

const showPlacements = computed(() =>
  props.studioMode === 'cutline_only' || Boolean(props.activeItem),
)
const placements = computed(() => (showPlacements.value ? (props.layout?.placements ?? []) : []))
const sharedCutLines = computed(() => (
  showPlacements.value && props.layout?.cutline_style === 'shared_grid' && Array.isArray(props.layout?.shared_cut_lines)
    ? props.layout.shared_cut_lines
    : []
))
const isSharedGridCut = computed(() => sharedCutLines.value.length > 0)
const itemsPerSheet = computed(() => (showPlacements.value ? (Number(props.layout?.items_per_sheet) || placements.value.length || 0) : 0))

const bonMarks = computed(() => {
  const marks = props.preset?.marks_json
  if (Array.isArray(marks) && marks.length >= 4) {
    return marks.map((m, idx) => ({
      id: idx,
      cx: Number(m.x_mm ?? m.x ?? m.cx ?? 9),
      cy: Number(m.y_mm ?? m.y ?? m.cy ?? 9),
      r: Number(m.diameter_mm ?? m.diameter ?? 5) / 2,
    }))
  }

  return [
    { id: 0, cx: 9, cy: 9, r: 2.5 },
    { id: 1, cx: sheetW.value - 9, cy: 9, r: 2.5 },
    { id: 2, cx: 9, cy: sheetH.value - 9, r: 2.5 },
    { id: 3, cx: sheetW.value - 9, cy: sheetH.value - 9, r: 2.5 },
  ]
})

// Vector nguyên bản đọc trực tiếp từ các OCG Layer của file PDF phôi (`Mark Layer`, `Assist Layer`, `Extra Layer`...)
const extractedPdfLayers = computed(() => {
  const list = props.preset?.cut_layer_config_json?.preview_layers
  if (!Array.isArray(list))
    return []

  return list.filter(l => Array.isArray(l?.paths) && l.paths.length > 0)
})

const effectiveW = computed(() =>
  Number(props.layout?.effective_item_mm?.width_mm)
  || Number(props.layout?.effective_item_mm?.width)
  || Number(props.project?.width_mm)
  || 42,
)

const effectiveH = computed(() =>
  Number(props.layout?.effective_item_mm?.height_mm)
  || Number(props.layout?.effective_item_mm?.height)
  || Number(props.project?.height_mm)
  || effectiveW.value,
)

const bleedMm = computed(() => Math.max(0, Number(props.project?.bleed_mm) || 0))
const offsetMm = computed(() => Number(props.project?.offset_mm) || 0)
const shape = computed(() => props.layout?.effective_item_mm?.shape || props.project?.shape || 'circle')

// Kích thước hình in gốc & đường bế căn đồng tâm giữ nguyên tỷ lệ (không bao giờ kéo giãn lệch)
const artworkW = computed(() => {
  if (props.activeItem?.artwork_width_mm > 0)
    return Number(props.activeItem.artwork_width_mm)

  return Number(props.project?.width_mm) || effectiveW.value
})
const artworkH = computed(() => {
  if (props.activeItem?.artwork_height_mm > 0)
    return Number(props.activeItem.artwork_height_mm)

  return Number(props.project?.height_mm) || effectiveH.value
})

// Hợp nhất khung bao ảnh gốc [0..artworkW, 0..artworkH] và đường bế [ox..ox+cutW, oy..oy+cutH]
// rồi co giãn đồng nhất vừa khít ô hiệu dụng (effectiveW × effectiveH) -> không bao giờ tràn hay chồng đè ở gap = 0
const itemFitLayout = computed(() => {
  const aw = Math.max(0.01, artworkW.value)
  const ah = Math.max(0.01, artworkH.value)
  const vb = props.activeItem?.contour_viewbox_mm
  const hasContour = Boolean(props.activeItem?.contour_svg_path && vb?.width > 0 && vb?.height > 0)
  const ox = hasContour ? Number(props.activeItem?.contour_origin_mm?.x ?? 0) : 0
  const oy = hasContour ? Number(props.activeItem?.contour_origin_mm?.y ?? 0) : 0
  const cw = hasContour ? Number(vb.width) : aw
  const ch = hasContour ? Number(vb.height) : ah

  const minX = Math.min(0, ox)
  const minY = Math.min(0, oy)
  const unionW = Math.max(0.01, Math.max(aw, ox + cw) - minX)
  const unionH = Math.max(0.01, Math.max(ah, oy + ch) - minY)

  const scale = Math.min(effectiveW.value / unionW, effectiveH.value / unionH)
  const baseX = (effectiveW.value - unionW * scale) / 2 - minX * scale
  const baseY = (effectiveH.value - unionH * scale) / 2 - minY * scale

  return {
    scale,
    artX: baseX,
    artY: baseY,
    artW: aw * scale,
    artH: ah * scale,
    cutTx: baseX + ox * scale,
    cutTy: baseY + oy * scale,
  }
})

const fittedArtW = computed(() => itemFitLayout.value.artW)
const fittedArtH = computed(() => itemFitLayout.value.artH)
const fittedArtX = computed(() => itemFitLayout.value.artX)
const fittedArtY = computed(() => itemFitLayout.value.artY)

const contourTransform = computed(() => {
  const vb = props.activeItem?.contour_viewbox_mm
  if (!vb?.width || !vb?.height)
    return ''

  const { cutTx, cutTy, scale } = itemFitLayout.value

  return `translate(${cutTx.toFixed(4)} ${cutTy.toFixed(4)}) scale(${scale.toFixed(5)})`
})

const cutPreviewW = computed(() => Math.max(1, artworkW.value + 2 * offsetMm.value))
const cutPreviewH = computed(() => Math.max(1, artworkH.value + 2 * offsetMm.value))
const cutPreviewOffsetX = computed(() => (effectiveW.value - cutPreviewW.value) / 2)
const cutPreviewOffsetY = computed(() => (effectiveH.value - cutPreviewH.value) / 2)
const artPreviewOffsetX = computed(() => (effectiveW.value - artworkW.value) / 2)
const artPreviewOffsetY = computed(() => (effectiveH.value - artworkH.value) / 2)

function placementCenter(p) {
  if (p.center_x_mm !== undefined && p.center_y_mm !== undefined)
    return { cx: Number(p.center_x_mm), cy: Number(p.center_y_mm) }

  const x = Number(p.x_mm ?? p.x) || 0
  const y = Number(p.y_mm ?? p.y) || 0
  const w = Number(p.width_mm) || effectiveW.value
  const h = Number(p.height_mm) || effectiveH.value

  return { cx: x + w / 2, cy: y + h / 2 }
}

const snakePoints = computed(() =>
  placements.value
    .map(p => {
      const { cx, cy } = placementCenter(p)

      return `${cx.toFixed(2)},${cy.toFixed(2)}`
    })
    .join(' '),
)

const renderedWidthPx = computed(() => sheetW.value * pxPerMm.value)
const renderedHeightPx = computed(() => sheetH.value * pxPerMm.value)

// Ticks thước đo mm (tự dãn mật độ theo zoom)
const rulerStepMm = computed(() => (pxPerMm.value >= 2.2 ? 10 : pxPerMm.value >= 1.1 ? 20 : 50))

const topTicks = computed(() => {
  const step = rulerStepMm.value
  const ticks = []
  for (let mm = 0; mm <= sheetW.value; mm += 10) {
    ticks.push({
      mm,
      px: panX.value + mm * pxPerMm.value,
      major: mm % step === 0,
    })
  }

  return ticks
})

const leftTicks = computed(() => {
  const step = rulerStepMm.value
  const ticks = []
  for (let mm = 0; mm <= sheetH.value; mm += 10) {
    ticks.push({
      mm,
      px: panY.value + mm * pxPerMm.value,
      major: mm % step === 0,
    })
  }

  return ticks
})

const pasteboardCursor = computed(() => {
  if (isPanning.value)
    return 'grabbing'
  if (spacePressed.value)
    return 'grab'
  if (measureMode.value)
    return 'crosshair'

  return 'default'
})

function itemSheetCount(item) {
  if (!itemsPerSheet.value)
    return 0

  return Math.ceil(Math.max(1, Number(item.quantity) || 1) / itemsPerSheet.value)
}

function placementTransform(p) {
  const rot = Number(p.rotation_deg ?? p.rotation) || 0
  if (rot === 0) {
    const x = Number(p.x_mm ?? p.x) || 0
    const y = Number(p.y_mm ?? p.y) || 0

    return `translate(${x.toFixed(3)} ${y.toFixed(3)})`
  }

  const { cx, cy } = placementCenter(p)
  const hw = effectiveW.value / 2
  const hh = effectiveH.value / 2

  return `translate(${cx.toFixed(3)} ${cy.toFixed(3)}) rotate(${rot}) translate(${(-hw).toFixed(3)} ${(-hh).toFixed(3)})`
}

onMounted(async () => {
  await nextTick()
  fitToContainer()
})

watch([sheetW, sheetH], async () => {
  await nextTick()
  fitToContainer()
})

defineExpose({ fitToContainer, focusItemPoint })
</script>

<template>
  <div class="artboard-shell d-flex flex-column h-100 position-relative">
    <!-- Khung Pasteboard + Thước đo mm -->
    <div
      ref="stageEl"
      class="artboard-stage flex-grow-1 position-relative overflow-hidden select-none"
      :style="{ cursor: pasteboardCursor }"
      data-pasteboard="1"
      @wheel="onWheel"
      @pointerdown="handleStagePointerDown"
      @pointermove="handleStagePointerMove"
      @pointerup="handleStagePointerUp"
    >
      <!-- Ô góc thước (mm) -->
      <div
        class="ruler-corner d-flex align-center justify-center text-caption"
        :style="{ width: `${RULER_SIZE_PX}px`, height: `${RULER_SIZE_PX}px` }"
      >
        mm
      </div>

      <!-- Thước ngang (trên) -->
      <div
        class="ruler-top"
        :style="{ left: `${RULER_SIZE_PX}px`, height: `${RULER_SIZE_PX}px` }"
      >
        <div
          v-for="t in topTicks"
          :key="t.mm"
          class="ruler-tick-x"
          :class="{ 'ruler-tick-x--major': t.major }"
          :style="{ left: `${t.px}px` }"
        >
          <span
            v-if="t.major"
            class="ruler-label-x"
          >{{ t.mm }}</span>
        </div>
      </div>

      <!-- Thước dọc (trái) -->
      <div
        class="ruler-left"
        :style="{ top: `${RULER_SIZE_PX}px`, width: `${RULER_SIZE_PX}px` }"
      >
        <div
          v-for="t in leftTicks"
          :key="t.mm"
          class="ruler-tick-y"
          :class="{ 'ruler-tick-y--major': t.major }"
          :style="{ top: `${t.px}px` }"
        >
          <span
            v-if="t.major"
            class="ruler-label-y"
          >{{ t.mm }}</span>
        </div>
      </div>

      <!-- Thanh Layer mắt nổi góc trên-trái -->
      <div class="floating-toolbar floating-toolbar--left d-flex flex-wrap align-center gap-1 pa-1 rounded-pill elevation-2">
        <VChip
          size="x-small"
          :color="layers.print ? 'primary' : 'secondary'"
          :variant="layers.print ? 'flat' : 'tonal'"
          :prepend-icon="layers.print ? 'tabler-eye' : 'tabler-eye-off'"
          class="cursor-pointer"
          @click="layers.print = !layers.print"
        >
          Hình in
        </VChip>
        <VChip
          size="x-small"
          :color="layers.cut ? 'pink' : 'secondary'"
          :variant="layers.cut ? 'flat' : 'tonal'"
          :prepend-icon="layers.cut ? 'tabler-eye' : 'tabler-eye-off'"
          class="cursor-pointer"
          @click="layers.cut = !layers.cut"
        >
          Đường bế
        </VChip>
        <VChip
          size="x-small"
          :color="layers.marks ? 'info' : 'secondary'"
          :variant="layers.marks ? 'flat' : 'tonal'"
          :prepend-icon="layers.marks ? 'tabler-eye' : 'tabler-eye-off'"
          class="cursor-pointer"
          @click="layers.marks = !layers.marks"
        >
          Bon & Khung
        </VChip>
        <VChip
          size="x-small"
          :color="layers.bleed ? 'warning' : 'secondary'"
          :variant="layers.bleed ? 'flat' : 'tonal'"
          :prepend-icon="layers.bleed ? 'tabler-eye' : 'tabler-eye-off'"
          class="cursor-pointer"
          @click="layers.bleed = !layers.bleed"
        >
          Tràn lề
        </VChip>
        <VChip
          size="x-small"
          :color="layers.snake ? 'success' : 'secondary'"
          :variant="layers.snake ? 'flat' : 'tonal'"
          :prepend-icon="layers.snake ? 'tabler-eye' : 'tabler-eye-off'"
          class="cursor-pointer"
          @click="layers.snake = !layers.snake"
        >
          Chạy dao
        </VChip>
        <VDivider
          vertical
          class="mx-1"
        />
        <VChip
          size="x-small"
          :color="measureMode ? 'warning' : 'secondary'"
          :variant="measureMode ? 'flat' : 'tonal'"
          prepend-icon="tabler-ruler-measure"
          class="cursor-pointer"
          @click="toggleMeasureMode"
        >
          Đo mm
        </VChip>
        <VBtn
          size="x-small"
          variant="text"
          :icon="sheetBackdrop === 'dark' ? 'tabler-moon' : (sheetBackdrop === 'checker' ? 'tabler-grid-dots' : 'tabler-sun')"
          :title="`Đổi nền xem thử (hiện tại: ${sheetBackdrop === 'dark' ? 'Tối' : (sheetBackdrop === 'checker' ? 'Ô cờ' : 'Giấy trắng')})`"
          @click="sheetBackdrop = sheetBackdrop === 'light' ? 'checker' : (sheetBackdrop === 'checker' ? 'dark' : 'light')"
        />
      </div>

      <!-- Thanh Zoom nổi góc trên-phải -->
      <div class="floating-toolbar floating-toolbar--right d-flex align-center gap-1 pa-1 rounded-pill elevation-2">
        <VBtn
          icon="tabler-minus"
          size="x-small"
          variant="text"
          @click="zoomOut"
        />
        <VBtn
          size="x-small"
          variant="text"
          class="px-2"
          @click="setZoom(1)"
        >
          {{ zoomPercent }}%
        </VBtn>
        <VBtn
          icon="tabler-plus"
          size="x-small"
          variant="text"
          @click="zoomIn"
        />
        <VTooltip text="Vừa khung nhìn">
          <template #activator="{ props: tip }">
            <VBtn
              v-bind="tip"
              icon="tabler-focus-centered"
              size="x-small"
              variant="text"
              @click="fitToContainer"
            />
          </template>
        </VTooltip>
      </div>

      <!-- Tờ giấy Artboard SVG chuẩn tọa độ mm -->
      <div
        class="artboard-sheet-wrap"
        :style="{
          left: `${RULER_SIZE_PX + panX}px`,
          top: `${RULER_SIZE_PX + panY}px`,
          width: `${renderedWidthPx}px`,
          height: `${renderedHeightPx}px`,
        }"
      >
        <svg
          :viewBox="`0 0 ${sheetW} ${sheetH}`"
          class="artboard-svg"
          xmlns="http://www.w3.org/2000/svg"
        >
          <defs>
            <pattern
              id="imp-checker-pattern"
              width="8"
              height="8"
              patternUnits="userSpaceOnUse"
            >
              <rect
                width="8"
                height="8"
                fill="#f1f5f9"
              />
              <rect
                width="4"
                height="4"
                fill="#cbd5e1"
              />
              <rect
                x="4"
                y="4"
                width="4"
                height="4"
                fill="#cbd5e1"
              />
            </pattern>

            <!-- 1 mẫu ảnh duy nhất tái sử dụng qua <use> giúp zoom 400% vẫn mượt -->
            <g id="imp-artwork-symbol">
              <image
                v-if="studioMode !== 'cutline_only' && activeArtworkUrl"
                :href="activeArtworkUrl"
                :x="fittedArtX"
                :y="fittedArtY"
                :width="fittedArtW"
                :height="fittedArtH"
                preserveAspectRatio="none"
              />
              <template v-else-if="studioMode === 'cutline_only'">
                <circle
                  v-if="shape === 'circle'"
                  :cx="effectiveW / 2"
                  :cy="effectiveH / 2"
                  :r="Math.min(artworkW, artworkH) / 2"
                  fill="rgba(115, 103, 240, 0.14)"
                />
                <ellipse
                  v-else-if="shape === 'ellipse'"
                  :cx="effectiveW / 2"
                  :cy="effectiveH / 2"
                  :rx="artworkW / 2"
                  :ry="artworkH / 2"
                  fill="rgba(115, 103, 240, 0.14)"
                />
                <rect
                  v-else
                  :x="artPreviewOffsetX"
                  :y="artPreviewOffsetY"
                  :width="artworkW"
                  :height="artworkH"
                  rx="1"
                  fill="rgba(115, 103, 240, 0.14)"
                />
              </template>
            </g>

            <!-- 1 đường bế duy nhất tái sử dụng qua <use> -->
            <g id="imp-cut-symbol">
              <path
                v-if="studioMode !== 'cutline_only' && activeItem?.contour_svg_path"
                :d="activeItem.contour_svg_path"
                :transform="contourTransform"
                fill="none"
                stroke="#ec4899"
                stroke-width="0.35"
                vector-effect="non-scaling-stroke"
              />
              <circle
                v-else-if="shape === 'circle'"
                :cx="effectiveW / 2"
                :cy="effectiveH / 2"
                :r="Math.min(cutPreviewW, cutPreviewH) / 2"
                fill="none"
                stroke="#ec4899"
                stroke-width="0.4"
                vector-effect="non-scaling-stroke"
              />
              <ellipse
                v-else-if="shape === 'ellipse'"
                :cx="effectiveW / 2"
                :cy="effectiveH / 2"
                :rx="cutPreviewW / 2"
                :ry="cutPreviewH / 2"
                fill="none"
                stroke="#ec4899"
                stroke-width="0.4"
                vector-effect="non-scaling-stroke"
              />
              <rect
                v-else
                :x="cutPreviewOffsetX"
                :y="cutPreviewOffsetY"
                :width="cutPreviewW"
                :height="cutPreviewH"
                fill="none"
                stroke="#ec4899"
                stroke-width="0.4"
                vector-effect="non-scaling-stroke"
              />
            </g>
          </defs>

          <!-- Nền giấy in (Trắng / Ô cờ / Tối để soi viền trắng) -->
          <rect
            x="0"
            y="0"
            :width="sheetW"
            :height="sheetH"
            :fill="sheetBackdrop === 'dark' ? '#0f172a' : (sheetBackdrop === 'checker' ? 'url(#imp-checker-pattern)' : '#ffffff')"
          />

          <!-- Layer 1: Vector trích xuất nguyên bản 100% từ các OCG Layer trong file PDF phôi -->
          <g v-if="layers.marks">
            <template v-if="extractedPdfLayers.length">
              <g
                v-for="pdfLayer in extractedPdfLayers"
                :key="pdfLayer.name"
                :data-pdf-layer="pdfLayer.name"
              >
                <path
                  v-for="(vp, pIdx) in pdfLayer.paths"
                  :key="`${pdfLayer.name}-${pIdx}`"
                  :d="vp.d"
                  :fill="vp.fill || 'none'"
                  :fill-rule="vp.fill_rule || 'nonzero'"
                  :stroke="vp.stroke || 'none'"
                  :stroke-width="vp.stroke ? (vp.stroke_width_mm || 0.25) : undefined"
                />
              </g>
            </template>
            <!-- Dự phòng khi phôi chưa tải file PDF (vd khổ 33×48 chưa upload phôi bon) -->
            <template v-else>
              <circle
                v-for="b in bonMarks"
                :key="b.id"
                :cx="b.cx"
                :cy="b.cy"
                :r="b.r"
                fill="#000000"
              />
            </template>
          </g>

          <!-- Layer 2: Hình in (Print Layer) -->
          <g v-if="layers.print">
            <use
              v-for="p in placements"
              :key="`art-${p.index}`"
              href="#imp-artwork-symbol"
              :transform="placementTransform(p)"
            />
          </g>

          <!-- Layer 3: Viền tràn lề (Bleed) -->
          <g v-if="layers.bleed && bleedMm > 0">
            <template
              v-for="p in placements"
              :key="`bleed-${p.index}`"
            >
              <ellipse
                v-if="shape === 'circle' || shape === 'ellipse'"
                :cx="effectiveW / 2"
                :cy="effectiveH / 2"
                :rx="effectiveW / 2 + bleedMm"
                :ry="effectiveH / 2 + bleedMm"
                :transform="placementTransform(p)"
                fill="none"
                stroke="#f59e0b"
                stroke-width="0.25"
                stroke-dasharray="1.5 1.5"
                opacity="0.65"
              />
              <rect
                v-else
                :x="-bleedMm"
                :y="-bleedMm"
                :width="effectiveW + bleedMm * 2"
                :height="effectiveH + bleedMm * 2"
                :transform="placementTransform(p)"
                fill="none"
                stroke="#f59e0b"
                stroke-width="0.25"
                stroke-dasharray="1.5 1.5"
                opacity="0.65"
              />
            </template>
          </g>

          <!-- Layer 4: Đường bế Vector (Cut Layer: Đường bế liền hoặc Bế từng con) -->
          <g v-if="layers.cut">
            <template v-if="isSharedGridCut">
              <line
                v-for="(ln, idx) in sharedCutLines"
                :key="`shared-cut-${idx}`"
                :x1="ln.x1_mm"
                :y1="ln.y1_mm"
                :x2="ln.x2_mm"
                :y2="ln.y2_mm"
                stroke="#ec4899"
                stroke-width="0.45"
                vector-effect="non-scaling-stroke"
              />
              <template v-if="layers.snake">
                <circle
                  v-for="(ln, idx) in sharedCutLines"
                  :key="`shared-start-${idx}`"
                  :cx="ln.x1_mm"
                  :cy="ln.y1_mm"
                  r="1.1"
                  fill="#ef4444"
                />
                <circle
                  v-for="(ln, idx) in sharedCutLines"
                  :key="`shared-end-${idx}`"
                  :cx="ln.x2_mm"
                  :cy="ln.y2_mm"
                  r="1.1"
                  fill="#10b981"
                />
              </template>
            </template>
            <template v-else>
              <use
                v-for="p in placements"
                :key="`cut-${p.index}`"
                href="#imp-cut-symbol"
                :transform="placementTransform(p)"
              />
            </template>
          </g>

          <!-- Layer 5: Đường chạy dao Snake Path -->
          <g v-if="layers.snake && placements.length > 1">
            <polyline
              :points="snakePoints"
              fill="none"
              stroke="#10b981"
              stroke-width="0.7"
              stroke-dasharray="2 1.5"
              opacity="0.85"
            />
            <circle
              :cx="placementCenter(placements[0]).cx"
              :cy="placementCenter(placements[0]).cy"
              r="2.2"
              fill="#10b981"
            />
            <circle
              :cx="placementCenter(placements[placements.length - 1]).cx"
              :cy="placementCenter(placements[placements.length - 1]).cy"
              r="2.2"
              fill="#ef4444"
            />
          </g>

          <!-- Layer 6: Công cụ đo khoảng cách trực tiếp (mm) -->
          <g v-if="measureStart && measureEnd && measureInfo">
            <line
              :x1="measureStart.x"
              :y1="measureStart.y"
              :x2="measureEnd.x"
              :y2="measureEnd.y"
              stroke="#f59e0b"
              stroke-width="0.6"
              stroke-dasharray="1.8 1.2"
            />
            <circle
              :cx="measureStart.x"
              :cy="measureStart.y"
              r="1.4"
              fill="#f59e0b"
            />
            <circle
              :cx="measureEnd.x"
              :cy="measureEnd.y"
              r="1.4"
              fill="#f59e0b"
            />
            <g :transform="`translate(${measureInfo.midX} ${measureInfo.midY - 3})`">
              <rect
                x="-19"
                y="-5"
                width="38"
                height="7.5"
                rx="1.5"
                fill="#0f172a"
                opacity="0.88"
              />
              <text
                x="0"
                y="0.5"
                text-anchor="middle"
                fill="#fde68a"
                font-size="4.2"
                font-weight="700"
              >
                {{ measureInfo.dist }} mm
              </text>
            </g>
          </g>

          <!-- Layer 7: Vòng định vị lỗi Preflight khi bấm "Phóng tới" -->
          <g v-if="highlightedIssue">
            <circle
              :cx="highlightedIssue.x"
              :cy="highlightedIssue.y"
              r="5.5"
              fill="none"
              :stroke="highlightedIssue.severity === 'blocking' ? '#ef4444' : '#f59e0b'"
              stroke-width="0.9"
              stroke-dasharray="2 1.2"
            />
            <circle
              :cx="highlightedIssue.x"
              :cy="highlightedIssue.y"
              r="1.4"
              :fill="highlightedIssue.severity === 'blocking' ? '#ef4444' : '#f59e0b'"
            />
          </g>
        </svg>
      </div>

      <!-- Gợi ý nhẹ giữa tờ giấy trắng khi đang ở chế độ Bình ảnh và chưa tải ảnh mẫu -->
      <div
        v-if="!showPlacements && !loading"
        class="blank-sheet-hint rounded-lg px-4 py-3 elevation-1 text-center"
      >
        <VIcon
          icon="tabler-photo-plus"
          size="26"
          color="primary"
          class="mb-1"
        />
        <div class="text-body-2 font-weight-medium">
          Trang phôi trắng sẵn sàng ({{ sheetW }} × {{ sheetH }} mm)
        </div>
        <div class="text-caption text-medium-emphasis mt-1">
          Tải ảnh ở cột trái để bình file in, hoặc chuyển sang bình khuôn không cần ảnh:
        </div>
        <VBtn
          size="x-small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-cut"
          class="mt-2"
          @click="emit('switchMode', 'cutline_only')"
        >
          Chỉ bình đường bế
        </VBtn>
      </div>

      <!-- Loading overlay nhẹ -->
      <div
        v-if="loading"
        class="stage-loading-badge rounded-pill px-3 py-1 elevation-2 d-flex align-center gap-2 text-caption"
      >
        <VProgressCircular
          indeterminate
          size="14"
          width="2"
          color="primary"
        />
        <span>Đang tính bố cục...</span>
      </div>
    </div>

    <!-- Thanh Artboard Tabs theo từng mẫu A/B/C + Tọa độ mm -->
    <div class="artboard-footer d-flex align-center justify-space-between px-3 py-1 border-t">
      <div class="d-flex align-center gap-1 overflow-x-auto py-1">
        <template v-if="items.length">
          <VChip
            v-for="(item, idx) in items"
            :key="item.id"
            size="small"
            :color="activeItem?.id === item.id ? 'primary' : 'secondary'"
            :variant="activeItem?.id === item.id ? 'flat' : 'tonal'"
            class="cursor-pointer flex-shrink-0"
            @click="emit('selectItem', item.id)"
          >
            {{ idx + 1 }}. {{ item.label }}
            <span
              v-if="itemsPerSheet > 0"
              class="ms-1 opacity-80"
            >({{ itemSheetCount(item) }} tờ)</span>
          </VChip>
        </template>
        <VChip
          v-else
          size="small"
          color="secondary"
          variant="tonal"
        >
          Artboard 1 · Khổ {{ sheetW }}×{{ sheetH }} mm ({{ itemsPerSheet }} con/tờ)
        </VChip>
      </div>

      <div class="d-none d-md-flex align-center gap-3 text-caption text-medium-emphasis flex-shrink-0 ms-3">
        <span v-if="cursorMmX !== null">
          X: <strong>{{ cursorMmX }}</strong> mm · Y: <strong>{{ cursorMmY }}</strong> mm
        </span>
        <span>Cuộn: Zoom · Kéo nền / Space: Di chuyển</span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.artboard-shell {
  min-height: 0;
}

.artboard-stage {
  background: color-mix(in srgb, rgb(var(--v-theme-background)) 82%, #1e293b 18%);
  background-image: radial-gradient(rgba(148, 163, 184, 0.22) 1px, transparent 1px);
  background-size: 16px 16px;
}

.ruler-corner {
  position: absolute;
  top: 0;
  left: 0;
  z-index: 6;
  background: rgb(var(--v-theme-surface));
  border-right: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  font-size: 9px;
  color: rgba(var(--v-theme-on-surface), 0.6);
}

.ruler-top {
  position: absolute;
  top: 0;
  right: 0;
  z-index: 5;
  background: rgb(var(--v-theme-surface));
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  overflow: hidden;
  pointer-events: none;
}

.ruler-left {
  position: absolute;
  left: 0;
  bottom: 0;
  z-index: 5;
  background: rgb(var(--v-theme-surface));
  border-right: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  overflow: hidden;
  pointer-events: none;
}

.ruler-tick-x {
  position: absolute;
  bottom: 0;
  width: 1px;
  height: 6px;
  background: rgba(var(--v-theme-on-surface), 0.3);
}

.ruler-tick-x--major {
  height: 12px;
  background: rgba(var(--v-theme-on-surface), 0.55);
}

.ruler-label-x {
  position: absolute;
  top: -11px;
  left: 3px;
  font-size: 9px;
  line-height: 1;
  color: rgba(var(--v-theme-on-surface), 0.65);
}

.ruler-tick-y {
  position: absolute;
  right: 0;
  height: 1px;
  width: 6px;
  background: rgba(var(--v-theme-on-surface), 0.3);
}

.ruler-tick-y--major {
  width: 12px;
  background: rgba(var(--v-theme-on-surface), 0.55);
}

.ruler-label-y {
  position: absolute;
  left: -10px;
  top: 2px;
  font-size: 9px;
  line-height: 1;
  color: rgba(var(--v-theme-on-surface), 0.65);
  writing-mode: vertical-rl;
  transform: rotate(180deg);
}

.floating-toolbar {
  position: absolute;
  top: 34px;
  z-index: 7;
  background: rgba(var(--v-theme-surface), 0.94);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.floating-toolbar--left {
  left: 34px;
}

.floating-toolbar--right {
  right: 14px;
}

.artboard-sheet-wrap {
  position: absolute;
  z-index: 2;
  box-shadow: 0 12px 36px rgba(15, 23, 42, 0.32);
  border-radius: 2px;
  overflow: hidden;
  pointer-events: none;
}

.artboard-svg {
  width: 100%;
  height: 100%;
  display: block;
}

.stage-loading-badge {
  position: absolute;
  bottom: 14px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 8;
  background: rgb(var(--v-theme-surface));
}

.blank-sheet-hint {
  position: absolute;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%);
  z-index: 6;
  max-width: 310px;
  background: rgba(var(--v-theme-surface), 0.94);
  border: 1px dashed rgba(var(--v-theme-primary), 0.35);
}

.artboard-footer {
  background: rgb(var(--v-theme-surface));
  min-height: 40px;
}
</style>
