/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable kéo chuột vẽ & dịch chuyển khung Crop
 * trực tiếp trên ảnh tham chiếu theo tọa độ chuẩn `0..1` (`useVisualCropDrag`).
 * =====================================================================
 * Tuân thủ chuẩn Pointer Capture & Accessibility từ Modern Web Guidance:
 * - Chỉ kích hoạt với nút chuột trái / chạm chính (`event.button === 0`).
 * - Dùng `setPointerCapture` + `lostpointercapture` giữ mượt khi kéo ra mép.
 * - Hỗ trợ cả 2 thao tác: kéo vẽ vùng mới trên nền ảnh hoặc nắm kéo dịch
 *   chuyển khung hiện có + điều chỉnh bằng phím mũi tên bàn phím.
 * =====================================================================
 */
import { shallowRef } from 'vue'

function clamp(val, min, max) {
  return Math.max(min, Math.min(max, val))
}

function round4(val) {
  return Math.round(val * 10000) / 10000
}

export function useVisualCropDrag(formRef, containerRef) {
  const dragMode = shallowRef(null) // 'draw' | 'move' | null
  const liveAnnouncement = shallowRef('')

  let startNormX = 0
  let startNormY = 0
  let initialBox = { x: 0, y: 0, width: 1, height: 1 }

  function pointerToNormalized(event) {
    const el = containerRef.value
    if (!el)
      return { nx: 0, ny: 0 }

    const rect = el.getBoundingClientRect()
    if (rect.width <= 1 || rect.height <= 1)
      return { nx: 0, ny: 0 }

    return {
      nx: clamp((event.clientX - rect.left) / rect.width, 0, 1),
      ny: clamp((event.clientY - rect.top) / rect.height, 0, 1),
    }
  }

  function applyBox(x, y, width, height) {
    const form = formRef.value
    if (!form)
      return

    const safeW = clamp(width, 0.04, 1)
    const safeH = clamp(height, 0.04, 1)
    const safeX = clamp(x, 0, 1 - safeW)
    const safeY = clamp(y, 0, 1 - safeH)

    form.x = round4(safeX)
    form.y = round4(safeY)
    form.width = round4(safeW)
    form.height = round4(safeH)
  }

  function onSurfacePointerDown(event) {
    if (event.button !== 0 || !containerRef.value)
      return

    const isInsideHandle = Boolean(event.target?.closest?.('[data-crop-move-handle]'))
    const { nx, ny } = pointerToNormalized(event)
    const form = formRef.value || { x: 0, y: 0, width: 1, height: 1 }

    startNormX = nx
    startNormY = ny
    initialBox = {
      x: clamp(Number(form.x) || 0, 0, 0.96),
      y: clamp(Number(form.y) || 0, 0, 0.96),
      width: clamp(Number(form.width) || 1, 0.04, 1),
      height: clamp(Number(form.height) || 1, 0.04, 1),
    }

    // Khung phủ toàn ảnh thì không có chỗ để dịch: kéo là vẽ vùng mới.
    const canMove = initialBox.width < 0.995 || initialBox.height < 0.995

    dragMode.value = isInsideHandle && canMove ? 'move' : 'draw'
    event.currentTarget?.setPointerCapture?.(event.pointerId)
  }

  function onSurfacePointerMove(event) {
    if (!dragMode.value || !event.currentTarget?.hasPointerCapture?.(event.pointerId))
      return

    const { nx, ny } = pointerToNormalized(event)

    if (dragMode.value === 'move') {
      const dx = nx - startNormX
      const dy = ny - startNormY

      applyBox(initialBox.x + dx, initialBox.y + dy, initialBox.width, initialBox.height)

      return
    }

    // Chế độ kéo vẽ khung mới ('draw')
    const rawW = Math.abs(nx - startNormX)
    const rawH = Math.abs(ny - startNormY)
    if (rawW < 0.015 && rawH < 0.015)
      return

    const left = Math.min(startNormX, nx)
    const top = Math.min(startNormY, ny)

    applyBox(left, top, Math.max(0.04, rawW), Math.max(0.04, rawH))
  }

  function onLostPointerCapture() {
    if (dragMode.value) {
      liveAnnouncement.value = 'Đã cập nhật khung vùng chọn thiết kế.'
      dragMode.value = null
    }
  }

  function onHandleKeyDown(event) {
    const step = event.shiftKey ? 0.05 : 0.02
    const form = formRef.value
    if (!form)
      return

    let handled = true
    if (event.key === 'ArrowLeft')
      applyBox(Number(form.x) - step, Number(form.y), Number(form.width), Number(form.height))
    else if (event.key === 'ArrowRight')
      applyBox(Number(form.x) + step, Number(form.y), Number(form.width), Number(form.height))
    else if (event.key === 'ArrowUp')
      applyBox(Number(form.x), Number(form.y) - step, Number(form.width), Number(form.height))
    else if (event.key === 'ArrowDown')
      applyBox(Number(form.x), Number(form.y) + step, Number(form.width), Number(form.height))
    else
      handled = false

    if (handled) {
      event.preventDefault()
      liveAnnouncement.value = 'Đã dịch chuyển khung vùng chọn.'
    }
  }

  function applyPreset(presetKey) {
    if (presetKey === 'full')
      applyBox(0, 0, 1, 1)
    else if (presetKey === 'center80')
      applyBox(0.1, 0.1, 0.8, 0.8)
    else if (presetKey === 'top_half')
      applyBox(0.05, 0.05, 0.9, 0.45)
    else if (presetKey === 'bottom_half')
      applyBox(0.05, 0.5, 0.9, 0.45)

    liveAnnouncement.value = 'Đã áp dụng mẫu khung chọn nhanh.'
  }

  return {
    dragMode,
    liveAnnouncement,
    onSurfacePointerDown,
    onSurfacePointerMove,
    onLostPointerCapture,
    onHandleKeyDown,
    applyPreset,
  }
}
