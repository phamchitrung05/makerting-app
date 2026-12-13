<?php

namespace Modules\OmniInbox\Services\Training;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chắt lọc & biên tập tri thức bằng LLM (có fallback an toàn)
 * phục vụ các lệnh `/qa`, `/guide`, `/rule`, `/sua` và `@tag` Trainer trong
 * Phòng Train Zalo (`TrainingLlmExtractor`).
 * =====================================================================
 */
class TrainingLlmExtractor
{
    public function __construct(
        protected readonly CoreAiGatewayContract $aiGateway,
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * CHỨC NĂNG: Chắt lọc cặp Q&A từ lệnh `/qa` kèm tối đa 10 tin nhắn ngữ cảnh phía trên.
     *
     * @param  Collection<int, InboxMessage>  $contextMessages
     * @return array{title_or_question: string, condition_text: ?string, content_or_answer: string, category: ?string, tags: list<string>}
     */
    public function extractKnowledge(string $type, string $instruction, Collection $contextMessages): array
    {
        $transcript = $this->formatContextTranscript($contextMessages);
        $typeDesc = match ($type) {
            'rule'      => 'Nguyên tắc hành vi bắt buộc (Rule): cần title_or_question (tên quy tắc), condition_text (điều kiện áp dụng), content_or_answer (chỉ dẫn bắt buộc).',
            'guideline' => 'Quy chuẩn kỹ thuật / Mẹo nghiệp vụ (Guideline): cần title_or_question (tiêu đề quy chuẩn), condition_text (ngữ cảnh tùy chọn), content_or_answer (nội dung hướng dẫn chi tiết).',
            default     => 'Cặp Hỏi–Đáp chuẩn (QA): cần title_or_question (câu hỏi khách hàng gom đủ ý từ ngữ cảnh), content_or_answer (câu trả lời chuẩn của shop).',
        };

        $systemPrompt = <<<PROMPT
Bạn là Trợ lý Biên tập Tri thức từ Phòng Train của Chủ shop.
Nhiệm vụ: Chuẩn hóa chỉ dẫn của Chủ shop (và đoạn thảo luận ngay phía trên nếu có) thành 1 bản ghi tri thức sạch sẽ, không chứa thông tin cá nhân khách hàng.
Loại tri thức: {$typeDesc}
Trả về JSON thuần theo schema: title_or_question, condition_text, content_or_answer, category (ngắn gọn: bao_gia, thiet_ke, quy_trinh, giao_hang, noi_bo...), tags (mảng 2-5 từ khóa tiếng Việt ngắn).
PROMPT;

        $userPrompt = ($transcript !== '' ? "## NGỮ CẢNH TRAO ĐỔI TRƯỚC ĐÓ\n{$transcript}\n\n" : '')
            . "## LỆNH DẠY CỦA CHỦ SHOP\n{$instruction}";

        $schema = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'title_or_question' => ['type' => 'string'],
                'condition_text'    => ['type' => ['string', 'null']],
                'content_or_answer' => ['type' => 'string'],
                'category'          => ['type' => ['string', 'null']],
                'tags'              => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required'             => ['title_or_question', 'content_or_answer', 'tags'],
        ];

        $data = $this->callStructuredSafe($systemPrompt, $userPrompt, $schema, 'training_room_extract');

        $title = trim((string) ($data['title_or_question'] ?? ''));
        $answer = trim((string) ($data['content_or_answer'] ?? ''));

        if ($title === '' || $answer === '') {
            return $this->fallbackExtract($type, $instruction);
        }

        return [
            'title_or_question' => $title,
            'condition_text'    => isset($data['condition_text']) && trim((string) $data['condition_text']) !== ''
                ? trim((string) $data['condition_text'])
                : null,
            'content_or_answer' => $answer,
            'category'          => isset($data['category']) && trim((string) $data['category']) !== ''
                ? Str::limit(trim((string) $data['category']), 80, '')
                : null,
            'tags'              => is_array($data['tags'] ?? null)
                ? array_values(array_filter(array_map(static fn ($t): string => trim((string) $t), $data['tags'])))
                : [],
        ];
    }

    /**
     * CHỨC NĂNG: Cập nhật nội dung mục tri thức sẵn có theo yêu cầu `/sua #<id> <yêu cầu mới>`.
     *
     * @return array{title_or_question: string, condition_text: ?string, content_or_answer: string}
     */
    public function rewriteExisting(AiAgentKnowledgeItem $item, string $editInstruction): array
    {
        $systemPrompt = <<<'PROMPT'
Bạn là Trợ lý Biên tập Tri thức. Chủ shop muốn cập nhật lại bản ghi tri thức hiện có theo yêu cầu mới.
Hãy giữ phần hợp lý của bản ghi cũ và sửa đúng phần Chủ shop yêu cầu. Trả JSON gồm: title_or_question, condition_text, content_or_answer.
PROMPT;

        $userPrompt = implode("\n", [
            "Bản ghi hiện tại (#{$item->id}, loại: {$item->knowledge_type}):",
            '- Tiêu đề/Câu hỏi: ' . $item->title_or_question,
            '- Điều kiện: ' . ($item->condition_text ?? '(không)'),
            '- Nội dung hiện tại: ' . $item->content_or_answer,
            '',
            'Yêu cầu sửa mới từ Chủ shop: ' . $editInstruction,
        ]);

        $schema = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'title_or_question' => ['type' => 'string'],
                'condition_text'    => ['type' => ['string', 'null']],
                'content_or_answer' => ['type' => 'string'],
            ],
            'required'             => ['title_or_question', 'content_or_answer'],
        ];

        $data = $this->callStructuredSafe($systemPrompt, $userPrompt, $schema, 'training_room_rewrite');

        $title = trim((string) ($data['title_or_question'] ?? ''));
        $content = trim((string) ($data['content_or_answer'] ?? ''));

        if ($title === '' || $content === '') {
            return [
                'title_or_question' => (string) $item->title_or_question,
                'condition_text'    => $item->condition_text,
                'content_or_answer' => trim($editInstruction),
            ];
        }

        return [
            'title_or_question' => $title,
            'condition_text'    => array_key_exists('condition_text', $data)
                ? ($data['condition_text'] !== null && trim((string) $data['condition_text']) !== '' ? trim((string) $data['condition_text']) : $item->condition_text)
                : $item->condition_text,
            'content_or_answer' => $content,
        ];
    }

    /**
     * CHỨC NĂNG: Trả lời Chủ shop ở vai Trợ lý Trainer khi `@tag` Bot (chỉ giải thích, không ghi DB).
     *
     * @param  Collection<int, InboxMessage>  $contextMessages
     */
    public function explainAsTrainer(string $question, Collection $contextMessages, ?InboxChannel $channel = null): string
    {
        $transcript = $this->formatContextTranscript($contextMessages);
        $personaName = $channel ? $this->config->aiPersonaName($channel) : null;
        $channelLines = [];
        if ($channel !== null) {
            $channelLines[] = "- Kênh: {$channel->name} ({$channel->platform})";
            $channelLines[] = '- Tên xưng hô Trợ lý AI cấu hình trên kênh (`ai_persona_name`): ' . ($personaName ?? '(chưa đặt)');
        }
        $channelInfo = $channelLines !== []
            ? "## THÔNG TIN KÊNH HIỆN TẠI\n" . implode("\n", $channelLines) . "\n\n"
            : '';

        $systemPrompt = <<<'PROMPT'
Bạn đang là Trợ lý Trainer AI hỗ trợ Chủ shop trong Phòng Train Zalo.
Hãy trả lời ngắn gọn, thẳng thắn vì sao ở lượt vừa rồi hệ thống trả lời như vậy (hoặc giải đáp thắc mắc của Chủ shop) và gợi ý câu lệnh `/` phù hợp (`/qa`, `/guide`, `/rule`, `/sua #<id>`, `/reset`) nếu Chủ shop muốn chỉnh sửa tri thức hoặc đặt lại phiên test. Tuyệt đối không bịa dữ liệu.
PROMPT;

        $userPrompt = $channelInfo
            . ($transcript !== '' ? "## NGỮ CẢNH PHÒNG TRAIN\n{$transcript}\n\n" : '')
            . "Câu hỏi của Chủ shop: {$question}";

        try {
            $target = $this->config->resolveAiModelTarget(analysisOnly: true);
            $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
                messages: [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                options: ['temperature' => 0.3, 'max_tokens' => 800],
                providerKey: $target['provider_key'],
                modelId: $target['model_id'],
                module: 'omniinbox',
                operation: 'training_room_explain',
            ));

            $text = trim((string) $response->text);

            return $text !== '' ? $text : 'Hiện chưa đủ dữ kiện ngữ cảnh; anh/chị có thể dùng `/list` xem tri thức đang có hoặc `/qa` / `/rule` để dạy thêm ạ.';
        } catch (Throwable) {
            return 'Trợ lý Trainer đã nhận câu hỏi nhưng chưa kết nối được LLM. Anh/chị dùng `/list` để kiểm tra tri thức hoặc `/help` xem các lệnh nhanh.';
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    protected function callStructuredSafe(
        string $systemPrompt,
        string $userPrompt,
        array $schema,
        string $operation,
    ): array {
        try {
            $target = $this->config->resolveAiModelTarget(analysisOnly: true);
            $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
                messages: [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                schema: $schema,
                options: ['temperature' => 0.2, 'max_tokens' => 1000],
                providerKey: $target['provider_key'],
                modelId: $target['model_id'],
                module: 'omniinbox',
                operation: $operation,
            ));

            return is_array($response->data) ? $response->data : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array{title_or_question: string, condition_text: ?string, content_or_answer: string, category: ?string, tags: list<string>}
     */
    protected function fallbackExtract(string $type, string $instruction): array
    {
        $clean = trim($instruction);
        if (str_contains($clean, '->') || str_contains($clean, '=>')) {
            $parts = preg_split('/\s*(?:->|=>)\s*/u', $clean, 2) ?: [];

            return [
                'title_or_question' => trim((string) ($parts[0] ?? $clean)),
                'condition_text'    => null,
                'content_or_answer' => trim((string) ($parts[1] ?? $clean)),
                'category'          => null,
                'tags'              => [],
            ];
        }

        return [
            'title_or_question' => Str::limit($clean, 140, '...'),
            'condition_text'    => null,
            'content_or_answer' => $clean,
            'category'          => $type === 'rule' ? 'quy_tac' : null,
            'tags'              => [],
        ];
    }

    /**
     * @param  Collection<int, InboxMessage>  $messages
     */
    protected function formatContextTranscript(Collection $messages): string
    {
        if ($messages->isEmpty()) {
            return '';
        }

        $lines = [];
        foreach ($messages as $msg) {
            $text = trim((string) ($msg->content ?? ''));
            if ($text === '' || str_starts_with($text, '/')) {
                continue;
            }
            $who = $msg->direction === MessageDirection::Outbound->value
                ? ($msg->sender_type === MessageSenderType::AiAuto->value ? 'Bot AI' : 'Chủ shop/NV')
                : 'Thành viên nhóm';
            $lines[] = "- [{$who}]: {$text}";
        }

        return implode("\n", $lines);
    }
}
