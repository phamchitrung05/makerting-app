/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập trung hằng số và dữ liệu tĩnh dùng chung cho
 * module WritingStyle (DetailDialog, Editor, ResultCard, List).
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt dữ liệu tĩnh read-only trong `data/` thay vì khai báo rải rác
 *   trong các file `.vue`.
 *
 * CÁC HẰNG SỐ EXPORT TRONG FILE:
 * - WRITING_EMBLEM_BY_TYPE         : Biểu tượng & màu đại diện theo loại nội dung.
 * - WRITING_LAB_LENGTH_OPTIONS     : Các mức độ dài cho Phòng thử DNA.
 * - WRITING_LAB_TOPIC_PRESETS      : Chủ đề gợi ý thử nhanh cho Phòng thử DNA.
 * - WRITING_FALLBACK_CONTENT_TYPES : Danh sách loại nội dung dự phòng khi API options chưa tải.
 * - WRITING_FALLBACK_DNA_SECTIONS  : Tiêu đề 7 trục DNA dự phòng khi blueprint chưa tải.
 * - WRITING_LANGUAGE_OPTIONS       : Tùy chọn ngôn ngữ hồ sơ văn phong.
 * - WRITING_STATIC_PROMPT_PREVIEW  : Mẫu System Prompt xem trước trước khi chạy Agent.
 * - WRITING_ANALYZE_POLL_INTERVAL_MS / MAX_ATTEMPTS: Cấu hình polling phân tích DNA.
 * - WRITING_RESULT_DEFAULT_TABS / EMPTY_TAB_HINTS : Tab mặc định & gợi ý rỗng cho ResultCard.
 * - WRITING_LIST_SORT_OPTIONS      : Tùy chọn sắp xếp cho trang danh sách.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: các hằng số tĩnh phục vụ UI.
 * =====================================================================
 */

/* eslint-disable camelcase */
export const WRITING_EMBLEM_BY_TYPE = {
  article: { icon: 'tabler-feather', color: 'primary' },
  social_post: { icon: 'tabler-ballpen', color: 'info' },
  video_script: { icon: 'tabler-writing', color: 'warning' },
  sales_consultation: { icon: 'tabler-message-chatbot', color: 'success' },
  agent: { icon: 'tabler-robot', color: 'primary' },
}

export const WRITING_LAB_LENGTH_OPTIONS = [
  { title: 'Ngắn gọn (~80–150 từ)', value: 'short' },
  { title: 'Trung bình (~120–260 từ)', value: 'medium' },
  { title: 'Chuyên sâu (~350–650 từ)', value: 'long' },
]

export const WRITING_LAB_TOPIC_PRESETS = [
  'Giới thiệu sản phẩm mới ra mắt cuối tuần với trải nghiệm thực tế',
  'Chia sẻ 3 kinh nghiệm giúp khách hàng tránh sai lầm thường gặp',
  'Kể một câu chuyện hậu trường ngắn trong ngày làm việc và bài học rút ra',
]

export const WRITING_FALLBACK_CONTENT_TYPES = [
  { title: 'Bài viết', value: 'article' },
  { title: 'Status mạng xã hội', value: 'social_post' },
  { title: 'Kịch bản video', value: 'video_script' },
  { title: 'Văn phong tư vấn bán hàng', value: 'sales_consultation' },
  { title: 'Văn phong AI Agent / Trợ lý', value: 'agent' },
]

export const WRITING_FALLBACK_DNA_SECTIONS = {
  persona_stance: { label: '1. Vai vế & Quan hệ độc giả' },
  tone_emotion: { label: '2. Phổ Giọng điệu & Cảm xúc' },
  syntax_cadence: { label: '3. Nhịp điệu & Cú pháp' },
  lexicon_mechanics: { label: '4. Hệ Từ vựng, Dấu ấn & Dấu câu' },
  rhetoric_reasoning: { label: '5. Tư duy Lập luận & Dẫn chứng' },
  discourse_structure: { label: '6. Kiến trúc Văn bản & Trình bày' },
  guardrails_anchors: { label: '7. Ranh giới, Chống rò rỉ & Neo giọng' },
}

export const WRITING_LANGUAGE_OPTIONS = [
  { title: 'Tiếng Việt (vi)', value: 'vi' },
  { title: 'Tiếng Anh (en)', value: 'en' },
]

export const WRITING_ANALYZE_POLL_INTERVAL_MS = 2000

export const WRITING_ANALYZE_POLL_MAX_ATTEMPTS = 90

export const WRITING_STATIC_PROMPT_PREVIEW = [
  'ROLE: Bạn là "Huệ thôi mà" (Personal Brand) — người chia sẻ câu chuyện đời thường, công việc xưởng in, quán ăn và cuộc sống vợ chồng.',
  'SPIRIT: "7 phần phấn đấu – 3 phần tận hưởng".',
  'TONE: Thân thiện (95%), Gần gũi (94%), Hài hước duyên dáng (92%), Tích cực & Cảm xúc (88%).',
  'STYLE: Câu ngắn gọn (~14.8 từ/câu), tự nhiên như đang trò chuyện, kết câu bằng cụm từ đặc trưng "thôi mà!".',
].join('\n')

export const WRITING_RESULT_DEFAULT_TABS = [
  { value: 'overview', label: 'Tổng quan', icon: 'tabler-sparkles' },
  { value: 'persona_stance', label: 'Vai vế', icon: 'tabler-user-check' },
  { value: 'tone_emotion', label: 'Giọng & Cảm xúc', icon: 'tabler-adjustments-horizontal' },
  { value: 'syntax_cadence', label: 'Nhịp & Cú pháp', icon: 'tabler-wave-saw-tool' },
  { value: 'lexicon_mechanics', label: 'Từ vựng & Dấu câu', icon: 'tabler-typography' },
  { value: 'rhetoric_reasoning', label: 'Lập luận', icon: 'tabler-brain' },
  { value: 'discourse_structure', label: 'Kiến trúc bài', icon: 'tabler-layout-list' },
  { value: 'guardrails_anchors', label: 'Ranh giới & Neo giọng', icon: 'tabler-shield-check' },
  { value: 'evidence', label: 'Bằng chứng & Kênh', icon: 'tabler-quote' },
]

export const WRITING_RESULT_EMPTY_TAB_HINTS = {
  overview: 'Nạp 1–5 bài viết mẫu bên trái và bấm Chạy Agent để AI giải mã chân dung, biểu đồ Radar và chỉ số định lượng.',
  persona_stance: 'AI sẽ phân tích vai vế giao tiếp, cách tự xưng, cách gọi độc giả và khoảng cách giao tiếp.',
  tone_emotion: 'AI sẽ chấm 5 thang lưỡng cực giọng điệu (-2..+2), năng lượng cảm xúc và điểm chạm đồng cảm.',
  syntax_cadence: 'AI sẽ giải mã nhịp câu, thói quen cú pháp tiếng Việt và nhịp ngắt đoạn đặc trưng.',
  lexicon_mechanics: 'AI sẽ trích xuất hư từ, cụm cửa miệng, từ chuyển ý và thói quen dùng dấu câu.',
  rhetoric_reasoning: 'AI sẽ phân tích mạch tư duy lập luận, cách dẫn chứng và xử lý phản biện.',
  discourse_structure: 'AI sẽ nhận diện mô thức Mở bài (Hook), Kết bài/CTA và công thức dẫn nhịp toàn bài.',
  article_architecture: 'AI sẽ giải mã cấu trúc Sapo mở bài, hệ đề mục H2/H3, độ sâu phân tích và cách kết bài viết dài.',
  social_engagement: 'AI sẽ giải mã Hook 3 dòng đầu, nhịp ngắt dòng mobile, thói quen hashtag và CTA kéo tương tác.',
  video_production_flow: 'AI sẽ giải mã Hook giữ chân 3 giây đầu, nhịp văn nói, chỉ dẫn B-roll/text và CTA cuối video.',
  sales_consultation_flow: 'AI sẽ giải mã cách mở lời chào, hỏi khai thác nhu cầu, trình bày giá trị sản phẩm và chốt bước tiếp theo.',
  objection_and_trust: 'AI sẽ phân tích cách xử lý từ chối (giá/chần chừ), bảo chứng niềm tin và nguyên tắc tư vấn viên.',
  agent_communication_flow: 'AI sẽ giải mã cách Agent mở lời đi thẳng trọng tâm, tách khối bằng icon/highlight, hỏi làm rõ khi thiếu thông tin và cách kết thúc.',
  agent_channel_guardrails: 'AI sẽ phân tích quy chuẩn hiển thị trên box chat (chống lộ Markdown thô), bộ icon đầu mục và cách báo thiếu dữ liệu tự nhiên.',
  guardrails_anchors: 'AI sẽ đúc kết quy tắc giữ giọng, điều cần tránh, dữ kiện riêng cần cách ly và câu neo giọng.',
  evidence: 'AI sẽ tổng hợp kịch bản chuyển thể theo từng kênh và danh sách trích dẫn nguyên văn đã kiểm chứng.',
}

export const WRITING_LIST_SORT_OPTIONS = [
  { title: 'Mặc định & Mới nhất', value: 'newest' },
  { title: 'Độ tin cậy cao nhất', value: 'confidence' },
  { title: 'Tên A–Z', value: 'name' },
]
