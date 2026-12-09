/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập trung hằng số và dữ liệu tĩnh dùng chung cho
 * module VisualStyle (Create/Edit/Detail/List).
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Loại bỏ trùng lặp hằng số giữa `VisualStyleCreate`, `VisualStyleEdit`,
 *   `VisualStyleDetailDialog` và `VisualStyleList`.
 *
 * CÁC HẰNG SỐ EXPORT TRONG FILE:
 * - VISUAL_STYLE_POLL_INTERVAL_MS, VISUAL_STYLE_POLL_MAX_ATTEMPTS.
 * - DEFAULT_PRESERVE_SUGGESTIONS, DEFAULT_FORBIDDEN_SUGGESTIONS.
 * - VISUAL_STYLE_STATUS_META_MAP, VISUAL_STYLE_SUBJECT_PRESETS.
 * - VISUAL_STYLE_ASPECT_RATIO_LABELS, VISUAL_STYLE_SORT_OPTIONS.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: các hằng số read-only phục vụ UI và validation phía client.
 * =====================================================================
 */

export const VISUAL_STYLE_POLL_INTERVAL_MS = 2000

export const VISUAL_STYLE_POLL_MAX_ATTEMPTS = 90 // ~3 phút

export const DEFAULT_PRESERVE_SUGGESTIONS = [
  'Giữ rõ logo',
  'Giữ nét khuôn mặt',
  'Giữ đúng dáng sản phẩm',
  'Chữ sắc nét',
  'Màu sắc thương hiệu',
  'Chất liệu bề mặt',
]

export const DEFAULT_FORBIDDEN_SUGGESTIONS = [
  'Không watermark',
  'Không biến dạng bàn tay',
  'Không thừa ngón tay',
  'Không chữ lỗi hoặc mờ',
  'Không nền rối',
  'Không da nhựa giả tạo',
]

export const VISUAL_STYLE_STATUS_META_MAP = {
  active: { label: 'Hoạt động', color: 'success' },
  analyzed: { label: 'Đã giải mã', color: 'info' },
  analyzing: { label: 'Đang giải mã', color: 'warning' },
  draft: { label: 'Nháp', color: 'secondary' },
  archived: { label: 'Lưu trữ', color: 'secondary' },
  failed: { label: 'Thất bại', color: 'error' },
}

export const VISUAL_STYLE_SUBJECT_PRESETS = [
  'Quán cà phê hiện đại bên phố lúc hoàng hôn',
  'Sản phẩm chai thủy tinh đặt trên mặt bàn đá tự nhiên',
  'Chuyên gia công nghệ thuyết trình trên sân khấu hiện đại',
]

export const VISUAL_STYLE_ASPECT_RATIO_LABELS = {
  '1:1': 'Vuông 1:1',
  '4:3': 'Ngang 4:3',
  '3:4': 'Dọc 3:4',
  '16:9': 'Ngang rộng 16:9',
  '9:16': 'Dọc dài 9:16',
}

export const VISUAL_STYLE_SORT_OPTIONS = [
  { title: 'Mới nhất', value: 'newest' },
  { title: 'Độ tin cậy cao nhất', value: 'confidence' },
  { title: 'Tên A–Z', value: 'name' },
]
