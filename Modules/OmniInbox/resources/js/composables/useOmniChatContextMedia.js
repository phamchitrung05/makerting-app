/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý bộ lọc nguồn và trạng thái hộp thoại
 * xem trước Media của cột phải `OmniChatContextSidebar.vue`.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Tách state lọc nguồn media (`all`/`ai`/`staff`/`customer`) và preview
 *   dialog khỏi sidebar shell.
 *
 * CÁC HÀM/COMPUTED TRONG FILE:
 * - Computed: mediaFilterChips, filteredMediaItems, activePreviewItem.
 * - Functions: openMediaPreview, resetMediaUiState.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `{ mediaItems, mediaCounts }` (Getter/Ref).
 * - OUTPUT: state reactive, computed và hàm thao tác cho Media tab & Preview dialog.
 * =====================================================================
 */

import { computed, ref, toValue } from 'vue'

export function useOmniChatContextMedia({ mediaItems, mediaCounts } = {}) {
  const mediaOriginFilter = ref('all')
  const previewDialogOpen = ref(false)
  const previewMediaItem = ref(null)

  const mediaFilterChips = computed(() => {
    const counts = toValue(mediaCounts) || {}

    return [
      { key: 'all', label: 'Tất cả', count: Number(counts.all || 0) },
      { key: 'ai', label: 'AI thiết kế', count: Number(counts.ai || 0) },
      { key: 'staff', label: 'Nhân viên', count: Number(counts.staff || 0) },
      { key: 'customer', label: 'Khách gửi', count: Number(counts.customer || 0) },
    ]
  })

  const filteredMediaItems = computed(() => {
    const list = Array.isArray(toValue(mediaItems)) ? toValue(mediaItems) : []
    if (mediaOriginFilter.value === 'all')
      return list

    return list.filter(item => item.origin === mediaOriginFilter.value)
  })

  const activePreviewItem = computed(() => {
    if (!previewMediaItem.value)
      return null

    const list = Array.isArray(toValue(mediaItems)) ? toValue(mediaItems) : []
    const found = list.find(item => item.key === previewMediaItem.value.key)

    return found || previewMediaItem.value
  })

  /**
   * CHỨC NĂNG: Mở hộp thoại xem trước chi tiết cho một mục media.
   */
  function openMediaPreview(item) {
    previewMediaItem.value = item
    previewDialogOpen.value = true
  }

  /**
   * CHỨC NĂNG: Đặt lại bộ lọc và đóng hộp thoại xem trước khi đổi hội thoại.
   */
  function resetMediaUiState() {
    mediaOriginFilter.value = 'all'
    previewDialogOpen.value = false
    previewMediaItem.value = null
  }

  return {
    mediaOriginFilter,
    previewDialogOpen,
    mediaFilterChips,
    filteredMediaItems,
    activePreviewItem,
    openMediaPreview,
    resetMediaUiState,
  }
}
