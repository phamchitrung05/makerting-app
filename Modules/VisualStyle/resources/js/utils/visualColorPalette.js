/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục bảng màu và phép biến đổi màu thuần cho kho.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - ingredientPaletteColors(item): lấy màu từ DNA hoặc số đo.
 * - swapVisualPaletteRole(colors, index, role): đổi chỗ vai trò duy nhất.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): chất liệu hoặc danh sách màu → màu mới, giữ nguyên dữ liệu gốc.
 * =====================================================================
 */
export const VISUAL_PALETTE_ROLES = {
  background: 'Nền',
  text: 'Chữ',
  primary: 'Chủ đạo',
  secondary: 'Phụ',
  accent: 'Nhấn',
}

export const VISUAL_PALETTE_MOODS = [
  { value: 'fresh', title: 'Tươi mát' },
  { value: 'cozy', title: 'Ấm áp' },
  { value: 'cute', title: 'Dễ thương' },
  { value: 'luxury', title: 'Sang trọng' },
  { value: 'rustic', title: 'Mộc mạc' },
  { value: 'festive', title: 'Lễ hội / Tết' },
  { value: 'modern', title: 'Hiện đại' },
  { value: 'minimal', title: 'Tối giản' },
]

/**
 * CHỨC NĂNG: Ưu tiên vai trò đã lưu, gợi ý theo thứ tự nếu chỉ còn số đo.
 * INPUT: Chất liệu từ kho. OUTPUT: Tối đa tám màu riêng biệt, chỉ giữ các khóa API cho phép.
 */
export function ingredientPaletteColors(item) {
  const roles = item?.latest_analysis?.ingredient_dna?.fields?.color_roles
  const rows = roles?.length ? roles : item?.python_metrics_json?.palette
  const colors = []

  for (const row of rows ?? []) {
    const hex = row?.hex?.toUpperCase()
    if (!/^#[0-9A-F]{6}$/.test(hex) || colors.some(color => color.hex === hex))
      continue

    const role = row.role ?? ['primary', 'secondary'][colors.length] ?? 'accent'

    colors.push({ hex, role, ratio: row.ratio ?? null })
    if (colors.length === 8)
      break
  }

  return colors
}

/**
 * CHỨC NĂNG: Gán vai trò, trả vai trò cũ cho màu đang giữ vai trò mới trừ màu nhấn.
 * INPUT: Danh sách màu, vị trí và vai trò mới. OUTPUT: Danh sách giữ thứ tự, mã và tỷ lệ.
 */
export function swapVisualPaletteRole(colors, index, role) {
  const previous = colors[index]?.role
  if (!previous || previous === role || !Object.hasOwn(VISUAL_PALETTE_ROLES, role))
    return colors

  return colors.map((color, position) => {
    if (position === index)
      return { ...color, role }
    if (role !== 'accent' && color.role === role)
      return { ...color, role: previous }

    return color
  })
}
