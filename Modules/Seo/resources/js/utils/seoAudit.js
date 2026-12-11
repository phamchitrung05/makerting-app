/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập hợp hàm thuần đánh giá chuẩn SEO On-page,
 * tính điểm vòng tròn (0–100), đo độ dài Meta và sinh Schema JSON-LD tĩnh.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt trong `Modules/Seo/resources/js/utils/` vì toàn bộ hàm thuần,
 *   không phụ thuộc Vue reactivity hay gọi API.
 *
 * CÁC HÀM & HẰNG SỐ EXPORT TRONG FILE:
 * - SEO_TITLE_MIN / SEO_TITLE_MAX       : Ngưỡng chuẩn SEO Title (30–70 ký tự).
 * - SEO_DESC_MIN / SEO_DESC_MAX         : Ngưỡng chuẩn Meta Description (70–160 ký tự).
 * - SEO_OG_TITLE_MAX / SEO_OG_DESC_MAX  : Ngưỡng chia sẻ OpenGraph (95 / 200 ký tự).
 * - resolveSeoLengthMeta()              : Đánh giá độ dài Title / Meta Description.
 * - buildSeoAuditChecks()               : Tính danh sách 6 tiêu chí kiểm tra On-page.
 * - computeSeoScoreMeta()               : Tính điểm 0–100, nhãn và màu trạng thái vòng tròn SEO.
 * - buildStaticSchemaPreview()          : Tạo JSON-LD mẫu tĩnh từ form hiện tại.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Dữ liệu form SEO tĩnh.
 * - OUTPUT: Metadata đánh giá độ dài, điểm vòng tròn (0–100), checklist và JSON-LD xem trước.
 * =====================================================================
 */

import { slugifyFallback } from '@modules/Core/resources/js/utils/slugHelper'

export const SEO_TITLE_MIN = 30
export const SEO_TITLE_MAX = 70
export const SEO_DESC_MIN = 70
export const SEO_DESC_MAX = 160
export const SEO_OG_TITLE_MAX = 95
export const SEO_OG_DESC_MAX = 200

/**
 * CHỨC NĂNG: Đánh giá độ dài chuẩn Google cho SEO Title hoặc Meta Description.
 * INPUT: len (number), minGood (number), maxGood (number), kindLabel (string).
 * OUTPUT: { text: string, color: string, progress: number }.
 */
export function resolveSeoLengthMeta(len, minGood, maxGood, kindLabel) {
  if (len === 0) {
    return {
      text: `Chưa có ${kindLabel} — khuyên ${minGood}–${maxGood} ký tự`,
      color: 'secondary',
      progress: 0,
    }
  }

  if (len < minGood) {
    return {
      text: `${len}/${maxGood} ký tự — Hơi ngắn (khuyên ${minGood}–${maxGood} ký tự)`,
      color: 'warning',
      progress: Math.min(100, Math.round((len / maxGood) * 100)),
    }
  }

  if (len <= maxGood) {
    return {
      text: `${len}/${maxGood} ký tự — Đạt chuẩn hiển thị Google`,
      color: 'success',
      progress: Math.min(100, Math.round((len / maxGood) * 100)),
    }
  }

  return {
    text: `${len}/${maxGood} ký tự — Vượt ${maxGood} ký tự, công cụ tìm kiếm có thể cắt dấu "..."`,
    color: 'error',
    progress: 100,
  }
}

/**
 * CHỨC NĂNG: Tạo danh sách 6 tiêu chí kiểm tra chuẩn SEO On-page theo dữ liệu hiện tại.
 * INPUT: { focusKeyword: string, title: string, description: string, slug: string, ogImageUrl: string }.
 * OUTPUT: Array<{ key: string, label: string, passed: boolean }>.
 */
export function buildSeoAuditChecks({ focusKeyword, title, description, slug, ogImageUrl }) {
  const kw = String(focusKeyword || '').trim().toLowerCase()
  const kwSlug = kw ? slugifyFallback(kw) : ''
  const cleanTitle = String(title || '').trim()
  const cleanDesc = String(description || '').trim()
  const cleanSlug = String(slug || '').trim().toLowerCase()

  return [
    {
      key: 'kw_title',
      label: 'Từ khóa chính xuất hiện trong Tiêu đề SEO',
      passed: Boolean(kw && cleanTitle.toLowerCase().includes(kw)),
    },
    {
      key: 'kw_desc',
      label: 'Từ khóa chính xuất hiện trong Mô tả SEO',
      passed: Boolean(kw && cleanDesc.toLowerCase().includes(kw)),
    },
    {
      key: 'kw_slug',
      label: 'Từ khóa chính xuất hiện trong đường dẫn (Slug)',
      passed: Boolean(kwSlug && cleanSlug.includes(kwSlug)),
    },
    {
      key: 'title_len',
      label: `Độ dài Tiêu đề SEO đạt chuẩn (${SEO_TITLE_MIN}–${SEO_TITLE_MAX} ký tự)`,
      passed: cleanTitle.length >= SEO_TITLE_MIN && cleanTitle.length <= SEO_TITLE_MAX,
    },
    {
      key: 'desc_len',
      label: `Độ dài Mô tả SEO đạt chuẩn (${SEO_DESC_MIN}–${SEO_DESC_MAX} ký tự)`,
      passed: cleanDesc.length >= SEO_DESC_MIN && cleanDesc.length <= SEO_DESC_MAX,
    },
    {
      key: 'og_image',
      label: 'Đã thiết lập Ảnh đại diện chia sẻ (OG Image)',
      passed: Boolean(String(ogImageUrl || '').trim()),
    },
  ]
}

/**
 * CHỨC NĂNG: Tính điểm vòng tròn (0–100), nhãn đánh giá và màu từ danh sách kiểm tra SEO.
 * INPUT: checks (Array<{ passed: boolean }>).
 * OUTPUT: { score: number, passed: number, total: number, color: string, label: string }.
 */
export function computeSeoScoreMeta(checks) {
  const list = Array.isArray(checks) ? checks : []
  const total = list.length
  if (!total)
    return { score: 0, passed: 0, total: 0, color: 'secondary', label: 'Chưa đánh giá' }

  const passed = list.filter(item => item.passed).length
  const score = Math.round((passed / total) * 100)

  if (score >= 80)
    return { score, passed, total, color: 'success', label: 'Tốt' }

  if (score >= 50)
    return { score, passed, total, color: 'warning', label: 'Trung bình' }

  return { score, passed, total, color: 'error', label: 'Cần cải thiện' }
}

/**
 * CHỨC NĂNG: Tạo JSON-LD mẫu tĩnh để hiển thị xem trước trong tab Schema.
 * INPUT: seoForm (Object).
 * OUTPUT: string (JSON đã format 2 dấu cách).
 */
export function buildStaticSchemaPreview(seoForm) {
  const rawType = String(seoForm?.schemaType || 'Product')
  const schemaType = rawType.split(' ')[0] || 'Product'
  const base = String(seoForm?.baseDomain || 'https://tiemnhame.vn/')
  const slug = String(seoForm?.slug || 'san-pham-mau').replace(/^\/+/, '')

  const payload = {
    '@context': 'https://schema.org',
    '@type': schemaType,
    name: seoForm?.breadcrumbTitle || seoForm?.seoTitle || 'Tên nội dung mẫu',
    description: seoForm?.metaDescription || '',
    url: seoForm?.canonicalUrl || `${base}${slug}`,
  }

  return JSON.stringify(payload, null, 2)
}
