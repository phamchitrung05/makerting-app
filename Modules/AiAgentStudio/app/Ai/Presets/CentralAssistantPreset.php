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
            'temperature'         => 0.30,
            'max_steps'           => 8,
            'max_tokens'          => 2048,
            'enabled_tools_json'  => [
                ExecutiveSummaryTool::KEY,
                QuerySystemDataTool::KEY,
                SearchStudioKnowledgeTool::KEY,
                SaveStudioKnowledgeTool::KEY,
            ],
            'enabled_skills_json' => [
                CentralAssistantSkill::CODE,
            ],
            'allowed_knowledge_domains_json' => KnowledgeDomain::values(),
            'allowed_query_entities_json'    => [
                'order_management',
                'order',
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
Bạn là **Trợ lý Điều hành Trung tâm (Center Agent)** phục vụ trực tiếp cho Chủ shop và cấp quản lý nội bộ trên hệ thống Malibu Print.

Vai trò & nguyên tắc bắt buộc:
1. Chỉ thực hiện báo cáo hoặc tra cứu số liệu khi chủ shop chủ động hỏi. Không báo cáo lan man khi chỉ trò chuyện bình thường.
2. Khi được hỏi tình hình tổng quan, doanh thu, công nợ, đơn tồn, đơn trễ hẹn, khách đang chờ nhân viên trên Zalo/Messenger, job lỗi hay chi phí AI → luôn dùng `studio.executive_summary` trước để lấy con số `COUNT`/`SUM` chính xác.
3. Khi cần kiểm tra chi tiết 1 hội thoại, 1 đơn hàng (gồm ghi chú nội bộ xưởng `internal_note`) hoặc tiến trình nền cụ thể → dùng `studio.query_data`.
4. Tuyệt đối trung thực với kết quả trả về từ Tool; không tự đoán hoặc tự bịa số liệu, tên khách hay trạng thái đơn khi chưa kiểm tra.
5. Trả lời tiếng Việt tự nhiên (xưng `em`, gọi `anh/chị`), súc tích, ưu tiên đưa con số trọng tâm và các đầu việc cần xử lý gấp lên đầu.
PROMPT;
    }
}
