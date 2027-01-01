/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa và sửa ý màu theo quy tắc của ba API gửi yêu cầu.
 * CÁC HÀM/METHOD TRONG FILE:
 * - cleanText(), visualIntentHex(), cleanVisualColorIntent(): lọc và giới hạn dữ liệu.
 * - editVisualColorIntent(): thêm, đổi hoặc xóa một mục mà không sửa bản gốc.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Ý màu và thay đổi → ba danh sách sạch.
 * =====================================================================
 */
import { VISUAL_PALETTE_ROLES, swapVisualPaletteRole } from './visualColorPalette'

/** INPUT: Chuỗi và giới hạn ký tự. OUTPUT: Nội dung đã cắt hoặc null nếu trống. */
function cleanText(value, limit) {
  return typeof value === 'string' ? [...value.trim()].slice(0, limit).join('').trim() || null : null
}

/** INPUT: Mã màu nhập tay hoặc từ API. OUTPUT: Mã sáu chữ số chuẩn hoặc chuỗi rỗng. */
export function visualIntentHex(value) {
  const hex = typeof value === 'string' ? value.trim().toUpperCase() : ''

  return /^#[0-9A-F]{6}$/.test(hex) ? hex : ''
}

/**
 * CHỨC NĂNG: Chỉ giữ trường được phép, lấy màu cuối cho vai trò duy nhất như máy chủ.
 * INPUT: Kết quả đọc hoặc bản sửa. OUTPUT: Bản mới không chứa nguồn hay dữ liệu chẩn đoán.
 */
export function cleanVisualColorIntent(raw = {}) {
  const result = { roles: [], avoid: [], questions: [] }

  for (const group of ['roles', 'avoid']) {
    const list = result[group]
    for (const item of Array.isArray(raw?.[group]) ? raw[group] : []) {
      const hex = visualIntentHex(item?.hex)
      const role = item?.role ?? null
      const validRole = typeof role === 'string' && Object.hasOwn(VISUAL_PALETTE_ROLES, role)
      if (!hex || (!validRole && !(group === 'avoid' && role === null)))
        continue

      if (group === 'roles' && role !== 'accent') {
        const previous = list.findIndex(row => row.role === role)
        if (previous !== -1)
          list.splice(previous, 1)
      }
      list.push({ role, hex, name: cleanText(item.name, 40) })
    }
    result[group] = group === 'roles' ? list.slice(-8) : list.slice(0, 8)
  }
  if (Array.isArray(raw?.questions))
    result.questions = raw.questions.map(q => cleanText(q, 200)).filter(Boolean).slice(0, 5)

  return result
}

/**
 * CHỨC NĂNG: Đổi chỗ vai trò đang dùng, cho phép nhiều màu nhấn và xóa câu hỏi.
 * INPUT: Bản hiện tại, nhóm, vị trí (-1 để thêm), màu mới (bỏ qua để xóa).
 * OUTPUT: Ý màu đã cập nhật hoặc giữ nguyên nếu vượt giới hạn.
 */
export function editVisualColorIntent(intent, { group, index, color }) {
  const next = cleanVisualColorIntent(intent)
  const list = next[group]
  if (!color)
    list.splice(index, 1)
  else if (index === -1 && list.length < 8)
    list.push(color)
  else if (list[index]) {
    if (group === 'roles')
      next.roles = swapVisualPaletteRole(list, index, color.role)
    next[group][index] = color
  }

  return cleanVisualColorIntent(next)
}
