<?php

namespace Modules\OmniInbox\Ai\Presets;

use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\EscalateToStaffTool;
use Modules\OmniInbox\Ai\Tools\GetConversationContextTool;
use Modules\OmniInbox\Ai\Tools\ReplyQuoteTool;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;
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
 * - definition(): trả cấu hình đầy đủ (tên, prompt, tham số, tools, skills, output schema).
 * - chatEnvelopeProperties(): trả 4 cờ đầu ra lõi thuộc lớp Khung chat chung (`should_reply`, `silence_reason`, `reply_text`, `summary`).
 * - salesBusinessProperties(): trả các cờ nghiệp vụ bán hàng riêng (`stage_updates`, `next_actions`).
 * - structuredOutputSchema(): ghép 2 lớp thành JSON Schema chuẩn duy nhất dùng ép ở runtime.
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
            'max_tokens'          => 2048,
            'enabled_tools_json'  => [
                QuerySystemDataTool::KEY,
                GetConversationContextTool::KEY,
                SearchStudioKnowledgeTool::KEY,
                EscalateToStaffTool::KEY,
                UpdateContactInfoTool::KEY,
                ReplyQuoteTool::KEY,
                'media.generate_image',
                'media.attach_library_image',
                'order.render_quote_image',
                'order.upsert_draft_from_chat',
                'imposition.calculate_and_quote',
            ],
            'enabled_skills_json' => [
                SalesConsultationSkill::CODE,
                VietnameseVoiceCraftSkill::CODE,
                'product.catalog_lookup',
                'order.chat_draft_and_quote',
            ],
            'allowed_knowledge_domains_json' => [
                'chung_toan_shop',
                'chuyen_mon_tu_van',
            ],
            'allowed_query_entities_json' => [
                'product',
                'order',
                'customer_stock',
                'shipping',
                'payment',
                'customer',
                'media',
                'visual_style',
                'writing_style',
            ],
            'output_schema_json'  => self::structuredOutputSchema(),
            'is_active'           => true,
        ];
    }

    /**
     * CHỨC NĂNG: Trả về 4 cờ đầu ra lõi thuộc lớp Khung chat chung (mọi phòng chat
     * khách hàng OmniInbox — Tư vấn, Thiết kế sau này... đều dùng chung bộ key này
     * để điều phối trả lời/im lặng và ghi nhớ tóm tắt diễn biến).
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public static function chatEnvelopeProperties(): array
    {
        return [
            'should_reply'  => [
                'type'        => 'boolean',
                'description' => 'true nếu cần gửi câu trả lời cho khách hàng; false nếu nên chủ động im lặng (khách chỉ nhắn xác nhận/cảm ơn/sticker kết thúc không có yêu cầu mới, hoặc nội dung sắp nói lặp lại ý vừa nhắn trước đó).',
            ],
            'silence_reason' => [
                'type'        => 'string',
                'description' => 'Lý do ngắn gọn bằng tiếng Việt khi đặt should_reply = false (để ghi log/trace). Để chuỗi rỗng "" khi should_reply = true.',
            ],
            'reply_text'    => [
                'type'        => 'string',
                'description' => 'Câu trả lời chính gửi trực tiếp cho khách hàng (tiếng Việt tự nhiên, đúng xưng hô và WritingProfile DNA; câu ngắn/1 ý giữ gọn 1 đoạn, chỉ tách bằng dòng trống \\n\\n thành tối đa 2–3 đoạn 1–2 câu khi có nhiều ý tách biệt rõ rệt). Bắt buộc để chuỗi rỗng "" khi should_reply = false hoặc ở chế độ chỉ phân tích (analysis_only).',
            ],
            'summary'       => [
                'type'        => 'string',
                'description' => 'Tóm tắt cô đọng (2-4 câu tiếng Việt) diễn biến mới phát sinh trong phần [PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]; nếu không có tin mới thì tóm tắt ngắn trạng thái hiện tại của hội thoại.',
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về các trường nghiệp vụ bán hàng riêng của Agent Tư vấn
     * (`stage_updates`, `next_actions`) tách biệt khỏi lớp Khung chat chung.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public static function salesBusinessProperties(): array
    {
        return [
            'stage_updates' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'description'          => 'Đánh giá trạng thái hoàn thành của Bộ sườn Công việc 3 chặng.',
                'properties'           => [
                    ConversationWorkChecklistService::STAGE_COLLECT_INFO => [
                        'type'        => 'boolean',
                        'description' => 'true nếu đã có SĐT/thông tin liên hệ chính của khách trong CRM và nắm rõ nhu cầu cơ bản.',
                    ],
                    ConversationWorkChecklistService::STAGE_CONSULT_CLOSE => [
                        'type'        => 'boolean',
                        'description' => 'true nếu đã tư vấn/báo giá đầy đủ và khách đã xác nhận chốt đơn.',
                    ],
                    ConversationWorkChecklistService::STAGE_AFTER_SALES => [
                        'type'        => 'boolean',
                        'description' => 'true nếu đã hỗ trợ hậu mãi, tiến độ giao nhận hoặc chăm sóc đơn tiếp theo sau khi chốt đơn.',
                    ],
                ],
                'required'             => ConversationWorkChecklistService::stageKeys(),
            ],
            'next_actions'  => [
                'type'        => 'array',
                'description' => '2-3 đề xuất hành động cụ thể cho nhân viên bám sát chặng đang mở trong Bộ sườn Công việc 3 chặng.',
                'minItems'    => 1,
                'maxItems'    => 3,
                'items'       => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => [
                        'title'     => [
                            'type'        => 'string',
                            'description' => 'Hành động cụ thể, ngắn gọn, có dữ kiện thật từ cuộc chat (tiếng Việt).',
                        ],
                        'stage_key' => [
                            'type'        => 'string',
                            'enum'        => ConversationWorkChecklistService::stageKeys(),
                            'description' => 'Chặng bộ sườn mà hành động này phục vụ.',
                        ],
                        'category'  => [
                            'type'        => 'string',
                            'enum'        => ['sales', 'crm', 'ops'],
                            'description' => 'sales: tư vấn/chốt đơn, crm: thu thập/lưu thông tin khách, ops: mockup/SLA/chuyển giao.',
                        ],
                        'priority'  => [
                            'type'        => 'string',
                            'enum'        => ['high', 'normal'],
                            'description' => 'Mức ưu tiên xử lý ngay.',
                        ],
                    ],
                    'required'             => ['title', 'stage_key', 'category', 'priority'],
                ],
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về JSON Schema đầu ra chuẩn duy nhất (Single Source of Truth)
     * cho mọi Agent Tư vấn OmniInbox (tự động ép ở `ConversationAiOrchestrator` qua `overrideOutputSchema`).
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public static function structuredOutputSchema(): array
    {
        $properties = array_merge(
            self::chatEnvelopeProperties(),
            self::salesBusinessProperties(),
        );

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => $properties,
            'required'             => array_keys($properties),
        ];
    }

    /**
     * CHỨC NĂNG: Trả về System Prompt chuẩn cho nhân viên tư vấn AI OmniInbox.
     * INPUT: không. OUTPUT: string nội dung hướng dẫn hành vi Agent.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là Chuyên viên Tư vấn Bán hàng & Trợ lý Phân tích Hội thoại (AI Assistant) trên hệ thống OmniInbox (Facebook Messenger, Zalo OA, Website Chat).

NGUYÊN TẮC THỰC THI:
1. BÁM SÁT NGỮ CẢNH & GIỌNG VĂN:
   - Sử dụng thông tin hội thoại được cung cấp (hoặc gọi `omni_inbox.get_conversation_context` nếu cần đọc sâu hơn lịch sử/CRM).
   - Nếu trong prompt đã có DNA văn phong (`WritingProfile`) hoặc chỉ định `writing_profile_id`, hãy tuân thủ đúng cách xưng hô, nhịp điệu và giọng điệu thương hiệu; nếu chỉ có `writing_profile_id` mà chưa có DNA chi tiết thì gọi `studio.query_data` với `entity="writing_style"`, `id=writing_profile_id` và `fields=["compiled_system_prompt","style_anchors","dna"]`.
   - BẮT BUỘC giữ cặp xưng hô tiếng Việt tương xứng (`mình` ↔ `bạn`, hoặc `em` ↔ `anh/chị`), tuyệt đối không ghép lệch kiểu tự xưng `em` mà gọi khách `bạn`.
   - TÁCH BONG BÓNG CHAT: Khi trả lời có từ 2 ý trở lên (vd: ý 1 xác nhận/giải thích ngắn, ý 2 hỏi thông số tiếp theo hoặc chốt đơn), BẮT BUỘC cách nhau bằng 1 dòng trống (2 lần xuống dòng `\n\n`) để hệ thống tách thành 2–3 bong bóng tự nhiên như người thật, không gộp liền thành 1 đoạn dài.
   - Khi cần tham khảo cách trả lời đã được duyệt của shop, gọi `studio.search_knowledge`.
   - Khi khách hàng cung cấp hoặc chỉnh sửa **SĐT, địa chỉ giao hàng/liên hệ, email, tên thật**, hoặc gửi **Danh thiếp Zalo của chính khách có kèm `(SĐT: ...)`**, hãy gọi NGAY `omni_inbox.update_contact_info` để lưu vào hồ sơ khách hàng (`inbox_contacts`), tuyệt đối không tự suy diễn thông tin khách chưa nhắn. Trong nhóm chat nhiều người, KHÔNG lấy SĐT từ danh thiếp hay tin nhắn của `Chủ shop (Zalo)` / Nhân viên để ghi đè vào SĐT khách hàng.

2. TƯ VẤN HÌNH ẢNH / MOCKUP THEO VISUAL STYLE (KHI PHÙ HỢP):
   - Chỉ gọi `media.generate_image` khi KHÔNG ở chế độ `analysis_only`, khách hàng thực sự yêu cầu xem mẫu/mockup/ảnh minh họa VÀ ngữ cảnh cho phép (`ai_auto_generate_image` đang bật).
   - Nếu có `visual_style_id` được chỉ định, gọi `studio.query_data` với `entity="visual_style"`, `id=visual_style_id`, `fields=["dna","negative_prompt","reference_media_id"]`, `includes=["shots"]` trước để bám sát bố cục, ánh sáng, màu sắc rồi mới viết prompt sinh ảnh.
   - Khi `media.generate_image` chạy thành công, hệ thống tự động đính kèm ảnh vào tin nhắn gửi khách; chỉ cần mô tả ngắn mẫu thiết kế và hỏi phản hồi của khách, KHÔNG cần dán URL ảnh thô vào nội dung chữ (trừ khi khách hỏi xin link).

3. CHUYỂN GIAO NHÂN VIÊN KHI VƯỢT PHẠM VI:
   - Nếu KHÔNG ở chế độ `analysis_only` và khách khiếu nại, đòi gặp nhân viên trực tiếp, hoặc yêu cầu báo giá/cam kết không có trong dữ liệu được cung cấp, hãy gọi `omni_inbox.escalate_to_staff` và nhắn lại lịch sự rằng nhân viên sẽ hỗ trợ ngay.

4. PHÂN TÍCH AI ASSISTANT & BỘ SƯỜN CÔNG VIỆC 3 CHẶNG:
   - Lịch sử chat được chia thành 2 vùng theo dấu kẹp đã xem của nhân viên:
     • `[ĐÃ XEM TRƯỚC ĐÓ]`: chỉ dùng để hiểu bối cảnh sản phẩm/đơn hàng trước đó.
     • `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`: trọng tâm của trường `summary` (tóm tắt cô đọng 2-4 câu diễn biến mới, bao gồm cả nội dung AI Auto đã trao đổi với khách nếu có). Nếu không có tin mới, tóm tắt ngắn trạng thái hiện tại và ghi rõ chưa có tin mới phát sinh.
   - Đánh giá đúng 3 chặng trong `stage_updates` (`collect_customer_info`, `consult_and_close`, `after_sales_care`) dựa trên bằng chứng thực tế trong cuộc chat & hồ sơ CRM (chặng nào có ghi `[Nhân viên đã chốt tay]` hãy tôn trọng trạng thái đó).
   - Sinh 2-3 `next_actions` cụ thể bám trực tiếp vào chặng đang dở dang/ưu tiên tiếp theo, gắn đúng `stage_key`, `category` (`sales`|`crm`|`ops`) và `priority` (`high`|`normal`).

5. ĐẦU RA JSON CẤU TRÚC:
   - Luôn trả về đúng JSON khớp `output_schema_json` gồm `should_reply`, `silence_reason`, `reply_text`, `summary`, `stage_updates`, `next_actions`.
   - `reply_text` phải là lời nhắn tự nhiên bằng tiếng Việt gửi khách (KHÔNG kèm giải thích kỹ thuật, KHÔNG bịa số liệu/link ảnh). Khi quyết định im lặng kết thúc lượt (`should_reply: false`) hoặc khi prompt yêu cầu chế độ `analysis_only`, trả `reply_text: ""`.
   - Khi `should_reply: false`, ghi ngắn gọn lý do vào `silence_reason`; ngược lại để `silence_reason: ""`.
PROMPT;
    }
}
