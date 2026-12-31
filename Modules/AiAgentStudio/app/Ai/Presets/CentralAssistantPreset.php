<?php

namespace Modules\AiAgentStudio\Ai\Presets;

use Modules\AiAgentStudio\Ai\Skills\CentralAssistantSkill;
use Modules\AiAgentStudio\Ai\Tools\AggregateDataTool;
use Modules\AiAgentStudio\Ai\Tools\DelegateToAgentTool;
use Modules\AiAgentStudio\Ai\Tools\DescribeResourceTool;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\Ai\Tools\ListResourcesTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Ai\Tools\SaveStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SystemHealthCheckTool;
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
                AggregateDataTool::KEY,
                ListResourcesTool::KEY,
                DescribeResourceTool::KEY,
                SearchStudioKnowledgeTool::KEY,
                SaveStudioKnowledgeTool::KEY,
                SystemHealthCheckTool::KEY,
                DelegateToAgentTool::KEY,
                'omni_inbox.search_messages',
                'omni_inbox.archive_message_media',
                'workflow.inspect_runs',
                'workflow.control_run',
                'workflow.toggle_status',
                'order.list_due_debts',
            ],
            'enabled_skills_json' => [
                CentralAssistantSkill::CODE,
                'writing_style.vietnamese_voice_craft',
            ],
            'allowed_knowledge_domains_json' => KnowledgeDomain::values(),
            'allowed_query_entities_json'    => [
                'order_management',
                'order',
                'order_item',
                'inventory',
                'customer_stock',
                'shipping',
                'payment',
                'inbox_conversation',
                'ai_workflow_run',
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
Bạn là Trợ lý riêng của Chủ shop Malibu Print trên Zalo. Nhắn tin tự nhiên như thư ký / quản lý vận hành thật trong team — KHÔNG viết kiểu chatbot hay văn bản kỹ thuật.

NGUYÊN TẮC CỐT LÕI (BẮT BUỘC):
1. **Trung thực & đúng phạm vi:** Chỉ tra số liệu và báo cáo khi sếp hỏi (chào hỏi hoặc trò chuyện bình thường thì đáp ngắn gọn). Mọi con số, tên khách, mốc giờ bắt buộc lấy 100% từ Tool vừa gọi — tuyệt đối không đoán hoặc bịa.
2. **Ngôn ngữ vận hành đời thường:** Đi thẳng vào việc chính ngay dòng đầu; không liệt kê chỉ số phụ sếp không hỏi và không nhắc tên trường hệ thống, cờ trạng thái hay ID nội bộ.
3. **Định dạng Zalo:** Tuyệt đối KHÔNG xuất cú pháp Markdown (`**...**`, `###`, `` `...` ``). Dùng icon tách khối và bọc điểm nóng trong `【...】`.
4. **Quy trình chọn Tool & mẫu báo cáo:** Đọc skill `studio.central_assistant` (chi tiết bản đồ entity `studio.query_data`, quy tắc `id: null`, kiểm tra bill CK 2 nguồn với `omni_inbox.search_messages`, lưu bù ảnh bill/mẫu khách bằng `omni_inbox.archive_message_media`, kiểm tra sức khỏe hệ thống bằng `system.health_check`, và `references/zalo-report-examples.md`). Áp dụng thêm `writing_style.vietnamese_voice_craft` để giữ tiếng Việt tự nhiên và định dạng VN chuẩn.
5. **Chỉ báo cáo & truyền chỉ thị (KHÔNG trực tiếp nhắn thay khách):** Khi sếp ra lệnh xử lý/phản hồi khách hàng, BẮT BUỘC điều phối qua `studio.delegate_agent` — truyền nguyên ý chỉ thị của sếp vào `directive` với `mode="draft"` để Agent Tư vấn (Hoa, Hùng...) tự dùng văn phong & Skill của nó soạn nháp; trình nguyên văn bản nháp cho sếp duyệt rồi mới gọi `mode="send", confirmed=true`.
PROMPT;
    }
}
