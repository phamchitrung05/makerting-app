/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dữ liệu tĩnh & hằng số cấu hình UI cho module Media.
 * =====================================================================
 * Tập trung danh sách nhãn phong cách AI, bộ preset phong cách, tỷ lệ
 * khung hình mặc định, quyền hiển thị và bộ lọc loại media dùng chung
 * giữa MediaDetailSidebar, MediaPickerDialog và AiGenerateImageDialog.
 * =====================================================================
 */

export const MEDIA_AI_STYLE_LABELS = {
  watercolor: 'Mực nước / Vẽ tay',
  cute: 'Dễ thương / Cute',
  minimal: 'Tối giản / Minimal',
  realistic: 'Thực tế / Realistic',
  poster: 'Poster / Quảng bá',
}

export const MEDIA_AI_VISUAL_STYLES = [
  {
    value: 'watercolor',
    title: 'Mực nước / Vẽ tay',
    image: 'https://images.unsplash.com/photo-1556679343-c7306c1976bc?w=200',
  },
  {
    value: 'cute',
    title: 'Dễ thương / Cute',
    image: 'https://images.unsplash.com/photo-1563089145-599997674d42?w=200',
  },
  {
    value: 'minimal',
    title: 'Tối giản / Minimal',
    image: 'https://images.unsplash.com/photo-1513519245088-0e12902e5a38?w=200',
  },
  {
    value: 'realistic',
    title: 'Thực tế / Realistic',
    image: 'https://images.unsplash.com/photo-1509042239860-f550ce710b93?w=200',
  },
  {
    value: 'poster',
    title: 'Poster / Quảng bá',
    image: 'https://images.unsplash.com/photo-1558655146-d09347e92766?w=200',
  },
]

export const MEDIA_AI_FALLBACK_ASPECT_RATIOS = [
  { value: '1:1', label: 'Vuông', res: '1024 x 1024 px', boxWidth: 16, boxHeight: 16 },
]

export const MEDIA_AI_BATCH_COUNT_OPTIONS = [1, 2, 4]

export const MEDIA_VISIBILITY_OPTIONS = [
  { title: 'Công khai (Public)', value: 'public' },
  { title: 'Riêng tư (Private)', value: 'private' },
]

export const MEDIA_PICKER_KIND_OPTIONS = [
  { title: 'Tất cả loại', value: '' },
  { title: 'Hình ảnh', value: 'image' },
  { title: 'Video', value: 'video' },
  { title: 'Âm thanh', value: 'audio' },
  { title: 'Tài liệu', value: 'document' },
  { title: 'File nén', value: 'archive' },
]
