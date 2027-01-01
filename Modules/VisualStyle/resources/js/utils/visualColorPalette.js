/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục bảng màu và phép biến đổi màu thuần cho kho.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - ingredientPaletteColors(item): lấy màu từ DNA hoặc số đo.
 * - swapVisualPaletteRole(colors, index, role): đổi chỗ vai trò duy nhất.
 * - prioritizeVisualAccent(): đưa màu nhấn đã chọn lên đầu nhóm nhấn.
 * - copyVisualPaletteColors(): khôi phục các hàng màu độc lập theo thứ tự gốc.
 * - visualPaletteMains(), visualHarmonyPayload(): lấy và kiểm tra cặp màu chính khi phối.
 * - visualPalettePayload(): dựng phần màu gửi khi tạo hoặc sửa bảng.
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

/**
 * CHỨC NĂNG: Đưa màu được chọn lên đầu nhóm nhấn, giữ nguyên vị trí các vai trò khác.
 * INPUT: Bảng màu và vị trí ô chọn. OUTPUT: Bảng mới hoặc bảng cũ nếu không cần đổi.
 */
export function prioritizeVisualAccent(colors, index) {
  const accents = colors.filter(color => color.role === 'accent')
  const selected = colors[index]
  if (selected?.role !== 'accent' || selected === accents[0])
    return colors

  accents.splice(accents.indexOf(selected), 1)
  accents.unshift(selected)

  return colors.map(color => color.role === 'accent' ? accents.shift() : color)
}

/** CHỨC NĂNG: Sao chép đúng màu, vai trò và tỷ lệ. INPUT: Các hàng màu. OUTPUT: Bản riêng chỉ có khóa API. */
export function copyVisualPaletteColors(colors) {
  return colors.map(({ role, hex, ratio }) => ratio === undefined ? { role, hex } : { role, hex, ratio })
}

/** CHỨC NĂNG: Lấy màu theo vai trò đã lưu. INPUT: Bảng đã phối. OUTPUT: Mã chủ đạo trước, phụ sau. */
export function visualPaletteMains(colors) {
  return ['primary', 'secondary'].map(role => colors.find(color => color.role === role)?.hex).filter(Boolean)
}

/**
 * CHỨC NĂNG: Để máy tự chọn nếu thiếu màu, trùng mã hoặc màu đã bị bỏ khỏi bảng gốc.
 * INPUT: Bảng gốc và cặp màu tùy chọn. OUTPUT: Dữ liệu gửi đến API gợi ý.
 */
export function visualHarmonyPayload(source, mains = []) {
  const colors = copyVisualPaletteColors(source)
  const pair = mains.map(hex => colors.find(color => color.hex.toUpperCase() === hex?.toUpperCase())?.hex)

  return pair.length === 2 && pair.every(Boolean) && pair[0] !== pair[1] ? { colors, mains: pair } : { colors }
}

/**
 * CHỨC NĂNG: Gửi null để bỏ kiểu cũ khi lưu lại màu gốc.
 * INPUT: Màu hiện tại, mã kiểu và màu gốc. OUTPUT: Các trường màu cho cả tạo và sửa.
 */
export function visualPalettePayload(colors, harmony, source) {
  const payload = { colors: copyVisualPaletteColors(colors), harmony: harmony ?? null }

  // eslint-disable-next-line camelcase -- tên trường theo API
  return harmony ? { ...payload, source_colors: copyVisualPaletteColors(source) } : payload
}
