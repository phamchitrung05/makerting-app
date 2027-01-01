/*
 * =====================================================================
 * CHỨC NĂNG FILE: Hàm thuần tính nhãn trạng thái giải mã DNA cho chất
 * liệu hình ảnh trong Kho Chất liệu Thiết kế (`visualIngredientStatus`).
 * =====================================================================
 * CÁC HÀM TRONG FILE:
 * - visualIngredientDnaBadge(item): Trả `{ label, color, title }` cho chip trạng thái DNA.
 * =====================================================================
 */

/**
 * =====================================================================
 * CHỨC NĂNG: Trả thông tin nhãn trạng thái giải mã DNA của một chất liệu
 * (bảng màu dùng trạng thái đo riêng; các ngăn khác phân biệt
 * DNA riêng của ngăn và bộ 8 DNA chung).
 * =====================================================================
 * INPUT : item (Object | null | undefined) — bản ghi chất liệu từ API.
 * OUTPUT: { label: string, color: string, title: string | undefined }
 * SIDE EFFECT: Không.
 * =====================================================================
 */
export function visualIngredientDnaBadge(item) {
  if (item?.ingredient_category === 'color_palette') {
    const ready = item.latest_analysis && !item.needs_reanalysis

    return {
      label: ready ? 'Đã có bảng màu' : 'Chưa đo màu',
      color: ready ? 'success' : 'warning',
      title: undefined,
    }
  }

  if (item?.needs_reanalysis) {
    return {
      label: 'Cần giải mã lại',
      color: 'warning',
      title: 'Ảnh đã đổi vùng cắt hoặc đổi ngăn sau lần giải mã trước',
    }
  }

  if (item?.latest_analysis) {
    const isIngredientDna = item.latest_analysis.dna_view?.source === 'ingredient'

    return {
      label: isIngredientDna ? 'DNA riêng' : '8 DNA',
      color: 'success',
      title: undefined,
    }
  }

  return {
    label: '0đ Lab',
    color: 'secondary',
    title: undefined,
  }
}
