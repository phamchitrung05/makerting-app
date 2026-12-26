/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý Viewport Zoom & Pan kiểu Adobe
 * Illustrator cho Artboard bình file (`mm` -> `px`, Space+Drag, Ctrl+Wheel).
 * =====================================================================
 *
 * CÁC HÀM TRONG FILE:
 * - fitToContainer(): tự căn tờ giấy vào chính giữa khung nhìn với tỉ lệ tối ưu.
 * - zoomIn() / zoomOut() / setZoom(): phóng to/thu nhỏ mượt quanh tâm.
 * - onWheel(): xử lý lăn chuột Zoom (giữ vị trí con trỏ ổn định).
 * - onPointerDown() / onPointerMove() / onPointerUp(): kéo di chuyển Pasteboard.
 * - screenToSheetMm(): quy đổi tọa độ con trỏ sang `mm` trên tờ giấy (hiển thị thanh trạng thái).
 * =====================================================================
 */
import { computed, onBeforeUnmount, onMounted, shallowRef } from 'vue'

export const RULER_SIZE_PX = 24
const MIN_ZOOM = 0.25
const MAX_ZOOM = 4.0

export function useArtboardViewport(containerRef, sheetWidthMmRef, sheetHeightMmRef) {
  // Base scale: 1.5 px per mm ở mức 100% (~ 495 x 630 px cho khổ 330x420)
  const BASE_PX_PER_MM = 1.5

  const zoom = shallowRef(1.0)
  const panX = shallowRef(48)
  const panY = shallowRef(36)
  const isPanning = shallowRef(false)
  const spacePressed = shallowRef(false)
  const cursorMmX = shallowRef(null)
  const cursorMmY = shallowRef(null)

  let dragStartX = 0
  let dragStartY = 0
  let startPanX = 0
  let startPanY = 0

  const pxPerMm = computed(() => BASE_PX_PER_MM * zoom.value)
  const zoomPercent = computed(() => Math.round(zoom.value * 100))

  function clampZoom(val) {
    return Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, Math.round(val * 100) / 100))
  }

  function fitToContainer() {
    const el = containerRef.value
    if (!el)
      return

    const availW = Math.max(200, el.clientWidth - RULER_SIZE_PX - 64)
    const availH = Math.max(200, el.clientHeight - RULER_SIZE_PX - 64)
    const sheetW = Math.max(50, Number(sheetWidthMmRef.value) || 330)
    const sheetH = Math.max(50, Number(sheetHeightMmRef.value) || 420)

    const fitScale = Math.min(availW / (sheetW * BASE_PX_PER_MM), availH / (sheetH * BASE_PX_PER_MM))
    const nextZoom = clampZoom(Math.min(1.6, fitScale))
    zoom.value = nextZoom

    const renderedW = sheetW * BASE_PX_PER_MM * nextZoom
    const renderedH = sheetH * BASE_PX_PER_MM * nextZoom
    panX.value = Math.round((el.clientWidth - RULER_SIZE_PX - renderedW) / 2)
    panY.value = Math.round((el.clientHeight - RULER_SIZE_PX - renderedH) / 2)
  }

  function setZoom(nextZoom, pivotX = null, pivotY = null) {
    const el = containerRef.value
    const clamped = clampZoom(nextZoom)
    if (!el) {
      zoom.value = clamped
      return
    }

    const cx = pivotX ?? (el.clientWidth - RULER_SIZE_PX) / 2
    const cy = pivotY ?? (el.clientHeight - RULER_SIZE_PX) / 2
    const ratio = clamped / zoom.value

    panX.value = cx - (cx - panX.value) * ratio
    panY.value = cy - (cy - panY.value) * ratio
    zoom.value = clamped
  }

  function zoomIn() {
    setZoom(zoom.value + 0.2)
  }

  function zoomOut() {
    setZoom(zoom.value - 0.2)
  }

  function focusSheetPoint(sheetXMm, sheetYMm, targetZoom = 2.6) {
    const el = containerRef.value
    if (!el)
      return

    const nextZoom = clampZoom(targetZoom)
    zoom.value = nextZoom
    const scale = BASE_PX_PER_MM * nextZoom
    const viewW = el.clientWidth - RULER_SIZE_PX
    const viewH = el.clientHeight - RULER_SIZE_PX
    panX.value = Math.round(viewW * 0.5 - sheetXMm * scale)
    panY.value = Math.round(viewH * 0.5 - sheetYMm * scale)
  }

  function onWheel(event) {
    const el = containerRef.value
    if (!el)
      return

    if (event.ctrlKey || event.metaKey || Math.abs(event.deltaY) > 0) {
      event.preventDefault()
      const rect = el.getBoundingClientRect()
      const px = event.clientX - rect.left - RULER_SIZE_PX
      const py = event.clientY - rect.top - RULER_SIZE_PX
      const step = event.deltaY < 0 ? 1.12 : 0.89
      setZoom(zoom.value * step, px, py)
    }
  }

  function onPointerDown(event) {
    const isMiddle = event.button === 1
    const isSpaceLeft = event.button === 0 && (spacePressed.value || event.target?.dataset?.pasteboard === '1')
    if (!isMiddle && !isSpaceLeft)
      return

    event.preventDefault()
    isPanning.value = true
    dragStartX = event.clientX
    dragStartY = event.clientY
    startPanX = panX.value
    startPanY = panY.value
  }

  function onPointerMove(event) {
    const el = containerRef.value
    if (el) {
      const rect = el.getBoundingClientRect()
      const localX = event.clientX - rect.left - RULER_SIZE_PX - panX.value
      const localY = event.clientY - rect.top - RULER_SIZE_PX - panY.value
      cursorMmX.value = Math.round((localX / pxPerMm.value) * 10) / 10
      cursorMmY.value = Math.round((localY / pxPerMm.value) * 10) / 10
    }

    if (!isPanning.value)
      return

    panX.value = startPanX + (event.clientX - dragStartX)
    panY.value = startPanY + (event.clientY - dragStartY)
  }

  function onPointerUp() {
    isPanning.value = false
  }

  function onKeyDown(event) {
    if (event.code === 'Space' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(event.target?.tagName)) {
      spacePressed.value = true
    }
  }

  function onKeyUp(event) {
    if (event.code === 'Space')
      spacePressed.value = false
  }

  onMounted(() => {
    window.addEventListener('keydown', onKeyDown)
    window.addEventListener('keyup', onKeyUp)
    window.addEventListener('pointerup', onPointerUp)
  })

  onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeyDown)
    window.removeEventListener('keyup', onKeyUp)
    window.removeEventListener('pointerup', onPointerUp)
  })

  return {
    zoom,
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
    onPointerUp,
  }
}
