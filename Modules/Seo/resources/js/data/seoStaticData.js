/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập hợp hằng số cấu hình và dữ liệu mẫu tĩnh cho khối
 * Tối ưu SEO (`SeoMetaCard`) — chỉ dùng dữ liệu tĩnh, chưa kết nối API.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt trong `Modules/Seo/resources/js/data/` với tiền tố `seo*StaticData.js`.
 * - Tách toàn bộ tabs, biến chèn nhanh, dropdown options, 5 nền tảng xem
 *   trước, điểm độ dễ đọc tĩnh và state khởi tạo mặc định khỏi `.vue`.
 *
 * CÁC HẰNG SỐ & HÀM EXPORT TRONG FILE:
 * - SEO_SAMPLE_OG_IMAGE_URL         : URL ảnh OG mẫu tĩnh.
 * - SEO_MAIN_TABS                   : 5 tab điều hướng của khối Tối ưu SEO.
 * - SEO_TITLE_TOKENS                : 4 biến chèn nhanh vào Tiêu đề SEO.
 * - SEO_ROBOTS_OPTIONS              : Tùy chọn chỉ thị Robots cho Google.
 * - SEO_MAX_SNIPPET_OPTIONS         : Tùy chọn độ dài đoạn trích (Max snippet).
 * - SEO_MAX_IMAGE_PREVIEW_OPTIONS   : Tùy chọn xem trước hình ảnh.
 * - SEO_SCHEMA_TYPES                : Danh sách loại Schema.org.
 * - SEO_TWITTER_CARD_OPTIONS        : Kiểu hiển thị thẻ X (Twitter Card).
 * - SEO_PREVIEW_PLATFORMS           : 5 nền tảng xem trước (Google, Facebook, X, Zalo, LinkedIn).
 * - SEO_READABILITY_STATIC_SCORE    : Điểm vòng tròn Độ dễ đọc mẫu tĩnh (0–100).
 * - SEO_READABILITY_STATIC_METRICS  : Danh sách tiêu chí phân tích độ dễ đọc tĩnh.
 * - SEO_SITEMAP_FREQ_OPTIONS        : Tần suất Sitemap cho tab Nâng cao.
 * - createDefaultSeoForm()          : Dữ liệu form SEO mẫu tĩnh ban đầu.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Các hằng số cấu hình và object state mẫu tĩnh.
 * =====================================================================
 */

export const SEO_SAMPLE_OG_IMAGE_URL = 'https://images.unsplash.com/photo-1513558161293-cdaf765ed2fd?w=300'

export const SEO_MAIN_TABS = [
  { value: 'seo', label: 'SEO', icon: 'tabler-layers-intersect' },
  { value: 'readability', label: 'Độ dễ đọc', icon: 'tabler-book' },
  { value: 'schema', label: 'Schema (Dữ liệu có cấu trúc)', icon: 'tabler-code' },
  { value: 'social', label: 'Mạng xã hội', icon: 'tabler-share' },
  { value: 'advanced', label: 'Nâng cao', icon: 'tabler-settings' },
]

export const SEO_TITLE_TOKENS = [
  { label: 'Tên sản phẩm', value: '{{ten_san_pham}}' },
  { label: 'Thương hiệu', value: '{{thuong_hieu}}' },
  { label: 'Danh mục', value: '{{danh_muc}}' },
  { label: 'Giá bán', value: '{{gia_ban}}' },
]

export const SEO_ROBOTS_OPTIONS = [
  'index, follow',
  'noindex, follow',
  'index, nofollow',
  'noindex, nofollow',
]

export const SEO_MAX_SNIPPET_OPTIONS = [
  'Mặc định',
  'Không giới hạn (-1)',
  'Tối đa 160 ký tự',
  'Không hiển thị (0)',
]

export const SEO_MAX_IMAGE_PREVIEW_OPTIONS = [
  'Ảnh lớn',
  'Tiêu chuẩn',
  'Không hiển thị',
]

export const SEO_SCHEMA_TYPES = [
  'Product',
  'Article / BlogPosting',
  'Recipe (Công thức)',
  'FAQPage',
  'LocalBusiness',
]

export const SEO_TWITTER_CARD_OPTIONS = [
  'Summary with large image',
  'Summary card',
]

export const SEO_PREVIEW_PLATFORMS = [
  {
    value: 'google',
    label: 'Google',
    icon: 'tabler-brand-google',
    iconColor: 'primary',
    headerText: 'Google Search (SERP)',
  },
  {
    value: 'facebook',
    label: 'Facebook',
    icon: 'tabler-brand-facebook',
    iconColor: 'info',
    headerText: 'Facebook OpenGraph',
  },
  {
    value: 'x',
    label: 'X / Twitter',
    icon: 'tabler-brand-x',
    iconColor: 'secondary',
    headerText: 'X (Twitter Card)',
  },
  {
    value: 'zalo',
    label: 'Zalo',
    icon: 'tabler-message-circle',
    iconColor: 'primary',
    headerText: 'Zalo Link Preview',
  },
  {
    value: 'linkedin',
    label: 'LinkedIn',
    icon: 'tabler-brand-linkedin',
    iconColor: 'info',
    headerText: 'LinkedIn Share Preview',
  },
]

export const SEO_READABILITY_STATIC_SCORE = {
  score: 82,
  label: 'Dễ đọc',
  color: 'success',
  wordCount: 420,
  avgSentenceWords: 14,
  readingMinutes: 2,
}

export const SEO_READABILITY_STATIC_METRICS = [
  {
    key: 'sentence_length',
    label: 'Độ dài câu văn trung bình (14 từ/câu)',
    status: 'good',
    note: 'Câu văn ngắn gọn, dễ đọc lướt trên di động.',
  },
  {
    key: 'paragraph_length',
    label: 'Độ dài đoạn văn (< 120 từ mỗi đoạn)',
    status: 'good',
    note: 'Bố cục đoạn tách rõ ràng, không gây mỏi mắt.',
  },
  {
    key: 'headings',
    label: 'Phân cấp tiêu đề phụ H2 / H3',
    status: 'good',
    note: 'Đã phân bổ hợp lý các nhóm đặc điểm và hướng dẫn dùng.',
  },
  {
    key: 'transition_words',
    label: 'Từ nối chuyển ý (28%)',
    status: 'warning',
    note: 'Khuyên bổ sung thêm từ nối ở đoạn mô tả công dụng để đạt ≥ 30%.',
  },
]

export const SEO_SITEMAP_FREQ_OPTIONS = [
  'Hàng ngày (daily)',
  'Hàng tuần (weekly)',
  'Hàng tháng (monthly)',
  'Không đưa vào Sitemap',
]

/**
 * CHỨC NĂNG: Trả về dữ liệu form SEO mẫu tĩnh ban đầu cho `SeoMetaCard`.
 * INPUT: không.
 * OUTPUT: Object chứa toàn bộ trường dữ liệu mẫu tĩnh của giao diện Tối ưu SEO.
 */
export function createDefaultSeoForm() {
  return {
    baseDomain: 'https://tiemnhame.vn/',
    focusKeyword: 'trà lựu đỏ',
    relatedKeywords: ['trà lựu đỏ thanh mát', 'đồ uống healthy', 'trà trái cây tươi'],
    seoTitle: 'Trà Lựu Đỏ Thanh Mát Giải Nhiệt Mùa Hè | Tiệm Nhà Mơ',
    slug: 'tra-luu-do-thanh-mat',
    metaDescription: 'Thưởng thức trà lựu đỏ thanh mát từ hạt lựu tươi nguyên chất kết hợp trà lài thơm dịu, giúp giải nhiệt tức thì và bổ sung vitamin tự nhiên.',
    canonicalUrl: 'https://tiemnhame.vn/tra-luu-do-thanh-mat',
    robots: 'index, follow',
    maxSnippet: 'Mặc định',
    maxImagePreview: 'Ảnh lớn',
    breadcrumbTitle: 'Trà Lựu Đỏ Thanh Mát',
    schemaType: 'Product',
    schemaEnabled: true,
    ogImageUrl: SEO_SAMPLE_OG_IMAGE_URL,
    twitterCardType: 'Summary with large image',
    ogTitle: 'Trà Lựu Đỏ Thanh Mát — Thức Uống Giải Nhiệt Tự Nhiên',
    ogDescription: 'Vị chua ngọt thanh khiết từ lựu đỏ tươi kết hợp cùng trà xanh ủ lạnh chuẩn vị nhà làm.',
    sitemapFrequency: 'Hàng tuần (weekly)',
    redirectEnabled: false,
    redirectTarget: '',
  }
}
