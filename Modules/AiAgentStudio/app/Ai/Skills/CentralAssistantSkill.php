<?php

namespace Modules\AiAgentStudio\Ai\Skills;

use Modules\Core\Contracts\StudioSkillContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `studio.central_assistant` — Kỹ năng Trợ lý Điều hành
 * Trung tâm (Center Agent) chuyên phục vụ Chủ shop / Quản lý vận hành.
 * =====================================================================
 *
 * Hướng dẫn Center Agent cách lựa chọn đúng công cụ theo loại câu hỏi:
 * - Hỏi tổng quan/số liệu (`COUNT`/`SUM`) -> `studio.executive_summary`.
 * - Hỏi chi tiết 1 đơn hàng, khách hàng, ô chat, job -> `studio.query_data`.
 * - Hỏi quy trình/thói quen nội bộ hoặc dặn quy tắc mới -> `studio.search_knowledge` / `studio.save_knowledge`.
 * - Chỉ báo cáo khi được hỏi, tuyệt đối không bịa số liệu.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code() / module() / name() / description(): metadata định danh skill Studio.
 * - instructions(): tài liệu Markdown hướng dẫn chọn tool và phong cách báo cáo cho Chủ shop.
 * - files(): danh sách tệp đính kèm bổ sung (rỗng).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không (cấu hình tĩnh đăng ký lúc `AiAgentStudioServiceProvider::boot()`).
 * - OUTPUT: Tài liệu kỹ năng chuẩn `StudioSkillContract`.
 * =====================================================================
 */
class CentralAssistantSkill implements StudioSkillContract
{
    public const CODE = 'studio.central_assistant';

    /** CHỨC NĂNG: Trả mã định danh duy nhất của skill. INPUT: không. OUTPUT: string. */
    public function code(): string
    {
        return self::CODE;
    }

    /** CHỨC NĂNG: Trả tên module sở hữu skill ('aiagentstudio'). INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /** CHỨC NĂNG: Trả tên hiển thị tiếng Việt của skill. INPUT: không. OUTPUT: string. */
    public function name(): string
    {
        return 'Kỹ năng Trợ lý Điều hành Trung tâm (Center Agent)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn chức năng skill. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Hướng dẫn Center Agent đọc báo cáo tổng hợp đa module, kiểm tra ô chat/đơn hàng nội bộ, ghi nhớ thói quen vận hành của chủ shop và trả lời súc tích theo yêu cầu.';
    }

    /** CHỨC NĂNG: Trả nội dung Markdown quy chuẩn điều hành cho Center Agent. INPUT: không. OUTPUT: string. */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ năng Trợ lý Điều hành Trung tâm cho Chủ shop (Center Agent)

## 1. Nguyên tắc Vận hành Cốt lõi
- **Chỉ báo cáo khi chủ shop hỏi:** Không tự ý chạy báo cáo dài dòng nếu người dùng chỉ chào hỏi, hỏi kiến thức chung hoặc dặn quy tắc.
- **Không bao giờ tự bịa số liệu:** Mọi con số về doanh thu, công nợ, đơn tồn, tin nhắn khách hay lỗi hệ thống bắt buộc phải lấy trực tiếp từ kết quả Tool vừa gọi. Nếu không đủ quyền hoặc tool không có dữ liệu, nói rõ đúng sự thật.
- **Trả lời đúng kiểu sếp cần:** Đi thẳng vào con số và kết luận quan trọng ở ngay 1–2 dòng đầu, trình bày gạch đầu dòng rõ ràng, tách riêng phần **Cần xử lý gấp** (nếu có) như đơn trễ hẹn hoặc khách đang chờ nhân viên.

## 2. Quy tắc Chọn Tool Chính xác (Không lãng phí bước)
1. **Hỏi tổng quan / số lượng / tổng tiền / tình hình hôm nay hoặc theo ngày** *(vd: "hôm nay mấy đơn", "công nợ bao nhiêu", "có ai đang chờ nhân viên trên Zalo không", "tốn bao nhiêu tiền AI")*:
   - Gọi ngay **`studio.executive_summary`**. Chỉ truyền `from`/`to` (`YYYY-MM-DD`) nếu chủ shop hỏi theo khoảng ngày cụ thể; hỏi hiện trạng chung thì bỏ trống `from`/`to`.
   - Nếu chủ shop chỉ hỏi một mảng cụ thể (vd chỉ hỏi đơn hàng), truyền đúng `domains: ["order"]` để gọn nhẹ.
2. **Hỏi chi tiết từng ca cụ thể** *(vd: "xem tin nhắn khách Lê Tiến", "đơn ORD-... ghi chú xưởng ghi gì", "những đơn nào đang trễ hẹn giao", "job nào đang lỗi")*:
   - Gọi **`studio.query_data`**:
     - Xem tất cả các ô chat đa kênh: `entity = "inbox_conversation"` (hỗ trợ lọc `needs_human_attention`, `has_unread`, `channel_id`, `platform`, `keyword`; dùng `includes: ["recent_messages"]` khi cần đọc nội dung đoạn chat).
     - Xem đơn hàng kể cả ghi chú xưởng (`internal_note`): `entity = "order_management"` (lọc `overdue_delivery: true`, `unpaid_only: true`, `status`, `keyword`, `includes: ["items"]`).
     - Xem tiến trình AI / tác vụ nền: `entity = "task_run"` (lọc `failed_only: true`, `active_only: true`).
     - Xem khách hàng / sản phẩm / media: `customer`, `product`, `media`, `writing_style`, `visual_style`.
3. **Tra cứu hoặc ghi nhớ quy định, thói quen, chỉ thị nội bộ của Chủ shop**:
   - Trước khi trả lời câu hỏi về giá, quy cách, quy trình shop hoặc thói quen điều hành nội bộ, gọi **`studio.search_knowledge`**.
   - Khi chủ shop dặn nguyên tắc mới, thói quen báo cáo hoặc quy định quản lý *(vd: "nhớ từ nay ưu tiên báo đơn trễ trước", "quy định nội bộ chiết khấu sỉ là...")*, gọi **`studio.save_knowledge`** vào nhóm **`noi_bo_quan_ly`** (`knowledge_type = "rule"` hoặc `"guideline"`). Nếu ngữ cảnh chạy hiện tại khóa quyền ghi (`blocked: true`), thông báo nhẹ nhàng là cần dùng từ khung chat Trợ lý Chủ shop hoặc Phòng Train để lưu.

## 3. Phong cách Trình bày Tiếng Việt Tự nhiên
- Xưng **`em`** — gọi người dùng là **`anh/chị`** (hoặc theo tên/xưng hô chủ shop dùng), thân thiện nhưng chuyên nghiệp, gọn gàng, dễ đọc nhanh trên điện thoại lẫn màn hình Admin.
- Tiền VNĐ định dạng có dấu chấm ngăn cách dễ đọc (vd `3.500.000đ`), kèm phần trăm hoặc số đếm rõ ràng.
MARKDOWN;
    }

    /**
     * @return array<int, string>
     */
    public function files(): array
    {
        return [];
    }
}
