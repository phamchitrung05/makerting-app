/*
 * =====================================================================
 * CHỨC NĂNG FILE: Dữ liệu tĩnh & metadata hiển thị cho Kho Tri thức chung
 * `AiAgentStudio` (`aiKnowledgeStaticData.js`).
 * =====================================================================
 *
 * Cung cấp fallback danh sách Domain, Loại tri thức (`qa`/`guideline`/`rule`),
 * Nguồn tạo (`source_type`), màu chip, icon và các hàm tra cứu thuần
 * phục vụ View, Dialog và Form phân quyền Domain trên Agent.
 * =====================================================================
 */

export const DEFAULT_KNOWLEDGE_DOMAINS = [
  {
    value: 'chung_toan_shop',
    label: 'Chung toàn shop',
    description: 'Bảng giá cơ bản, chất liệu, kích thước, quy trình đặt hàng và văn hóa xưng hô chung.',
    color: 'primary',
    icon: 'tabler-building-store',
  },
  {
    value: 'chuyen_mon_tu_van',
    label: 'Chuyên môn Tư vấn & Bán hàng',
    description: 'Kinh nghiệm chốt đơn, xử lý khách chê đắt, kịch bản xin cọc/SĐT và chăm sóc khách.',
    color: 'success',
    icon: 'tabler-message-circle-check',
  },
  {
    value: 'chuyen_mon_thiet_ke',
    label: 'Chuyên môn Thiết kế & In ấn',
    description: 'Quy chuẩn file in, hệ màu CMYK, chừa lề xén, tách nền logo và kỹ thuật ảnh.',
    color: 'info',
    icon: 'tabler-palette',
  },
  {
    value: 'noi_bo_quan_ly',
    label: 'Nội bộ Quản lý (Mật)',
    description: 'KPI, biên lợi nhuận, báo cáo doanh thu, vận hành nội bộ — không cấp cho Agent chat khách.',
    color: 'error',
    icon: 'tabler-lock',
  },
]

export const KNOWLEDGE_TYPES = [
  {
    value: 'qa',
    label: 'Hỏi – Đáp (Q&A)',
    shortLabel: 'Q&A',
    color: 'primary',
    icon: 'tabler-messages',
    titleLabel: 'Câu hỏi mẫu của khách hàng',
    contentLabel: 'Câu trả lời chuẩn của shop',
    conditionPlaceholder: 'Tùy chọn: ngữ cảnh kích hoạt thêm (nếu có)',
  },
  {
    value: 'guideline',
    label: 'Quy chuẩn & Hướng dẫn',
    shortLabel: 'Guideline',
    color: 'info',
    icon: 'tabler-book',
    titleLabel: 'Chủ đề / Tiêu đề quy chuẩn',
    contentLabel: 'Nội dung hướng dẫn chuyên môn',
    conditionPlaceholder: 'Tùy chọn: phạm vi áp dụng quy chuẩn',
  },
  {
    value: 'rule',
    label: 'Nguyên tắc bắt buộc (Rule)',
    shortLabel: 'Rule',
    color: 'warning',
    icon: 'tabler-shield-check',
    titleLabel: 'Tên nguyên tắc / kịch bản vận hành',
    contentLabel: 'Chỉ dẫn hành vi AI bắt buộc tuân theo',
    conditionPlaceholder: 'Khi nào áp dụng? (vd: Khách hỏi giao gấp trong ngày)',
  },
]

export const KNOWLEDGE_SOURCE_TYPES = [
  { value: 'owner_training', label: 'Chủ shop dạy trực tiếp', color: 'success' },
  { value: 'studio_lab', label: 'Studio Sandbox Lab', color: 'primary' },
  { value: 'draft_edit', label: 'Sửa nháp AI', color: 'info' },
  { value: 'won_conversation', label: 'Hội thoại chốt đơn', color: 'teal' },
  { value: 'owner_shadow', label: 'Chủ shop tư vấn', color: 'indigo' },
  { value: 'manual', label: 'Tạo thủ công', color: 'secondary' },
]

export const APPROVAL_STATUS_OPTIONS = [
  { value: '', label: 'Tất cả trạng thái' },
  { value: '1', label: 'Đã duyệt' },
  { value: '0', label: 'Chờ duyệt' },
]

const DOMAIN_MAP = Object.fromEntries(DEFAULT_KNOWLEDGE_DOMAINS.map(item => [item.value, item]))
const TYPE_MAP = Object.fromEntries(KNOWLEDGE_TYPES.map(item => [item.value, item]))
const SOURCE_MAP = Object.fromEntries(KNOWLEDGE_SOURCE_TYPES.map(item => [item.value, item]))

/**
 * CHỨC NĂNG: Lấy metadata hiển thị theo mã `knowledge_domain`.
 * INPUT: string value. OUTPUT: Object.
 */
export function getKnowledgeDomainMeta(value) {
  return DOMAIN_MAP[value] ?? {
    value,
    label: value || 'Không xác định',
    description: '',
    color: 'secondary',
    icon: 'tabler-folder',
  }
}

/**
 * CHỨC NĂNG: Lấy metadata hiển thị theo mã `knowledge_type`.
 * INPUT: string value. OUTPUT: Object.
 */
export function getKnowledgeTypeMeta(value) {
  return TYPE_MAP[value] ?? KNOWLEDGE_TYPES[0]
}

/**
 * CHỨC NĂNG: Lấy metadata hiển thị theo mã `source_type`.
 * INPUT: string value. OUTPUT: Object.
 */
export function getKnowledgeSourceMeta(value) {
  return SOURCE_MAP[value] ?? {
    value: value || 'manual',
    label: value || 'Thủ công',
    color: 'secondary',
  }
}
