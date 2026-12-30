/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable bắt sự kiện Dán nhanh `Ctrl + V` từ
 * Clipboard trên trang Kho Chất liệu (`useVisualIngredientPaste`).
 * =====================================================================
 * Khi nhân viên chụp ảnh màn hình / copy 1 mảng chữ hoặc họa tiết rồi
 * bấm `Ctrl + V` trên màn hình Kho Chất liệu, ảnh được tự động tải lên
 * Media Library và xếp vào đúng ngăn chất liệu đang mở ở chế độ 0đ LLM.
 * =====================================================================
 */
import { onMounted, onUnmounted, toValue } from 'vue'

export function useVisualIngredientPaste(options = {}) {
  const {
    enabled = () => true,
    onFilesPasted,
  } = options

  function handleWindowPaste(event) {
    if (!toValue(enabled))
      return

    const clipboardItems = event.clipboardData?.items
    if (!clipboardItems || !clipboardItems.length)
      return

    const imageFiles = []
    for (const item of clipboardItems) {
      if (item.kind === 'file' && item.type?.startsWith('image/')) {
        const blob = item.getAsFile()
        if (blob) {
          const ext = (blob.type.split('/')[1] || 'png').replace(/[^a-z0-9]/gi, '')
          const namedFile = new File([blob], `clipboard-${Date.now()}.${ext}`, { type: blob.type })

          imageFiles.push(namedFile)
        }
      }
    }

    if (!imageFiles.length)
      return

    // Chỉ chặn hành vi dán mặc định khi clipboard thực sự chứa file ảnh
    event.preventDefault()
    onFilesPasted?.(imageFiles)
  }

  onMounted(() => {
    if (typeof window !== 'undefined')
      window.addEventListener('paste', handleWindowPaste)
  })

  onUnmounted(() => {
    if (typeof window !== 'undefined')
      window.removeEventListener('paste', handleWindowPaste)
  })
}
