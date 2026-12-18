/*
 * =====================================================================
 * CHỨC NĂNG FILE: Danh sách phân vùng (`scope`) chuẩn cho module Taxonomy.
 * =====================================================================
 */

export const TAXONOMY_SCOPE_OPTIONS = [
  { title: 'Dùng chung', value: '' },
  { title: 'Sản phẩm', value: 'product' },
  { title: 'Blog', value: 'blog' },
  { title: 'DNA Ảnh', value: 'visual_style' },
  { title: 'DNA Văn phong', value: 'writing_profile' },
  { title: 'YouTube', value: 'youtube' },
  { title: 'Campaign', value: 'campaign' },
  { title: 'Hộp thư OmniInbox', value: 'omni_inbox' },
]

export const TAXONOMY_FILTER_OPTIONS = [
  { title: 'Tất cả', value: '' },
  { title: 'Dùng chung', value: 'shared' },
  ...TAXONOMY_SCOPE_OPTIONS.slice(1),
]

export function getTaxonomyScopeLabel(scope) {
  const clean = String(scope ?? '').trim()
  if (!clean)
    return 'Dùng chung'

  const matched = TAXONOMY_SCOPE_OPTIONS.find(opt => opt.value === clean)

  return matched ? matched.title : clean
}
