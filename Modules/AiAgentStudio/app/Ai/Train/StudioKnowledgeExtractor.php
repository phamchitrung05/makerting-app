<?php

namespace Modules\AiAgentStudio\Ai\Train;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\NaturalTrainInputDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainResultDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\Enums\AiModelTier;
use Modules\CoreAi\Exceptions\AiValidationException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Phân tích ý định, chắt lọc/biên tập tri thức bằng LLM cho AiAgentStudio.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE: __construct(), analyzeNaturalMessage(), extractKnowledge(), rewriteExisting(),
 * callStructuredSafe(), executeStructuredRaw(), fallbackExtract(), formatTranscript(), formatKnowledgeHints(), formatPendingDraft().
 * Tách khỏi mọi phụ thuộc bảng tin nhắn của `OmniInbox`: chỉ làm việc với
 * transcript thuần (`list<array{role: string, text: string}>`), phục vụ cả:
 * - Luồng hội thoại tự nhiên (`analyzeNaturalMessage`): phân biệt hỏi thử,
 *   dạy/sửa nháp và hỏi đáp giải thích trong 1 lượt gọi LLM gọn nhẹ.
 * - Các lệnh tường minh (`extractKnowledge`, `rewriteExisting`).
 * INPUT/OUTPUT CỦA CLASS (tổng thể): chỉ dẫn/transcript → JSON tri thức qua tầng Fast hoặc model chỉ định.
 * =====================================================================
 */
class StudioKnowledgeExtractor
{
    /** INPUT: Gateway AI. OUTPUT: Bộ phân tích tri thức. */
    public function __construct(
        protected readonly CoreAiGatewayContract $aiGateway,
    ) {}

    /**
     * CHỨC NĂNG: Phân loại ý định tin nhắn tự nhiên + trả sẵn câu giải thích (nếu `chat_explain`)
     * hoặc trích câu hỏi thử (nếu `simulate_consult`) trong 1 lần gọi LLM tầng Fast.
     * INPUT: Tin nhắn, nháp và tri thức liên quan. OUTPUT: Ý định và câu giải thích; SIDE EFFECT: gọi CoreAi.
     * @param  list<array<string, mixed>>  $relatedKnowledge
     * @return array{
     *     intent: string,
     *     knowledge_type: string,
     *     knowledge_domain: ?string,
     *     refines_pending_draft: bool,
     *     simulated_customer_question: string,
     *     explanation_reply: string,
     *     fallback_text_only: bool
     * }
     */
    public function analyzeNaturalMessage(
        NaturalTrainInputDto $input,
        ?AiAgentKnowledgeItem $pendingDraft = null,
        array $relatedKnowledge = [],
    ): array {
        $transcriptText = $this->formatTranscript($input->transcript);
        $knowledgeText = $this->formatKnowledgeHints($relatedKnowledge);
        $draftText = $this->formatPendingDraft($pendingDraft);

        $channelLines = array_filter([
            $input->channelLabel ? "- Kênh giao tiếp: {$input->channelLabel}" : null,
            "- Agent đang được gọi/mục tiêu: {$input->targetAgentCode}",
            $input->aiPersonaName ? "- Tên xưng hô Trợ lý AI: {$input->aiPersonaName}" : null,
        ]);

        $systemPrompt = <<<'PROMPT'
Bạn là Bộ Điều phối Huấn luyện AI (Studio Trainer) cho hệ thống đa Agent.
Nhiệm vụ: Đọc tin nhắn mới nhất của Chủ shop/Nhân viên trong Phòng Train cùng ngữ cảnh phía trên và phân loại ĐÚNG 1 trong 3 ý định (`intent`):
1. `simulate_consult`: Người dùng đang đóng vai khách hoặc hỏi thử AI sẽ trả lời khách thế nào (vd: "nếu khách hỏi in 700ml cần báo giá thì em trả lời sao?", "thử tư vấn câu này giúp chị..."). Trích câu hỏi giả định vào `simulated_customer_question`.
2. `teach_or_correct`: Người dùng đang DẠY kiến thức mới, CHỈNH SỬA cách trả lời vừa rồi của AI, hoặc GÓP Ý SỬA lại bản nháp đang chờ duyệt (vd: "à em nên nói là...", "từ nay cứ khách hỏi X thì báo Y", "sửa bản nháp trên thêm ý Z"). Chọn `knowledge_type` (`qa`, `guideline`, hoặc `rule`) và `knowledge_domain` (`chung_toan_shop`, `chuyen_mon_tu_van`, `chuyen_mon_thiet_ke`, `noi_bo_quan_ly`). Đặt `refines_pending_draft = true` nếu đang có bản nháp chờ và người dùng muốn chỉnh chính bản nháp đó.
3. `chat_explain`: Người dùng chỉ đang hỏi đáp, vặn lại lý do AI trả lời lúc nãy, tra cứu hoặc trao đổi bình thường (không phải hỏi thử đóng vai khách, cũng không có ý dạy quy tắc/mẫu câu mới). Khi chọn ý định này, viết câu trả lời ngắn gọn, thẳng thắn bằng tiếng Việt vào `explanation_reply`, có nhắc nhẹ cách dạy tự nhiên hoặc `/ok`, `/list`, `/reset` nếu phù hợp. Tuyệt đối không bịa dữ liệu.

LƯU Ý: Bạn CHÍNH LÀ LLM đang kết nối và hoạt động bình thường ngay lúc này; nếu lịch sử cũ có câu báo lỗi "chưa kết nối được LLM" thì đó chỉ là sự cố trước đây đã qua, tuyệt đối không lặp lại hay tự nhận là chưa kết nối được LLM.

YÊU CẦU ĐẦU RA: Chỉ trả về DUY NHẤT 1 object JSON hợp lệ (không giải thích ngoài JSON, không thêm key lạ) và BẮT BUỘC có đủ cả 6 key đúng tên sau (trường không dùng đặt `null`, `refines_pending_draft` luôn là `true` hoặc `false`):
{"intent":"chat_explain","knowledge_type":null,"knowledge_domain":null,"refines_pending_draft":false,"simulated_customer_question":null,"explanation_reply":"..."}
PROMPT;

        $userParts = [];
        if ($channelLines !== []) {
            $userParts[] = "## THÔNG TIN NGỮ CẢNH\n" . implode("\n", $channelLines);
        }
        if ($draftText !== '') {
            $userParts[] = "## BẢN NHÁP ĐANG CHỜ DUYỆT (/ok)\n{$draftText}";
        }
        if ($knowledgeText !== '') {
            $userParts[] = "## TRI THỨC LIÊN QUAN HIỆN CÓ\n{$knowledgeText}";
        }
        if ($transcriptText !== '') {
            $userParts[] = "## TRAO ĐỔI GẦN ĐÂY\n{$transcriptText}";
        }
        $userParts[] = "## TIN NHẮN MỚI CẦN XỬ LÝ\n{$input->message}";

        $schema = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'intent'                      => ['type' => 'string', 'enum' => ['simulate_consult', 'teach_or_correct', 'chat_explain']],
                'knowledge_type'              => ['type' => ['string', 'null'], 'enum' => ['qa', 'guideline', 'rule', null]],
                'knowledge_domain'            => ['type' => ['string', 'null'], 'enum' => [...KnowledgeDomain::values(), null]],
                'refines_pending_draft'       => ['type' => 'boolean'],
                'simulated_customer_question' => ['type' => ['string', 'null']],
                'explanation_reply'           => ['type' => ['string', 'null']],
            ],
            // Liệt kê đủ 100% properties trong `required` để tương thích tuyệt đối với OpenAI `strict: true`.
            'required'             => ['intent', 'knowledge_type', 'knowledge_domain', 'refines_pending_draft', 'simulated_customer_question', 'explanation_reply'],
        ];

        $response = $this->executeStructuredRaw(
            systemPrompt: $systemPrompt,
            userPrompt: implode("\n\n", $userParts),
            schema: $schema,
            operation: 'studio_natural_train_intent',
            providerKey: $input->providerKey,
            modelId: $input->modelId,
            maxTokens: 900,
        );

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $rawText = trim((string) ($response['text'] ?? ''));

        $intent = (string) ($data['intent'] ?? '');
        if (! in_array($intent, [NaturalTrainResultDto::INTENT_SIMULATE, NaturalTrainResultDto::INTENT_TEACH, NaturalTrainResultDto::INTENT_EXPLAIN], true)) {
            $intent = NaturalTrainResultDto::INTENT_EXPLAIN;
        }
        $type = in_array($data['knowledge_type'] ?? null, ['qa', 'guideline', 'rule'], true) ? (string) $data['knowledge_type'] : 'qa';
        $domain = in_array($data['knowledge_domain'] ?? null, KnowledgeDomain::values(), true) ? (string) $data['knowledge_domain'] : null;

        $explanation = trim((string) ($data['explanation_reply'] ?? ''));
        if ($explanation === '' && $rawText !== '') {
            $explanation = $rawText;
        }
        if ($explanation === '') {
            $failureKind = (string) ($response['failure_kind'] ?? '');
            $explanation = match (true) {
                $failureKind === 'validation' => 'Model AI đã phản hồi nhưng chưa đúng định dạng JSON nội bộ. Anh/chị thử nhắn lại giúp em, hoặc dùng `/list` / `/help` ạ.',
                ! empty($response['failed'])  => 'Trợ lý Trainer chưa kết nối được LLM (nhà cung cấp AI đang quá tải hoặc lỗi cấu hình). Anh/chị có thể dùng `/list` để xem tri thức hoặc `/help` xem hướng dẫn.',
                default                       => 'Hiện chưa đủ dữ kiện ngữ cảnh; anh/chị có thể nói rõ câu trả lời mẫu để em ghi nháp rồi `/ok`, hoặc dùng `/list` kiểm tra tri thức đang có ạ.',
            };
        }

        return [
            'intent'                      => $intent,
            'knowledge_type'              => $type,
            'knowledge_domain'            => $domain,
            'refines_pending_draft'       => (bool) ($data['refines_pending_draft'] ?? false),
            'simulated_customer_question' => trim((string) ($data['simulated_customer_question'] ?? '')) ?: trim($input->message),
            'explanation_reply'           => $explanation,
            'fallback_text_only'          => $data === [] && $rawText !== '',
        ];
    }

    /**
     * CHỨC NĂNG: Chắt lọc chỉ dẫn dạy thành cấu trúc Q&A / Guideline / Rule sạch sẽ.
     * INPUT: Loại, chỉ dẫn, transcript, model tùy chọn. OUTPUT: Tri thức chuẩn hóa; SIDE EFFECT: gọi CoreAi.
     * @param  list<array{role: string, text: string}>  $transcript
     * @return array{title_or_question: string, condition_text: ?string, content_or_answer: string, category: ?string, tags: list<string>}
     */
    public function extractKnowledge(
        string $type,
        string $instruction,
        array $transcript = [],
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array {
        $transcriptText = $this->formatTranscript($transcript);
        $typeDesc = match ($type) {
            'rule'      => 'Nguyên tắc hành vi bắt buộc (Rule): cần title_or_question (tên quy tắc), condition_text (điều kiện áp dụng), content_or_answer (chỉ dẫn bắt buộc).',
            'guideline' => 'Quy chuẩn kỹ thuật / Mẹo nghiệp vụ (Guideline): cần title_or_question (tiêu đề quy chuẩn), condition_text (ngữ cảnh tùy chọn), content_or_answer (nội dung hướng dẫn chi tiết).',
            default     => 'Cặp Hỏi–Đáp chuẩn (QA): cần title_or_question (câu hỏi khách hàng gom đủ ý từ ngữ cảnh), content_or_answer (câu trả lời chuẩn của shop).',
        };

        $systemPrompt = <<<PROMPT
Bạn là Trợ lý Biên tập Tri thức của hệ thống AI Studio.
Nhiệm vụ: Chuẩn hóa chỉ dẫn của Chủ shop/Nhân viên (và đoạn thảo luận ngay phía trên nếu có) thành 1 bản ghi tri thức sạch sẽ, không chứa thông tin cá nhân khách hàng.
Loại tri thức: {$typeDesc}
YÊU CẦU ĐẦU RA: Chỉ trả về DUY NHẤT 1 object JSON hợp lệ (không thêm văn bản ngoài JSON, không thêm key lạ) với ĐỦ cả 5 key (trường không có đặt `null`):
{"title_or_question":"...","condition_text":null,"content_or_answer":"...","category":"bao_gia","tags":["tu khoa 1","tu khoa 2"]}
PROMPT;

        $userPrompt = ($transcriptText !== '' ? "## NGỮ CẢNH TRAO ĐỔI TRƯỚC ĐÓ\n{$transcriptText}\n\n" : '')
            . "## NỘI DUNG DẠY\n{$instruction}";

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
            'required'             => ['title_or_question', 'condition_text', 'content_or_answer', 'category', 'tags'],
        ];

        $data = $this->callStructuredSafe($systemPrompt, $userPrompt, $schema, 'studio_train_extract', $providerKey, $modelId);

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
     * CHỨC NĂNG: Cập nhật nội dung một mục tri thức hiện có theo yêu cầu sửa mới.
     * INPUT: Mục tri thức, yêu cầu sửa và model. OUTPUT: Nội dung đã sửa; SIDE EFFECT: gọi CoreAi.
     * @return array{title_or_question: string, condition_text: ?string, content_or_answer: string}
     */
    public function rewriteExisting(
        AiAgentKnowledgeItem $item,
        string $editInstruction,
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array {
        $systemPrompt = <<<'PROMPT'
Bạn là Trợ lý Biên tập Tri thức. Người dùng muốn cập nhật lại bản ghi tri thức hiện có theo yêu cầu mới.
Hãy giữ phần hợp lý của bản ghi cũ và sửa đúng phần được yêu cầu.
YÊU CẦU ĐẦU RA: Chỉ trả về DUY NHẤT 1 object JSON hợp lệ (không thêm văn bản ngoài JSON, không thêm key lạ) với ĐỦ cả 3 key (`condition_text` để `null` nếu không có):
{"title_or_question":"...","condition_text":null,"content_or_answer":"..."}
PROMPT;

        $userPrompt = implode("\n", [
            "Bản ghi hiện tại (#{$item->id}, loại: {$item->knowledge_type}):",
            '- Tiêu đề/Câu hỏi: ' . $item->title_or_question,
            '- Điều kiện: ' . ($item->condition_text ?? '(không)'),
            '- Nội dung hiện tại: ' . $item->content_or_answer,
            '',
            'Yêu cầu sửa mới: ' . $editInstruction,
        ]);

        $schema = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'title_or_question' => ['type' => 'string'],
                'condition_text'    => ['type' => ['string', 'null']],
                'content_or_answer' => ['type' => 'string'],
            ],
            'required'             => ['title_or_question', 'condition_text', 'content_or_answer'],
        ];

        $data = $this->callStructuredSafe($systemPrompt, $userPrompt, $schema, 'studio_train_rewrite', $providerKey, $modelId);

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

    /** INPUT: Prompt, schema, operation và model. OUTPUT: JSON hoặc mảng rỗng; SIDE EFFECT: gọi CoreAi tầng Fast.
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    protected function callStructuredSafe(
        string $systemPrompt,
        string $userPrompt,
        array $schema,
        string $operation,
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array {
        $result = $this->executeStructuredRaw($systemPrompt, $userPrompt, $schema, $operation, $providerKey, $modelId);

        return is_array($result['data'] ?? null) ? $result['data'] : [];
    }

    /**
     * CHỨC NĂNG: Gọi `CoreAiGatewayContract::executeStructured()` có dự phòng fallback về tầng Fast của CoreAi
     * khi model chỉ định lỗi và phân biệt rõ lỗi định dạng JSON (`validation`) với lỗi kết nối (`gateway`).
     * INPUT: Prompt, schema, operation, model, giới hạn token. OUTPUT: JSON/text hoặc trạng thái lỗi; SIDE EFFECT: gọi CoreAi.
     * @param  array<string, mixed>  $schema
     * @return array{data: array<string, mixed>, text: string, failed: bool, failure_kind: ?string}
     */
    protected function executeStructuredRaw(
        string $systemPrompt,
        string $userPrompt,
        array $schema,
        string $operation,
        ?string $providerKey = null,
        ?string $modelId = null,
        int $maxTokens = 1000,
    ): array {
        $targets = [['provider_key' => $providerKey, 'model_id' => $modelId]];
        if ($providerKey !== null || $modelId !== null) {
            $targets[] = ['provider_key' => null, 'model_id' => null];
        }
        $lastError = null;
        foreach ($targets as $target) {
            try {
                $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
                    messages: [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                    schema: $schema,
                    options: ['temperature' => 0.2, 'max_tokens' => $maxTokens],
                    providerKey: $target['provider_key'],
                    modelId: $target['model_id'],
                    module: 'aiagentstudio',
                    operation: $operation,
                    tier: AiModelTier::Fast,
                ));

                return [
                    'data'         => is_array($response->data) ? $response->data : [],
                    'text'         => (string) $response->text,
                    'failed'       => false,
                    'failure_kind' => null,
                ];
            } catch (Throwable $e) {
                $lastError = $e;
            }
        }

        $failureKind = $lastError instanceof AiValidationException ? 'validation' : 'gateway';
        Log::warning('StudioKnowledgeExtractor structured call failed', [
            'operation'    => $operation,
            'provider_key' => $providerKey,
            'model_id'     => $modelId,
            'failure_kind' => $failureKind,
            'error'        => $lastError?->getMessage(),
        ]);

        return [
            'data'         => [],
            'text'         => '',
            'failed'       => true,
            'failure_kind' => $failureKind,
        ];
    }

    /** INPUT: Loại và chỉ dẫn thô. OUTPUT: Tri thức dự phòng cục bộ khi AI lỗi.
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

    /** INPUT: Danh sách lượt trao đổi. OUTPUT: Văn bản transcript không có dòng rỗng.
     * @param  list<array{role: string, text: string}>  $transcript
     */
    protected function formatTranscript(array $transcript): string
    {
        if ($transcript === []) {
            return '';
        }

        $lines = [];
        foreach ($transcript as $entry) {
            $text = trim((string) ($entry['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $role = trim((string) ($entry['role'] ?? 'Người dùng')) ?: 'Người dùng';
            $lines[] = "- [{$role}]: {$text}";
        }

        return implode("\n", $lines);
    }

    /** INPUT: Các mục tri thức liên quan. OUTPUT: Gợi ý rút gọn đưa vào prompt.
     * @param  list<array<string, mixed>>  $items
     */
    protected function formatKnowledgeHints(array $items): string
    {
        if ($items === []) {
            return '';
        }

        $lines = [];
        foreach ($items as $row) {
            $id = $row['id'] ?? '?';
            $domain = $row['knowledge_domain'] ?? '';
            $type = $row['knowledge_type'] ?? '';
            $q = Str::limit((string) ($row['title_or_question'] ?? ''), 120, '...');
            $a = Str::limit((string) ($row['content_or_answer'] ?? ''), 220, '...');
            $lines[] = "- #{$id} [{$domain} · {$type}] {$q} => {$a}";
        }

        return implode("\n", $lines);
    }

    /** INPUT: Nháp tùy chọn. OUTPUT: Văn bản mô tả nháp hoặc chuỗi rỗng. */
    protected function formatPendingDraft(?AiAgentKnowledgeItem $draft): string
    {
        if ($draft === null) {
            return '';
        }

        return implode("\n", [
            "- ID nháp: #{$draft->id} ({$draft->knowledge_domain} · {$draft->knowledge_type})",
            "- Câu hỏi / Tiêu đề: {$draft->title_or_question}",
            '- Điều kiện: ' . ($draft->condition_text ?: '(không)'),
            "- Nội dung chuẩn: {$draft->content_or_answer}",
        ]);
    }
}
