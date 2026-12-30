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
 * CHỨC NĂNG: Trả thông tin nhãn trạng thái giải mã 8 DNA của một chất liệu.
 * =====================================================================
 * INPUT : item (Object | null | undefined) — bản ghi chất liệu từ API.
 * OUTPUT: { label: string, color: string, title: string | undefined }
 * SIDE EFFECT: Không.
 * =====================================================================
 */
export function visualIngredientDnaBadge(item) {
  if (item?.latest_analysis) {
    return {
      label: '8 DNA',
      color: 'success',
      title: undefined,
    }
  }

  if (item?.needs_reanalysis) {
    return {
      label: 'Cần giải mã lại',
      color: 'warning',
      title: 'Ảnh đã đổi vùng cắt sau lần giải mã trước',
    }
  }

  return {
    label: '0đ Lab',
    color: 'secondary',
    title: undefined,
  }
}
