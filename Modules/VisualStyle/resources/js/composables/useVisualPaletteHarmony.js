/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý gợi ý phối màu và bản gốc trong một lần mở form.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - useVisualPaletteHarmony(): nối bản nháp với hàm lấy gợi ý.
 * - reset(), cancel(): nạp bảng mới, hủy lượt đang chạy khi đổi nguồn hoặc đóng.
 * - load(), retry(), changeMain(), changing: tính gợi ý, thử lại và theo dõi đổi cặp màu.
 * - select(), edit(): áp dụng lựa chọn và giữ riêng chỉnh sửa trên bảng gốc.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): bản nháp và API → trạng thái, thao tác và màu hiển thị.
 * =====================================================================
 */
import { reactive } from 'vue'
import { copyVisualPaletteColors, visualHarmonyPayload, visualPaletteMains } from '../utils/visualColorPalette'

/**
 * CHỨC NĂNG: Giữ màu đã lưu cho tới khi nhân viên chủ động chọn kiểu hoặc đổi màu chính.
 * INPUT: Bản nháp của form và hàm gọi API. OUTPUT: Trạng thái và thao tác phối màu.
 */
export function useVisualPaletteHarmony(draft, request) {
  const state = reactive({
    key: null, source: [], mains: [], options: [], detected: null,
    loading: false, failed: false, pending: null,

    /** INPUT: Kiểu và yêu cầu hiện tại. OUTPUT: Chỉ khóa lưới khi chờ thay màu của bản phối. */
    get changing() {
      return Boolean(this.loading && this.pending && this.key)
    },
  })

  let controller
  let preferred = []

  /** INPUT: Lượt gọi hiện tại. OUTPUT: Hủy và ngăn phản hồi muộn cập nhật bản nháp. */
  function cancel() {
    controller?.abort()
    state.loading = false
  }

  /**
   * CHỨC NĂNG: Nạp bảng mới hoặc bảng đã lưu, kể cả dữ liệu cũ chỉ có màu.
   * INPUT: Màu hiển thị và phân tích đã lưu nếu có. OUTPUT: Bản nháp và gợi ý mới.
   */
  function reset(colors = [], analysis = null) {
    cancel()

    const source = analysis?.palette_source_colors
    const key = source?.length && colors.length ? analysis.ingredient_dna?.fields?.harmony : null

    draft.colors = copyVisualPaletteColors(colors)
    state.key = key || null
    state.source = key ? copyVisualPaletteColors(source) : draft.colors
    preferred = key ? visualPaletteMains(colors) : []
    state.mains = preferred
    state.pending = null
    state.options = []
    state.detected = null
    state.failed = false
    if (colors.length)
      return load()
  }

  /**
   * CHỨC NĂNG: Chỉ thay màu trên lưới khi tính lại theo cặp màu do nhân viên vừa chọn.
   * INPUT: Màu gốc và cặp đang yêu cầu. OUTPUT: Các kiểu phối hoặc thông báo thử lại.
   * SIDE EFFECT: Hủy lượt trước, gọi API. EXCEPTION: Giữ nguyên màu khi lỗi.
   */
  async function load() {
    cancel()
    controller = new AbortController()

    const { signal } = controller
    const payload = visualHarmonyPayload(state.source, state.pending ?? preferred)

    state.loading = true
    state.failed = false
    try {
      const result = await request(payload, signal)
      if (signal.aborted)
        return

      if (!Array.isArray(result?.options) || !result.options.length
        || !Array.isArray(result.mains) || !result.mains.length
        || result.options.some(option => !option?.key || !Array.isArray(option.colors) || !option.colors.length))
        throw new Error('Thiếu gợi ý phối màu.')

      if (state.changing) {
        const option = result.options.find(item => item.key === state.key)
        if (!option?.colors?.length)
          throw new Error('Thiếu kiểu phối đang chọn.')

        draft.colors = copyVisualPaletteColors(option.colors)
      }

      state.options = result.options
      state.detected = result.detected
      if (state.pending || !state.key || state.mains.length !== 2)
        state.mains = result.mains
      preferred = payload.mains ?? []
      state.pending = null
    }
    catch {
      if (!signal.aborted)
        state.failed = true
    }
    finally {
      if (!signal.aborted)
        state.loading = false
    }
  }

  /** INPUT: Lượt vừa lỗi. OUTPUT: Thử lại đúng cặp màu, không ghi đè bảng đã lưu khi chỉ nạp gợi ý. */
  function retry() {
    if (state.failed)
      return load()
  }

  /** INPUT: Vị trí và mã màu gốc. OUTPUT: Đổi chỗ nếu chọn màu bên cạnh, tính lại theo đúng thứ tự. */
  function changeMain(index, hex) {
    const pair = [...(state.pending && state.loading ? state.pending : state.mains)]
    if (pair[index] === hex)
      return

    if (pair[1 - index] === hex)
      pair[1 - index] = pair[index]
    pair[index] = hex
    if (!visualHarmonyPayload(state.source, pair).mains)
      return

    state.pending = pair

    return load()
  }

  /** INPUT: Mã kiểu hoặc null. OUTPUT: Áp dụng ngay màu đã tính hoặc khôi phục đúng bản gốc. */
  function select(key) {
    if (state.key === key)
      return

    const colors = key ? state.options.find(item => item.key === key)?.colors : state.source
    if (!colors?.length || (key && state.loading))
      return

    state.key = key
    draft.colors = copyVisualPaletteColors(colors)
  }

  /** INPUT: Màu vừa chỉnh tay. OUTPUT: Cập nhật lưới, chỉ tính lại khi sửa màu gốc. */
  function edit(colors) {
    if (state.changing)
      return

    draft.colors = colors
    if (state.key)
      return

    state.source = draft.colors
    state.pending = null
    preferred = visualHarmonyPayload(colors, preferred).mains ?? []
    state.mains = preferred
    state.options = []
    state.detected = null

    return load()
  }

  return { state, reset, cancel, retry, changeMain, select, edit }
}
