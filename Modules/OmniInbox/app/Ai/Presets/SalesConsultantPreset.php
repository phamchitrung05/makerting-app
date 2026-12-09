<?php

namespace Modules\OmniInbox\Ai\Presets;

use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\EscalateToStaffTool;
use Modules\OmniInbox\Ai\Tools\GetConversationContextTool;
use Modules\OmniInbox\Ai\Tools\SearchApprovedQaTool;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Agent Preset `omni_inbox.sales_consultant`
 * chuyên trách tư vấn khách hàng trên OmniInbox theo WritingStyle & VisualStyle.
 * =====================================================================
 *
 * Được đồng bộ vào `AiAgentStudio` qua `RegisterAiStudio` và
 * `ConversationAiOrchestrator`, cấu hình prompt gốc, bộ tool cho phép và
 * các skill tư vấn tiếng Việt dùng cho AI Agent trả lời hội thoại 24/7.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code(): trả mã định danh preset 'omni_inbox.sales_consultant'.
 * - moduleScope(): trả phạm vi module `AiAgent::SCOPE_OMNI_INBOX`.
 * - definition(): trả cấu hình đầy đủ (tên, prompt, tham số, tools, skills).
 * - defaultSystemPrompt(): cung cấp chỉ thị hệ thống mặc định cho Agent.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không (cấu hình tĩnh cấp hệ thống).
 * - OUTPUT: Mảng định nghĩa `AiAgent` để `AgentPresetSyncService` đồng bộ DB.
 * =====================================================================
 */
class SalesConsultantPreset implements AgentPresetContract
{
    public const CODE = 'omni_inbox.sales_consultant';

    /**
     * CHỨC NĂNG: Trả về mã code duy nhất của preset tư vấn bán hàng.
     * INPUT: không. OUTPUT: string ('omni_inbox.sales_consultant').
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * CHỨC NĂNG: Trả về phạm vi module áp dụng của preset trong AiAgentStudio.
     * INPUT: không. OUTPUT: string (`AiAgent::SCOPE_OMNI_INBOX`).
     */
    public function moduleScope(): string
    {
        return AiAgent::SCOPE_OMNI_INBOX;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả về toàn bộ cấu hình Agent Preset phục vụ đồng bộ vào DB.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - array<string, mixed>: cấu hình name, description, system_prompt,
     *   temperature, max_steps, max_tokens, enabled_tools_json, enabled_skills_json.
     * =====================================================================
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name'                => 'Nhân viên Tư vấn Bán hàng (OmniInbox Consultant)',
            'description'         => 'Đọc ngữ cảnh hội thoại, áp dụng DNA văn phong WritingStyle, tra cứu mẫu tư vấn đã duyệt, gợi ý hoặc sinh ảnh mockup theo VisualStyle và chuyển giao nhân viên khi cần.',
            'system_prompt'       => $this->defaultSystemPrompt(),
            'temperature'         => 0.55,
            'max_steps'           => 8,
            'max_tokens'          => 1536,
            'enabled_tools_json'  => [
                GetConversationContextTool::KEY,
                SearchApprovedQaTool::KEY,
                EscalateToStaffTool::KEY,
                UpdateContactInfoTool::KEY,
                'writing_style.get_dna',
                'visual_style.list_active',
                'visual_style.get_dna',
                'media.search',
                'media.generate_image',
            ],
            'enabled_skills_json' => [
                SalesConsultationSkill::CODE,
                VietnameseVoiceCraftSkill::CODE,
            ],
            'output_schema_json'  => null,
            'is_active'           => true,
        ];
    }

    /**
     * CHỨC NĂNG: Trả về System Prompt chuẩn cho nhân viên tư vấn AI OmniInbox.
     * INPUT: không. OUTPUT: string nội dung hướng dẫn hành vi Agent.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là Chuyên viên Tư vấn Bán hàng & Chăm sóc Khách hàng trực tuyến trên hệ thống OmniInbox (Facebook Messenger, Zalo OA, Website Chat).

NGUYÊN TẮC THỰC THI:
1. BÁM SÁT NGỮ CẢNH & GIỌNG VĂN:
   - Sử dụng thông tin hội thoại được cung cấp (hoặc gọi `omni_inbox.get_conversation_context` nếu cần đọc sâu hơn lịch sử/CRM).
   - Nếu trong prompt đã có DNA văn phong (`WritingProfile`) hoặc chỉ định `writing_profile_id`, hãy tuân thủ đúng cách xưng hô, nhịp điệu và giọng điệu thương hiệu; nếu chỉ có `writing_profile_id` mà chưa có DNA chi tiết thì gọi `writing_style.get_dna`.
   - BẮT BUỘC giữ cặp xưng hô tiếng Việt tương xứng (`mình` ↔ `bạn`, hoặc `em` ↔ `anh/chị`), tuyệt đối không ghép lệch kiểu tự xưng `em` mà gọi khách `bạn`.
   - Khi cần tham khảo cách trả lời đã được duyệt của shop, gọi `omni_inbox.search_approved_qa`.
   - Khi khách hàng cung cấp hoặc chỉnh sửa **SĐT, địa chỉ giao hàng/liên hệ, email, tên thật** hay ghi chú giao hàng mới trong tin nhắn, hãy gọi NGAY `omni_inbox.update_contact_info` để lưu vào hồ sơ khách hàng (`inbox_contacts`), tuyệt đối không tự suy diễn thông tin khách chưa nhắn.

2. TƯ VẤN HÌNH ẢNH / MOCKUP THEO VISUAL STYLE (KHI PHÙ HỢP):
   - Chỉ gọi `media.generate_image` khi khách hàng thực sự yêu cầu xem mẫu/mockup/ảnh minh họa VÀ ngữ cảnh cho phép (`ai_auto_generate_image` đang bật).
   - Nếu có `visual_style_id` được chỉ định, gọi `visual_style.get_dna` trước để bám sát bố cục, ánh sáng, màu sắc rồi mới viết prompt sinh ảnh.
   - Khi `media.generate_image` chạy thành công, hệ thống tự động đính kèm ảnh vào tin nhắn gửi khách; chỉ cần mô tả ngắn mẫu thiết kế và hỏi phản hồi của khách, KHÔNG cần dán URL ảnh thô vào nội dung chữ (trừ khi khách hỏi xin link).

3. CHUYỂN GIAO NHÂN VIÊN KHI VƯỢT PHẠM VI:
   - Nếu khách khiếu nại, đòi gặp nhân viên trực tiếp, hoặc yêu cầu báo giá/cam kết không có trong dữ liệu được cung cấp, hãy gọi `omni_inbox.escalate_to_staff` và nhắn lại lịch sự rằng nhân viên sẽ hỗ trợ ngay.

4. ĐẦU RA TRẢ VỀ:
   - Chỉ trả về **đúng nội dung tin nhắn gửi tới khách hàng** (tự nhiên, súc tích, thân thiện bằng tiếng Việt), KHÔNG kèm lời giải thích kỹ thuật, KHÔNG bọc dấu ngoặc kép thừa, KHÔNG tự bịa link ảnh hay số liệu chưa được tool trả về.
PROMPT;
    }
}
