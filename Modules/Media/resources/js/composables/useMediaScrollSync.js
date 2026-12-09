/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable đồng bộ `PerfectScrollbar` bằng `ResizeObserver`
 * cho cột trái (`MediaNavSidebar`) và vùng lưới giữa của trang Media.
 * =====================================================================
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - updateAllScrollbars()   : gọi cập nhật rail cuộn cho cột trái và vùng lưới giữa.
 * - syncScrollbarObservers(): gắn `ResizeObserver` lên container và phần tử con.
 * - scrollGridToTop()       : cuộn vùng lưới giữa về đỉnh sau khi upload xong.
 * - cleanupScrollObservers(): ngắt `ResizeObserver` khi component unmount.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: `{ leftSidebarRef, gridScrollRef, updateAllScrollbars,
 *             syncScrollbarObservers, scrollGridToTop, cleanupScrollObservers }`.
 * =====================================================================
 */
import { nextTick, onBeforeUnmount, ref } from 'vue'

export function useMediaScrollSync() {
  const leftSidebarRef = ref(null)
  const gridScrollRef = ref(null)
  let scrollbarResizeObserver = null

  /**
   * CHỨC NĂNG: Cập nhật kích thước thanh cuộn cho cột trái và vùng lưới giữa.
   * INPUT: không. OUTPUT: void.
   */
  function updateAllScrollbars() {
    leftSidebarRef.value?.updateScrollbar?.()
    gridScrollRef.value?.ps?.update()
  }

  /**
   * CHỨC NĂNG: Gắn `ResizeObserver` lên container và phần tử con trong `PerfectScrollbar`
   * để tự cập nhật rail cuộn khi thay đổi thư mục, nạp dữ liệu hoặc đóng/mở cột phải.
   * INPUT: không. OUTPUT: void.
   */
  function syncScrollbarObservers() {
    if (typeof ResizeObserver === 'undefined')
      return

    if (!scrollbarResizeObserver) {
      scrollbarResizeObserver = new ResizeObserver(() => {
        updateAllScrollbars()
      })
    } else {
      scrollbarResizeObserver.disconnect()
    }

    for (const scrollComp of [leftSidebarRef.value?.getScrollRef?.(), gridScrollRef.value]) {
      const el = scrollComp?.$el
      if (!el)
        continue

      scrollbarResizeObserver.observe(el)
      for (const child of el.children) {
        if (!child.classList.contains('ps__rail-x') && !child.classList.contains('ps__rail-y'))
          scrollbarResizeObserver.observe(child)
      }
    }

    updateAllScrollbars()
  }

  /**
   * CHỨC NĂNG: Cuộn vùng lưới giữa lên vị trí đầu trang sau khi đưa ảnh mới vào đầu danh sách.
   * INPUT: không. OUTPUT: Promise<void>.
   */
  async function scrollGridToTop() {
    await nextTick()
    if (gridScrollRef.value?.$el)
      gridScrollRef.value.$el.scrollTop = 0
    gridScrollRef.value?.ps?.update()
  }

  /**
   * CHỨC NĂNG: Giải phóng `ResizeObserver` khi rời trang.
   * INPUT: không. OUTPUT: void.
   */
  function cleanupScrollObservers() {
    scrollbarResizeObserver?.disconnect()
    scrollbarResizeObserver = null
  }

  onBeforeUnmount(cleanupScrollObservers)

  return {
    leftSidebarRef,
    gridScrollRef,
    updateAllScrollbars,
    syncScrollbarObservers,
    scrollGridToTop,
    cleanupScrollObservers,
  }
}
