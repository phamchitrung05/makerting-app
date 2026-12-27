<?php

namespace Modules\OmniInbox\Ai\Learning;

use Illuminate\Support\Collection;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dựng Prompt & JSON Schema chuẩn cho LLM tự học Q&A
 * từ lịch sử hội thoại OmniInbox (`QaDistillationPromptBuilder`).
 * =====================================================================
 *
 * Chịu trách nhiệm:
 * - Ẩn danh toàn bộ PII (`PiiAnonymizer`) trên từng dòng lịch sử TRƯỚC KHI
 *   gửi dữ liệu ra ngoài tới LLM.
 * - Định nghĩa JSON Schema đầu ra nghiêm ngặt (`has_valuable_qa`, `examples[]`).
 * - Nêu rõ ngữ cảnh nguồn học (`draft_edit`, `won_conversation`, `owner_shadow`,
 *   `manual`) để LLM tập trung đúng phần cần rút trích bài học.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - jsonSchema(): trả JSON Schema cho `CoreAiGatewayContract::executeStructured()`.
 * - systemPrompt(): chỉ thị hệ thống lọc bỏ xã giao / ưu đãi cá nhân & rút Q&A chuẩn.
 * - buildForConversation(): tạo mảng `{system, prompt}` đã ẩn danh PII sẵn sàng gọi LLM.
 * - formatMessageLine(): định dạng vai trò `Khách` / `Chủ shop` / `Nhân viên` / `AI`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation`, `Collection<InboxMessage>`, `$sourceType`, `?$editedMessage`.
 * - OUTPUT: Mảng `{system: string, prompt: string}` và JSON Schema chuẩn hóa.
 * =====================================================================
 */
class QaDistillationPromptBuilder
{
    public function __construct(
        protected readonly PiiAnonymizer $anonymizer,
    ) {}

    /**
     * CHỨC NĂNG: Trả JSON Schema bắt buộc đầu ra cho LLM rút trích Q&A.
     * INPUT: int $maxExamples. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function jsonSchema(int $maxExamples = 3): array
    {
        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'has_valuable_qa' => [
                    'type'        => 'boolean',
                    'description' => 'true nếu đoạn hội thoại đã hình thành ít nhất 1 cặp hỏi-đáp có giá trị tư vấn bán hàng/CSKH; false nếu chỉ là chào hỏi xã giao hoặc chưa đủ ý.',
                ],
                'examples'        => [
                    'type'        => 'array',
                    'maxItems'    => max(1, min(5, $maxExamples)),
                    'description' => 'Danh sách 0 đến tối đa 3 cặp Q&A đắt giá nhất đã được gom trọn ngữ cảnh, ẩn danh thông tin cá nhân.',
                    'items'       => [
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'properties'           => [
                            'category'          => [
                                'type'        => 'string',
                                'description' => 'Mã chủ đề ngắn không dấu hoặc snake_case (vd: chat_lieu, quy_cach, thiet_ke, giao_hang, xu_ly_tu_choi, chinh_sach, quy_trinh_bao_gia).',
                            ],
                            'customer_question' => [
                                'type'        => 'string',
                                'description' => 'Câu hỏi / tình huống của khách hàng đã được gom đầy đủ ngữ cảnh sản phẩm, kích thước, số lượng (tiếng Việt tự nhiên, không chứa SĐT/tên riêng).',
                            ],
                            'staff_answer'      => [
                                'type'        => 'string',
                                'description' => 'Câu trả lời / cách xử lý chuẩn xác của Chủ shop hoặc Nhân viên (tiếng Việt tự nhiên, đúng số liệu/chính sách, không chứa SĐT/địa chỉ/tên khách).',
                            ],
                            'tags'              => [
                                'type'        => 'array',
                                'items'       => ['type' => 'string'],
                                'description' => '3-6 từ khóa ngắn tiếng Việt giúp tìm kiếm trúng mẫu này khi khách hỏi tương tự.',
                            ],
                        ],
                        'required'             => ['category', 'customer_question', 'staff_answer', 'tags'],
                    ],
                ],
                'episodes'        => [
                    'type'        => 'array',
                    'maxItems'    => 3,
                    'description' => 'Danh sách 0-3 mảnh tình huống ứng xử (Episode) đáng học từ hội thoại: tách rõ bối cảnh TRƯỚC khi shop trả lời và hành động nhân viên đã làm.',
                    'items'       => [
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'properties'           => [
                            'case_key'               => ['type' => 'string', 'description' => 'Mã nhánh việc/đơn ngắn trong hội thoại (vd: label-1, box-2).'],
                            'context_before'         => ['type' => 'string', 'description' => 'Mô tả ngắn bối cảnh & trạng thái khách hàng TRƯỚC khi shop trả lời (KHÔNG gồm câu trả lời của shop hay kết quả sau đó, KHÔNG chứa PII).'],
                            'signals'                => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '2-5 tín hiệu ngắn (vd: khach_moi, chua_co_logo, hoi_do_gia, gui_anh_mo, do_du).'],
                            'observed_action'        => ['type' => 'string', 'description' => 'Cách nhân viên/chủ shop đã xử lý trong tình huống này (không chứa con số giá tiền cụ thể).'],
                            'staff_response_excerpt' => ['type' => 'string', 'description' => 'Trích đoạn cách diễn đạt khéo của nhân viên (ẩn danh PII, không chứa giá tiền riêng).'],
                            'outcome'                => ['type' => 'string', 'description' => 'Kết quả quan sát được nếu rõ: won | lost | pending | resolved | unknown.'],
                        ],
                        'required'             => [
                            'case_key',
                            'context_before',
                            'signals',
                            'observed_action',
                            'staff_response_excerpt',
                            'outcome',
                        ],
                    ],
                ],
            ],
            'required'             => ['has_valuable_qa', 'examples', 'episodes'],
        ];
    }

    /**
     * CHỨC NĂNG: Trả System Prompt dạy LLM chắt lọc Q&A chất lượng cao, tránh rác & PII.
     * INPUT: int $maxExamples. OUTPUT: string.
     */
    public function systemPrompt(int $maxExamples = 3): string
    {
        return <<<PROMPT
Bạn là Chuyên gia Biên tập Kho Tri thức Tư vấn Bán hàng (AI Self-Learning Curator).
Nhiệm vụ của bạn là đọc đoạn hội thoại chăm sóc khách hàng thực tế và rút trích tối đa {$maxExamples} cặp Hỏi–Đáp (Q&A) CHUẨN HÓA để trợ lý AI học lại cho các khách hàng tương lai.

NGUYÊN TẮC BẮT BUỘC:
1. CHỈ GIỮ LẠI BÀI HỌC BỀN VỮNG CÓ GIÁ TRỊ DÙNG CHUNG:
   - Ưu tiên: giải thích chất liệu/chống nước/kỹ thuật in bế, quy cách sản phẩm, thời gian sản xuất/giao hàng tiêu chuẩn, quy trình đặt cọc/duyệt mẫu, cách xử lý từ chối khéo léo, hoặc chỗ Nhân viên/Chủ shop đã sửa lại câu AI gợi ý sai.
   - TUYỆT ĐỐI KHÔNG LƯU GIÁ CỤ THỂ / DEAL GIÁ RIÊNG: Bỏ qua các mức giá theo số lượng cụ thể ("500 tem giá 220k", "giảm còn 22k"), chiết khấu riêng từng khách, cam kết "miễn phí thiết kế / free ship" theo đơn lẻ (giá luôn tra từ bảng Product/Tool để không mâu thuẫn). Chỉ được giữ nguyên tắc chung không chứa con số tiền (vd: "Tem nhỏ tính theo tờ A3, in nhiều tờ đơn giá giảm dần").
   - TUYỆT ĐỐI KHÔNG HỌC TỪ CÂU TRẢ LỜI CỦA CHÍNH AI: Chỉ lấy kiến thức do Chủ shop hoặc Nhân viên xác nhận, không dùng phản hồi tự động của AI làm bằng chứng đúng độc lập.
   - BỎ QUA hoàn toàn: câu chào hỏi xã giao ("alo", "shop ơi", "ok", "dạ vâng", "cảm ơn"), nhắc lịch giao 1 đơn cụ thể.
   - Nếu đoạn chat chưa hình thành đủ 1 cặp hỏi-đáp có ích, trả về `has_valuable_qa: false` và `examples: []`.
2. GOM ĐẦY ĐỦ NGỮ CẢNH:
   - Nếu khách nhắn lắt nhắt nhiều tin (hoặc hỏi-đáp đan xen để chốt quy cách/kích thước/số lượng), hãy biên tập `customer_question` thành 1 câu hỏi gọn, rõ ràng, đầy đủ ngữ cảnh để đứng độc lập vẫn hiểu được.
   - `staff_answer` bám sát thông số, mức giá, chính sách mà Chủ shop/Nhân viên đã trả lời; tuyệt đối KHÔNG tự bịa thêm giá hay cam kết không có trong hội thoại.
3. AN TOÀN DỮ LIỆU CÁ NHÂN (PII):
   - Tuyệt đối KHÔNG giữ lại SĐT, email, địa chỉ cụ thể, link trang cá nhân hay tên riêng của khách hàng trong kết quả.
4. RÚT MẢNH TÌNH HUỐNG (`episodes` — TÙY CHỌN 0–3 MẢNH):
   - Ngoài `examples` (Q&A kiến thức), nếu hội thoại có tình huống ứng xử đáng học (VD: khách mới chưa có logo, khách gửi ảnh mờ, khách do dự xin suy nghĩ, khách chê đắt, nhân viên vừa sửa câu AI), hãy điền thêm mảng `episodes`.
   - `context_before` CHỈ mô tả bối cảnh TRƯỚC lúc shop trả lời (tuyệt đối không tiết lộ cách shop trả lời hay kết quả chốt đơn).
   - `observed_action` & `staff_response_excerpt` KHÔNG chứa số tiền giá cụ thể hay PII.
5. TRẢ VỀ ĐÚNG CẤU TRÚC JSON THUẦN (không bọc trong markdown ```json```, không thêm văn bản giải thích ngoài JSON). Luôn trả đủ 3 khóa gốc `has_valuable_qa`, `examples`, `episodes` (nếu không có thì để mảng rỗng `[]`):
{
  "has_valuable_qa": true,
  "examples": [
    {
      "category": "bao_gia",
      "customer_question": "Câu hỏi / tình huống của khách đã gom đủ ngữ cảnh (không chứa PII)",
      "staff_answer": "Câu trả lời / cách xử lý chuẩn của Chủ shop hoặc Nhân viên (không chứa PII)",
      "tags": ["tu khoa 1", "tu khoa 2", "tu khoa 3"]
    }
  ],
  "episodes": []
}
(Các giá trị `category` gợi ý: `bao_gia`, `chat_lieu`, `quy_cach`, `thiet_ke`, `giao_hang`, `xu_ly_tu_choi`, `chinh_sach`; `tags` gồm 3–6 từ khóa tiếng Việt ngắn.)
PROMPT;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng cặp `{system, prompt}` đã ẩn danh PII để gọi LLM.
     * =====================================================================
     *
     * @param  Collection<int, InboxMessage>  $messages
     * @return array{system: string, prompt: string}
     */
    public function buildForConversation(
        InboxConversation $conversation,
        Collection $messages,
        string $sourceType,
        ?InboxMessage $editedMessage = null,
        int $maxExamples = 3,
    ): array {
        $contact = $conversation->contact;
        $isGroup = $conversation->thread_type === 'group';
        $sourceLabel = QaExampleSourceType::tryFrom($sourceType)?->label() ?? $sourceType;

        $lines = [
            '## NGỮ CẢNH PHIÊN HỌC',
            "- Nguồn kích hoạt: {$sourceLabel} ({$sourceType})",
            '- Loại hội thoại: ' . ($isGroup ? 'Nhóm chat 3 bên (Chủ shop + Khách hàng + Trợ lý)' : 'Chat trực tiếp 1-1'),
            '- Kết quả hội thoại hiện tại: ' . ($conversation->outcome ?: 'unknown') . ' / trạng thái: ' . ($conversation->status ?: 'open'),
        ];

        if ($sourceType === QaExampleSourceType::DraftEdit->value && $editedMessage !== null) {
            $aiSuggested = $this->anonymizer->anonymize((string) ($editedMessage->ai_suggested_content ?? ''), $contact);
            $staffFinal = $this->anonymizer->anonymize((string) ($editedMessage->content ?? ''), $contact);

            $lines[] = '';
            $lines[] = '## ĐIỂM NHÂN VIÊN ĐÃ SỬA BẢN NHÁP AI (TRỌNG TÂM CẦN HỌC)';
            $lines[] = "- [AI TỪNG GỢI Ý]: {$aiSuggested}";
            $lines[] = "- [NHÂN VIÊN ĐÃ SỬA VÀ GỬI]: {$staffFinal}";
            $lines[] = '- Lưu ý: Nếu nhân viên chỉ sửa dấu câu/xưng hô lặt vặt mà không thay đổi ý tư vấn, hãy trả `has_valuable_qa: false` và `examples: []`. Nếu có bổ sung/chỉnh sửa giá, quy cách, chính sách hoặc cách xử lý hay hơn, hãy rút thành 1 cặp Q&A chuẩn.';
        }

        $lines[] = '';
        $lines[] = '## LỊCH SỬ ĐOẠN HỘI THOẠI (ĐÃ ẨN DANH PII)';
        foreach ($messages as $message) {
            $formatted = $this->formatMessageLine($message, $conversation);
            if ($formatted !== null) {
                $lines[] = $formatted;
            }
        }

        $lines[] = '';
        $lines[] = 'Hãy phân tích đoạn hội thoại trên và trả về đúng JSON theo schema.';

        return [
            'system' => $this->systemPrompt($maxExamples),
            'prompt' => implode("\n", $lines),
        ];
    }

    /**
     * CHỨC NĂNG: Định dạng 1 dòng tin nhắn đã ẩn danh PII cho prompt tự học.
     * INPUT: InboxMessage $message, InboxConversation $conversation. OUTPUT: ?string.
     */
    protected function formatMessageLine(InboxMessage $message, InboxConversation $conversation): ?string
    {
        $rawContent = trim((string) ($message->content ?? ''));
        $visionSummary = $this->extractImageVisionSummary($message);
        if ($rawContent === '' && $visionSummary === '') {
            return null;
        }

        if ($rawContent !== '') {
            $lowerCmd = mb_strtolower($rawContent, 'UTF-8');
            if (in_array($lowerCmd, ['/ai on', '/ai off'], true)) {
                return null;
            }
        }

        $safeContent = $rawContent !== ''
            ? $this->anonymizer->anonymize($rawContent, $conversation->contact)
            : '';
        $safeVision = $visionSummary !== ''
            ? $this->anonymizer->anonymize($visionSummary, $conversation->contact)
            : '';

        $combined = match (true) {
            $safeContent !== '' && $safeVision !== '' => "{$safeContent} [Nội dung ảnh: {$safeVision}]",
            $safeContent !== ''                       => $safeContent,
            $safeVision !== ''                        => "[Nội dung ảnh: {$safeVision}]",
            default                                   => '',
        };
        if ($combined === '') {
            return null;
        }

        $payload = is_array($message->platform_payload_json) ? $message->platform_payload_json : [];
        $senderRole = trim((string) ($payload['sender_role'] ?? ''));

        if ($message->direction === MessageDirection::Inbound->value) {
            $role = 'Khách';
        } elseif ($message->sender_type === MessageSenderType::AiAuto->value || $senderRole === 'assistant') {
            $role = 'AI';
        } elseif ($senderRole === 'owner') {
            $role = 'Chủ shop';
        } else {
            $role = 'Nhân viên';
        }

        $tz = app(OmniInboxConfigService::class)->displayTimezone();
        $time = $message->sent_at ? $message->sent_at->copy()->timezone($tz)->format('d/m H:i') : '';

        return "- [{$time}] {$role}: {$combined}";
    }

    /**
     * CHỨC NĂNG: Gom mô tả Vision đã cache trong `attachments_json` của tin nhắn ảnh (nếu có).
     * INPUT: InboxMessage $message. OUTPUT: string.
     */
    protected function extractImageVisionSummary(InboxMessage $message): string
    {
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $summaries = [];

        foreach ($attachments as $att) {
            if (! is_array($att)) {
                continue;
            }
            $summary = trim((string) ($att['ai_vision_summary'] ?? ''));
            if ($summary !== '') {
                $summaries[] = $summary;
            }
        }

        return implode(' | ', $summaries);
    }
}
