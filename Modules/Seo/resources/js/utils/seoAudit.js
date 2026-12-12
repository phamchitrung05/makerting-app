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
 * CHỨC NĂNG: Loại bỏ thẻ HTML và chuẩn hóa khoảng trắng để phân tích văn bản thuần.
 * INPUT: value (string). OUTPUT: string.
 */
function stripHtmlText(value) {
  return String(value || '')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;/gi, ' ')
    .replace(/\s+/g, ' ')
    .trim()
}

/**
 * CHỨC NĂNG: Phân tích độ dễ đọc thực tế từ nội dung sản phẩm/bài viết.
 * INPUT: context ({ title?, shortDescription?, description?, rawText? }).
 * OUTPUT: { score, label, color, wordCount, avgSentenceWords, readingMinutes, metrics }.
 */
export function analyzeSeoReadability(context = {}) {
  const parts = [
    String(context?.shortDescription || '').trim(),
    String(context?.description || '').trim(),
  ].filter(Boolean)

  const combinedRaw = String(context?.rawText || parts.join('\n\n') || '').trim()
  const plain = stripHtmlText(combinedRaw)

  if (!plain) {
    return {
      score: 0,
      label: 'Chưa có nội dung',
      color: 'secondary',
      wordCount: 0,
      avgSentenceWords: 0,
      readingMinutes: 0,
      metrics: [
        {
          key: 'content_length',
          label: 'Chưa có nội dung mô tả chi tiết',
          status: 'warning',
          note: 'Hãy nhập mô tả ngắn hoặc giới thiệu chi tiết sản phẩm để chấm điểm độ dễ đọc.',
        },
        {
          key: 'sentence_length',
          label: 'Độ dài câu văn trung bình',
          status: 'warning',
          note: 'Khuyên viết câu ngắn gọn (10–20 từ/câu) để khách dễ đọc trên di động.',
        },
        {
          key: 'headings',
          label: 'Phân tách đoạn & ý chính',
          status: 'warning',
          note: 'Nên chia đoạn rõ ràng hoặc dùng gạch đầu dòng cho thông số, ưu điểm.',
        },
        {
          key: 'transition_words',
          label: 'Từ nối & mạch văn tự nhiên',
          status: 'warning',
          note: 'Sử dụng thêm từ nối giúp nội dung thuyết phục và dễ theo dõi hơn.',
        },
      ],
    }
  }

  const words = plain.split(/\s+/).filter(Boolean)
  const wordCount = words.length
  const sentences = plain.split(/[.!?…\n]+/).map(s => s.trim()).filter(Boolean)
  const sentenceCount = Math.max(1, sentences.length)
  const avgSentenceWords = Math.round(wordCount / sentenceCount)
  const readingMinutes = Math.max(1, Math.round(wordCount / 200))

  const paragraphs = combinedRaw
    .replace(/<\/(?:p|div|li|h[1-6])>/gi, '\n')
    .replace(/<[^>]+>/g, ' ')
    .split(/\n+/)
    .map(p => p.trim())
    .filter(Boolean)

  const maxParagraphWords = paragraphs.reduce((max, p) => {
    const count = p.split(/\s+/).filter(Boolean).length

    return count > max ? count : max
  }, wordCount)

  const hasStructure = /<h[23]|^#{2,3}\s|^[•\-*+]\s|\n+/im.test(combinedRaw) && paragraphs.length >= 2

  const transitionMarkers = [
    'tuy nhiên',
    'ngoài ra',
    'bên cạnh đó',
    'do đó',
    'vì vậy',
    'hơn nữa',
    'đồng thời',
    'ví dụ',
    'nhờ đó',
    'đặc biệt',
    'tóm lại',
    'đầu tiên',
    'tiếp theo',
    'cuối cùng',
    'nhưng',
    'nên',
    'vì thế',
    'giúp',
    'phù hợp',
  ]

  const lowerSentences = sentences.map(s => s.toLowerCase())
  const transitionMatches = lowerSentences.filter(s => transitionMarkers.some(m => s.includes(m))).length
  const transitionPct = Math.round((transitionMatches / sentenceCount) * 100)

  let score = 0
  score += wordCount >= 120 ? 30 : (wordCount >= 50 ? 20 : 10)
  score += avgSentenceWords <= 22 ? 25 : (avgSentenceWords <= 30 ? 15 : 5)
  score += maxParagraphWords <= 120 ? 20 : 10
  score += hasStructure ? 15 : 5
  score += transitionPct >= 25 ? 10 : (transitionPct >= 10 ? 6 : 2)
  score = Math.min(100, Math.max(0, score))

  let label = 'Cần cải thiện'
  let color = 'error'
  if (score >= 80) {
    label = 'Dễ đọc'
    color = 'success'
  } else if (score >= 55) {
    label = 'Trung bình'
    color = 'warning'
  }

  return {
    score,
    label,
    color,
    wordCount,
    avgSentenceWords,
    readingMinutes,
    metrics: [
      {
        key: 'sentence_length',
        label: `Độ dài câu văn trung bình (${avgSentenceWords} từ/câu)`,
        status: avgSentenceWords <= 22 ? 'good' : 'warning',
        note: avgSentenceWords <= 22
          ? 'Câu văn gọn gàng, dễ đọc lướt trên màn hình điện thoại.'
          : 'Một số câu hơi dài (> 22 từ); nên tách thành câu ngắn hơn.',
      },
      {
        key: 'paragraph_length',
        label: `Độ dài đoạn văn (tối đa ${maxParagraphWords} từ/đoạn)`,
        status: maxParagraphWords <= 120 ? 'good' : 'warning',
        note: maxParagraphWords <= 120
          ? 'Bố cục đoạn tách hợp lý, không gây mỏi mắt.'
          : 'Có đoạn văn vượt 120 từ; nên ngắt xuống dòng để thoáng hơn.',
      },
      {
        key: 'headings',
        label: 'Phân tách đoạn & cấu trúc ý (H2/H3/gạch đầu dòng)',
        status: hasStructure ? 'good' : 'warning',
        note: hasStructure
          ? `Đã chia ${paragraphs.length} đoạn/ý giúp người đọc và Google dễ nắm bắt.`
          : 'Nên chia mô tả thành các đoạn rõ ràng hoặc bổ sung danh sách ưu điểm.',
      },
      {
        key: 'transition_words',
        label: `Từ nối & mạch diễn đạt (${transitionPct}% câu)`,
        status: transitionPct >= 20 ? 'good' : 'warning',
        note: transitionPct >= 20
          ? 'Mạch văn liên kết tự nhiên, dẫn dắt tốt.'
          : 'Khuyên bổ sung thêm từ nối/ý giải thích công dụng để tăng tính thuyết phục.',
      },
    ],
  }
}

/**
 * CHỨC NĂNG: Chuẩn hóa chuỗi Schema Type hiển thị sang `@type` hợp lệ của Schema.org.
 * INPUT: rawType (string). OUTPUT: string.
 */
export function normalizeSchemaType(rawType) {
  const clean = String(rawType || 'Product').trim()
  if (clean.startsWith('Article'))
    return 'BlogPosting'

  return clean.split(' ')[0] || 'Product'
}

/**
 * CHỨC NĂNG: Dựng JSON-LD Schema.org từ form SEO & dữ liệu thực thể (Product/...).
 * INPUT: seoForm (Object), entityContext (Object|null).
 * OUTPUT: string (JSON đã format 2 dấu cách).
 */
export function buildLiveSchemaPreview(seoForm, entityContext = null) {
  if (seoForm?.schemaEnabled === false)
    return '// Đang tắt ghi đè Schema tùy chỉnh (hệ thống dùng cấu hình mặc định nếu có)'

  const schemaType = normalizeSchemaType(seoForm?.schemaType || 'Product')
  const base = String(seoForm?.baseDomain || 'https://tiemnhame.vn/').replace(/\/?$/, '/')
  const slug = String(seoForm?.slug || 'san-pham-mau').replace(/^\/+/, '')
  const url = seoForm?.canonicalUrl || (slug ? `${base}${slug}` : base)
  const name = seoForm?.seoTitle || entityContext?.title || seoForm?.breadcrumbTitle || 'Tên nội dung mẫu'
  const description = seoForm?.metaDescription || entityContext?.shortDescription || ''
  const image = seoForm?.ogImageUrl || seoForm?.fallbackOgImageUrl || entityContext?.thumbnailUrl || ''

  const payload = {
    '@context': 'https://schema.org',
    '@type': schemaType,
    name,
    description,
    url,
  }

  if (image)
    payload.image = [image]

  if (schemaType === 'Product' && entityContext?.type === 'product') {
    if (entityContext?.sku)
      payload.sku = entityContext.sku

    const stockQty = entityContext?.stockQty

    payload.offers = {
      '@type': 'Offer',
      priceCurrency: 'VND',
      price: Number(entityContext?.price ?? 0),
      availability: stockQty === null || stockQty === undefined || Number(stockQty) > 0
        ? 'https://schema.org/InStock'
        : 'https://schema.org/OutOfStock',
    }
  }

  return JSON.stringify(payload, null, 2)
}

/**
 * CHỨC NĂNG: Tạo JSON-LD mẫu tĩnh để hiển thị xem trước trong tab Schema.
 * INPUT: seoForm (Object).
 * OUTPUT: string (JSON đã format 2 dấu cách).
 */
export function buildStaticSchemaPreview(seoForm) {
  return buildLiveSchemaPreview(seoForm, null)
}
