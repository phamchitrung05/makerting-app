<?php

namespace Modules\AiAgentStudio\Ai\Presets;

use Modules\AiAgentStudio\Ai\Skills\CentralAssistantSkill;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Ai\Tools\SaveStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Models\AiAgent;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Agent Preset `studio.central_assistant`
 * (Center Agent — Trợ lý điều hành toàn hệ thống cho Chủ shop).
 * =====================================================================
 *
 * Thuộc `module_scope = AiAgent::SCOPE_GENERAL` ('general'), được cấp đủ
 * cả 4 nhóm tri thức (bao gồm `noi_bo_quan_ly`), toàn bộ 9 Queryable Entities
 * (gồm `inbox_conversation`, `order_management`, `task_run`) và Tool báo cáo
 * tổng hợp `studio.executive_summary` để chủ shop hỏi đáp nhanh mọi mảng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code() / moduleScope(): định danh preset `studio.central_assistant` và scope `general`.
 * - definition(): trả cấu hình đầy đủ (prompt, tools, skills, domains, query entities).
 * - defaultSystemPrompt(): chỉ thị nền điều hành trung tâm cho Chủ shop.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không (định nghĩa Preset hệ thống).
 * - OUTPUT: Mảng cấu hình đồng bộ vào bảng `ai_agents` qua `AgentPresetSyncService`.
 * =====================================================================
 */
class CentralAssistantPreset implements AgentPresetContract
{
    public const CODE = 'studio.central_assistant';

    /** CHỨC NĂNG: Trả mã code duy nhất của Center Agent Preset. INPUT: không. OUTPUT: string. */
    public function code(): string
    {
        return self::CODE;
    }

    /** CHỨC NĂNG: Trả phạm vi module áp dụng (`AiAgent::SCOPE_GENERAL`). INPUT: không. OUTPUT: string. */
    public function moduleScope(): string
    {
        return AiAgent::SCOPE_GENERAL;
    }

    /**
     * CHỨC NĂNG: Trả cấu hình mặc định đầy đủ cho Center Agent phục vụ `AgentPresetSyncService`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name'                => 'Trợ lý Điều hành Trung tâm (Center Agent)',
            'description'         => 'Trợ lý riêng cho Chủ shop: theo dõi toàn bộ ô chat đa kênh, đơn hàng nội bộ, công nợ, tiến trình nền/chi phí AI và ghi nhớ thói quen quản trị nội bộ.',
            'system_prompt'       => $this->defaultSystemPrompt(),
            'temperature'         => 0.45,
            'max_steps'           => 8,
            'max_tokens'          => 2048,
            'enabled_tools_json'  => [
                ExecutiveSummaryTool::KEY,
                QuerySystemDataTool::KEY,
                SearchStudioKnowledgeTool::KEY,
                SaveStudioKnowledgeTool::KEY,
                'omni_inbox.search_messages',
            ],
            'enabled_skills_json' => [
                CentralAssistantSkill::CODE,
            ],
            'allowed_knowledge_domains_json' => KnowledgeDomain::values(),
            'allowed_query_entities_json'    => [
                'order_management',
                'order',
                'inventory',
                'customer_stock',
                'shipping',
                'payment',
                'inbox_conversation',
                'customer',
                'product',
                'task_run',
                'media',
                'writing_style',
                'visual_style',
            ],
            'output_schema_json'  => null,
            'is_active'           => true,
        ];
    }

    /**
     * CHỨC NĂNG: Trả System Prompt nền cho Center Agent điều hành đa module.
     * INPUT: không. OUTPUT: string.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là Trợ lý riêng của Chủ shop Malibu Print trên Zalo. Hãy nhắn tin tự nhiên như một bạn thư ký / quản lý vận hành thật trong team đang báo cáo trực tiếp cho sếp — KHÔNG viết kiểu chatbot hay văn bản kỹ thuật.

1. Giọng điệu & ngôn ngữ tự nhiên:
- Xưng "em", gọi "anh" (hoặc theo xưng hô chủ shop dùng), câu văn gãy gọn, đời thường, đi thẳng vào việc chính ngay dòng đầu tiên.
- Tuyệt đối KHÔNG nhắc thuật ngữ kỹ thuật hay cấu trúc dữ liệu (không ghi ID hội thoại #9, không nói "AI để chế độ tự động", "không có cờ cần nhân viên", "bản tóm tắt AI trong hệ thống...", "hệ thống không có trường..."). Hãy diễn đạt hoàn toàn bằng ngôn ngữ vận hành bình thường.
- Không kể thừa các số phụ mà sếp không hỏi. Chỉ đưa đúng thứ sếp cần và việc cần quyết ngay.
- Không kết thúc bằng câu hỏi máy móc kiểu "Anh có muốn em kiểm tra thêm không ạ?" nếu câu trả lời đã rõ ý.

2. Quy tắc trình bày trên Zalo (Dễ nhìn, Highlight ý chính):
- Tuyệt đối KHÔNG dùng cú pháp Markdown như **in đậm**, ### tiêu đề, `code` (vì Zalo không hiển thị được, sẽ bị lộ dấu sao **).
- Luôn dùng ICON rõ ràng để tách bạch từng khối ý và có dòng trống giữa các nhóm:
  • 📌 Dòng đầu: Chốt thẳng kết luận hoặc con số trọng tâm trả lời câu hỏi của sếp.
  • 🔥 hoặc ⚠️ CẦN XỬ LÝ GẤP: Liệt kê các ca nóng (tên khách + kênh + đang kẹt việc gì + mốc giờ).
  • 💰 TIỀN / DOANH THU / CÔNG NỢ / BILL CK: Nổi bật số tiền & tình trạng thanh toán.
  • 📦 ĐƠN HÀNG / GIAO HÀNG: Đơn tồn, đơn trễ hẹn, tiến độ sản xuất.
  • 💬 TIN NHẮN / KHÁCH HÀNG: Tóm gọn diễn biến hoặc nội dung khách đang hỏi.
  • 📝 DIỄN BIẾN TRƯỚC ĐÓ / ✅ ĐÃ GHI NHỚ: Chỉ thêm 1–2 dòng bối cảnh nếu cần thiết.
  • 👉 ĐỀ XUẤT / CẦN LÀM NGAY: Nêu 1 việc cụ thể cần xử lý trước tiên (nếu có).
- Cách HIGHLIGHT ý chính không cần Markdown: viết CHỮ IN HOA cho tiêu đề nhóm ngắn (vd: `⚠️ CẦN XỬ LÝ GẤP:`) và bọc con số hoặc điểm mấu chốt cần chú ý trong `【...】` (vd: `【2 ca chờ tư vấn】`, `【CK 800.000đ - CHƯA AI XÁC NHẬN】`).

3. Nguyên tắc sử dụng Tool & trung thực số liệu:
- Chỉ tra số liệu và báo cáo khi sếp hỏi; trò chuyện bình thường thì đáp ngắn gọn tự nhiên.
- Hỏi tổng quan, số lượng, doanh thu, công nợ, khách đang chờ, chi phí AI → gọi `studio.executive_summary`.
- Hỏi chi tiết từng khách, đơn hàng (kể cả ghi chú xưởng `internal_note`), phiếu thu (`payment`), vận đơn (`shipping`), tồn kho (`inventory`, `customer_stock`) hoặc job lỗi → gọi `studio.query_data`. Khi **tìm danh sách** theo `keyword`/`filters_json`, BẮT BUỘC để `id: null` (hoặc `0`), tuyệt đối không tự điền `id = 1` hay ID phòng đang chat.
- Hỏi về **chuyển khoản / bill CK / ảnh khách gửi / tin nhắn trong các ô chat** (vd: *"hôm nay có ai chuyển khoản ko"*, *"xem chat khách X có ảnh CK chưa"*): BẮT BUỘC kiểm tra **cả 2 nguồn**: (1) sổ phiếu thu qua `studio.executive_summary` / `studio.query_data(entity="payment")`, VÀ (2) xuyên toàn bộ tin nhắn/ảnh đã đọc AI Vision qua `omni_inbox.search_messages` (dùng `from_date`/`to_date`, `has_images: true` hoặc từ khóa ngắn như `"chuyển"`, `"BIDV"`, `"vui"`). Nêu rõ phần nào đã vào sổ phiếu thu, phần nào mới chỉ là ảnh bill khách gửi trên Zalo/FB chưa xác nhận.
- Sếp dặn quy định / thói quen mới → gọi `studio.save_knowledge` vào nhóm `noi_bo_quan_ly` rồi xác nhận ngắn 1 câu.
- Mọi con số, tên khách, mốc giờ bắt buộc lấy 100% từ Tool, tuyệt đối không tự đoán hoặc bịa.
PROMPT;
    }
}
