/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable tự động cập nhật ngầm tiến độ tạo ảnh cho bộ
 * phương án (`useVisualExplorationPolling`).
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - useVisualExplorationPolling(store, intervalMs): Khi bộ đang ở trạng
 *   thái `generating`, tự gọi `loadPack(id, { silent: true })` mỗi 3 giây,
 *   lượt sau chỉ chạy sau khi lượt trước kết thúc; bỏ qua lỗi mạng và dừng
 *   ngay khi hết `generating`, đổi bộ hoặc unmount.
 * =====================================================================
 */
import { onBeforeUnmount, watch } from 'vue'

/**
 * CHỨC NĂNG: Theo dõi trạng thái tạo ảnh của bộ phương án hiện tại và tải ngầm định kỳ.
 * INPUT : store (useVisualExplorationStore), intervalMs (number, mặc định 3000ms).
 * OUTPUT: { stopPolling: Function }.
 * SIDE EFFECT: Lập lịch setTimeout và gọi `store.loadPack(id, { silent: true })`.
 */
export function useVisualExplorationPolling(store, intervalMs = 3000) {
  let timerId = null
  let activeRunToken = 0
  let isUnmounted = false

  /**
   * CHỨC NĂNG: Dừng hoàn toàn vòng lặp tải ngầm hiện tại và hủy timer chờ.
   * INPUT : Không.
   * OUTPUT: void.
   */
  function stopPolling() {
    activeRunToken += 1
    if (timerId !== null) {
      clearTimeout(timerId)
      timerId = null
    }
  }

  /**
   * CHỨC NĂNG: Đặt hẹn giờ cho lượt tải ngầm kế tiếp sau khi lượt trước đã xong.
   * INPUT : packId (number|string), token (number).
   * OUTPUT: void.
   */
  function scheduleNext(packId, token) {
    if (isUnmounted || token !== activeRunToken)
      return

    timerId = setTimeout(async () => {
      timerId = null

      if (isUnmounted || token !== activeRunToken)
        return

      if (store.pack?.status !== 'generating' || Number(store.pack?.id) !== Number(packId)) {
        stopPolling()

        return
      }

      try {
        await store.loadPack(packId, { silent: true })
      }
      catch {
        // Bỏ qua lỗi mạng tạm thời và tiếp tục thử ở lượt kế tiếp
      }

      if (isUnmounted || token !== activeRunToken)
        return

      if (store.pack?.status === 'generating' && Number(store.pack?.id) === Number(packId))
        scheduleNext(packId, token)
    }, intervalMs)
  }

  watch(
    () => [store.pack?.id ?? null, store.pack?.status ?? null],
    ([packId, status]) => {
      stopPolling()

      if (packId && status === 'generating')
        scheduleNext(packId, activeRunToken)
    },
    { immediate: true },
  )

  onBeforeUnmount(() => {
    isUnmounted = true
    stopPolling()
  })

  return {
    stopPolling,
  }
}
