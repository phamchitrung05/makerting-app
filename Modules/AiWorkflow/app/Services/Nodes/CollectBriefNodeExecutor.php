<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\Core\Contracts\WritingStyleProviderContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Collect Brief Node` (`collect_brief`).
 * =====================================================================
 *
 * Node trọng tâm cho tư vấn bán hàng chủ động:
 * - Gửi `current_slots`, `missing_required_slots` và tin nhắn khách lên LLM
 *   (kèm `WritingProfile` qua `WritingStyleProviderContract`).
 * - LLM trả JSON `{ extracted_slots, intent, reply_text }`.
 * - **PHP Gate kỷ luật 100%:** lọc giá trị rỗng/ảo giác (`"chưa rõ"`, `"null"`),
 *   ép kiểu an toàn, tự tính lại `missing_required_slots`:
 *   + Còn thiếu slot bắt buộc -> gửi `reply_text`, neo `waiting_input` tại chính
 *     node hiện tại kèm đồng hồ `timeout_seconds`.
 *   + Đã đủ toàn bộ slot bắt buộc -> trả ngay cổng `complete` để `WorkflowGraphRunner`
 *     trượt thẳng sang ô Tra kho / Báo giá trong cùng 1 lượt chạy!
 * =====================================================================
 */
class CollectBriefNodeExecutor extends AbstractWorkflowNodeExecutor
{
    private const JUNK_PLACEHOLDERS = [
        'null',
        'undefined',
        'n/a',
        'na',
        'none',
        'unknown',
        'chưa rõ',
        'chua ro',
        'chưa biết',
        'chua biet',
        'chưa có',
        'chua co',
        '?',
    ];

    public function __construct(
        private readonly CoreAiGatewayContract $aiGateway,
    ) {}

    public function type(): string
    {
        return WorkflowNodeType::CollectBrief->value;
    }

    public function executionMode(): string
    {
        return 'pause';
    }

    public function pausesExecution(array $data = []): bool
    {
        return true;
    }

    public function defaultData(): array
    {
        return [
            'slots'                  => [],
            'max_questions_per_turn' => 2,
            'timeout_seconds'        => 7200,
        ];
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'slots', 'type' => 'slots_list', 'label' => 'Danh sách thông số cần thu thập', 'required' => true],
            ['key' => 'max_questions_per_turn', 'type' => 'number', 'label' => 'Số câu hỏi tối đa mỗi lượt'],
            ['key' => 'writing_profile_id', 'type' => 'writing_profile_picker', 'label' => 'Hồ sơ văn phong'],
            ['key' => 'timeout_seconds', 'type' => 'number', 'label' => 'Thời gian chờ phản hồi (giây)'],
            ['key' => 'instruction', 'type' => 'textarea', 'label' => 'Hướng dẫn hỏi ngữ cảnh'],
        ];
    }

    public function validateData(array $data, bool $strict): array
    {
        if (! $strict) {
            return [];
        }

        $slots = $data['slots'] ?? [];
        if (! is_array($slots) || $slots === []) {
            return [['code' => 'missing_brief_slots', 'message' => 'Node gom thông số cần khai báo ít nhất 1 trường (`slots`).']];
        }

        $errors = [];
        foreach ($slots as $idx => $slot) {
            $slotKey = is_array($slot) ? trim((string) ($slot['key'] ?? '')) : '';
            if ($slotKey === '') {
                $errors[] = ['code' => 'invalid_brief_slot', 'message' => 'Slot thứ ' . ($idx + 1) . ' thiếu mã `key`.'];
            }
        }

        return $errors;
    }

    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $slotSpecs = $this->normalizeSlotSpecs($data['slots'] ?? []);
        $currentSlots = is_array($state['slots'] ?? null) ? $state['slots'] : [];
        $message = trim((string) ($input->messageText ?? ''));
        $isResuming = (bool) ($context['is_resuming_current_node'] ?? false);

        if ($slotSpecs === []) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'complete',
                statePatch: ['slots' => $currentSlots],
                output: ['completed_slots' => $currentSlots, 'skipped' => 'no_slots_configured'],
            );
        }

        // Nếu vào node lần đầu mà không có tin nhắn mới và các slot bắt buộc đã có sẵn từ bước trước -> qua thẳng!
        $initialMissing = $this->computeMissingRequiredKeys($slotSpecs, $currentSlots);
        if (! $isResuming && $message === '' && $initialMissing === []) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'complete',
                statePatch: ['slots' => $currentSlots],
                output: ['completed_slots' => $currentSlots, 'fast_forwarded' => true],
            );
        }

        $maxQuestions = max(1, min(4, (int) ($data['max_questions_per_turn'] ?? 2)));
        $timeoutSeconds = array_key_exists('timeout_seconds', $data)
            ? ((int) $data['timeout_seconds'] > 0 ? (int) $data['timeout_seconds'] : null)
            : (int) config('aiworkflow.default_timeout_seconds', 7200);

        $writingProfileId = $this->resolveWritingProfileId($data, $input);

        try {
            $llmResult = $this->extractAndComposeWithLlm(
                slotSpecs: $slotSpecs,
                currentSlots: $currentSlots,
                missingKeys: $initialMissing,
                message: $message,
                maxQuestions: $maxQuestions,
                writingProfileId: $writingProfileId,
                customInstruction: isset($data['instruction']) ? (string) $data['instruction'] : null,
                providerKey: isset($data['provider_key']) && $data['provider_key'] !== '' ? (string) $data['provider_key'] : null,
                modelId: isset($data['model_id']) && $data['model_id'] !== '' ? (string) $data['model_id'] : null,
            );
        } catch (Throwable $e) {
            return WorkflowStepResultDto::failed('Lỗi trích xuất thông số CollectBrief: ' . $e->getMessage());
        }

        // --- PHP GATE: Chỉ nhận giá trị hợp lệ, không cho LLM tự bịa hay nhảy cóc ---
        [$mergedSlots, $appliedExtractions] = $this->mergeExtractedSlots($slotSpecs, $currentSlots, $llmResult['extracted_slots']);

        if ($llmResult['intent'] === 'escalate_human') {
            $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];
            $reply = $llmResult['reply_text'] !== '' ? $llmResult['reply_text'] : null;

            if (in_array('escalate', $wiredHandles, true)) {
                return WorkflowStepResultDto::succeeded(
                    nextHandle: 'escalate',
                    statePatch: ['slots' => $mergedSlots],
                    output: ['intent' => 'escalate_human', 'extracted_slots' => $appliedExtractions],
                    replyText: $reply,
                    aiExecutionId: $llmResult['ai_run_id'],
                );
            }

            return WorkflowStepResultDto::succeeded(
                nextHandle: null,
                statePatch: [
                    'slots'            => $mergedSlots,
                    '_terminal_status' => WorkflowRunStatus::Escalated->value,
                    'escalate_reason'  => 'Khách yêu cầu gặp nhân viên hoặc khiếu nại trong bước gom thông số.',
                ],
                output: ['intent' => 'escalate_human', 'extracted_slots' => $appliedExtractions],
                replyText: $reply,
                aiExecutionId: $llmResult['ai_run_id'],
            );
        }

        $remainingMissing = $this->computeMissingRequiredKeys($slotSpecs, $mergedSlots);

        if ($remainingMissing !== []) {
            $replyText = $llmResult['reply_text'] !== ''
                ? $llmResult['reply_text']
                : $this->buildFallbackQuestion($slotSpecs, $remainingMissing, $maxQuestions);

            return WorkflowStepResultDto::paused(
                pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT,
                statePatch: ['slots' => $mergedSlots],
                missingSlots: $remainingMissing,
                output: [
                    'extracted_slots' => $appliedExtractions,
                    'current_slots'   => $mergedSlots,
                    'missing_slots'   => $remainingMissing,
                ],
                replyText: $replyText,
                timeoutSeconds: $timeoutSeconds,
                timeoutHandle: 'timeout',
                aiExecutionId: $llmResult['ai_run_id'],
            );
        }

        $ackReply = ((bool) ($data['send_ack_on_complete'] ?? false) && $llmResult['reply_text'] !== '')
            ? $llmResult['reply_text']
            : null;

        return WorkflowStepResultDto::succeeded(
            nextHandle: 'complete',
            statePatch: ['slots' => $mergedSlots],
            output: [
                'extracted_slots' => $appliedExtractions,
                'completed_slots' => $mergedSlots,
                'missing_slots'   => [],
            ],
            replyText: $ackReply,
            aiExecutionId: $llmResult['ai_run_id'],
        );
    }

    /**
     * @param  array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>  $slotSpecs
     * @param  array<string, mixed>  $currentSlots
     * @param  list<string>  $missingKeys
     * @return array{extracted_slots: array<string, mixed>, intent: string, reply_text: string, ai_run_id: ?string}
     */
    private function extractAndComposeWithLlm(
        array $slotSpecs,
        array $currentSlots,
        array $missingKeys,
        string $message,
        int $maxQuestions,
        ?int $writingProfileId,
        ?string $customInstruction,
        ?string $providerKey,
        ?string $modelId,
    ): array {
        $slotProperties = [];
        $slotDescriptions = [];

        foreach ($slotSpecs as $key => $spec) {
            $jsonType = match ($spec['type']) {
                'integer', 'int' => ['integer', 'null'],
                'number', 'float' => ['number', 'null'],
                'boolean', 'bool' => ['boolean', 'null'],
                default => ['string', 'null'],
            };

            $prop = [
                'type'        => $jsonType,
                'description' => $spec['label'] . ($spec['hint'] !== '' ? " ({$spec['hint']})" : ''),
            ];
            if ($spec['enum'] !== []) {
                $prop['enum'] = array_merge($spec['enum'], [null]);
            }
            $slotProperties[$key] = $prop;

            $reqBadge = $spec['required'] ? '[BẮT BUỘC]' : '[Tùy chọn]';
            $hintPart = $spec['hint'] !== '' ? " — Gợi ý hỏi: {$spec['hint']}" : '';
            $slotDescriptions[] = "- `{$key}` ({$spec['label']}) {$reqBadge}{$hintPart}";
        }

        $schema = [
            'type'       => 'object',
            'properties' => [
                'extracted_slots' => [
                    'type'                 => 'object',
                    'properties'           => $slotProperties,
                    'additionalProperties' => false,
                ],
                'intent' => [
                    'type' => 'string',
                    'enum' => ['provide_info', 'escalate_human'],
                ],
                'reply_text' => [
                    'type'        => 'string',
                    'description' => 'Câu trả lời tự nhiên gửi khách hàng nếu vẫn còn thiếu thông số (để chuỗi rỗng "" nếu đã gom đủ toàn bộ thông số bắt buộc).',
                ],
            ],
            'required'             => ['extracted_slots', 'intent', 'reply_text'],
            'additionalProperties' => false,
        ];

        $systemParts = [
            'Bạn là nhân viên tư vấn đang thu thập thông số đặt hàng qua tin nhắn chat.',
            "QUY TẮC BÓC TÁCH DỮ LIỆU (`extracted_slots`):\n"
            . "- Chỉ điền giá trị mà khách hàng THỰC SỰ NÊU RÕ hoặc CẬP NHẬT trong tin nhắn mới.\n"
            . "- Trường nào khách chưa nói tới: BẮT BUỘC trả `null` (TUYỆT ĐỐI KHÔNG tự đoán, không điền \"chưa rõ\" hay \"N/A\").\n"
            . '- Nếu khách khiếu nại, yêu cầu gặp nhân viên thật hoặc đòi đàm phán chiết khấu sỉ đặc biệt: đặt `intent = "escalate_human"`; ngược lại đặt `intent = "provide_info"`.',
            "QUY TẮC HỎI THÔNG SỐ CÒN THIẾU (`reply_text`):\n"
            . "- Nếu sau khi cộng gộp tin nhắn mới vẫn còn thiếu trường `[BẮT BUỘC]`, hãy viết `reply_text` ngắn gọn kiểu chat Zalo/Messenger hỏi TỐI ĐA {$maxQuestions} trường còn thiếu (ưu tiên từ trên xuống, KHÔNG hỏi lại trường đã có).\n"
            . "- Giữ đúng 1 cặp đại từ xưng hô chuẩn tiếng Việt (`mình ↔ bạn` hoặc `em ↔ anh/chị`), tuyệt đối KHÔNG ghép lệch `em ↔ bạn`.\n"
            . '- Nếu tin nhắn mới đã giúp điền ĐỦ tất cả trường `[BẮT BUỘC]`, có thể để `reply_text = ""` để hệ thống chuyển ngay sang bước tra giá.',
            "DANH SÁCH TRƯỜNG CẦN THU THẬP:\n" . implode("\n", $slotDescriptions),
        ];

        if ($writingProfileId !== null && app()->bound(WritingStyleProviderContract::class)) {
            $stylePrompt = app(WritingStyleProviderContract::class)->renderPromptSection($writingProfileId);
            if ($stylePrompt !== null && trim($stylePrompt) !== '') {
                $systemParts[] = $stylePrompt;
            }
        }

        if ($customInstruction !== null && trim($customInstruction) !== '') {
            $systemParts[] = "HƯỚNG DẪN NGHIỆP VỤ BỔ SUNG:\n" . trim($customInstruction);
        }

        $userPrompt = implode("\n\n", [
            'Thông số đã ghi nhận trước đó: ' . json_encode($currentSlots, JSON_UNESCAPED_UNICODE),
            'Các trường bắt buộc đang thiếu trước lượt này: ' . json_encode($missingKeys, JSON_UNESCAPED_UNICODE),
            "Tin nhắn mới của khách hàng:\n\"\"\"\n" . ($message !== '' ? $message : '[Khởi tạo bước hỏi thông số]') . "\n\"\"\"",
        ]);

        $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
            messages: [
                ['role' => 'system', 'content' => implode("\n\n", $systemParts)],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            schema: $schema,
            options: ['temperature' => 0.3, 'max_tokens' => 600],
            providerKey: $providerKey,
            modelId: $modelId,
            module: 'aiworkflow',
            operation: 'workflow.collect_brief',
        ));

        $aiRunId = method_exists($this->aiGateway, 'lastRun') ? $this->aiGateway->lastRun()?->id : null;
        $parsed = is_array($response->data) ? $response->data : (json_decode($response->text, true) ?: []);

        $extracted = is_array($parsed['extracted_slots'] ?? null) ? $parsed['extracted_slots'] : [];
        $intent = ($parsed['intent'] ?? 'provide_info') === 'escalate_human' ? 'escalate_human' : 'provide_info';
        $replyText = trim((string) ($parsed['reply_text'] ?? ''));

        return [
            'extracted_slots' => $extracted,
            'intent'          => $intent,
            'reply_text'      => $replyText,
            'ai_run_id'       => $aiRunId,
        ];
    }

    /**
     * @return array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>
     */
    private function normalizeSlotSpecs(mixed $rawSlots): array
    {
        if (! is_array($rawSlots)) {
            return [];
        }

        $specs = [];
        foreach ($rawSlots as $slot) {
            if (! is_array($slot)) {
                continue;
            }
            $key = trim((string) ($slot['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            $enum = is_array($slot['enum'] ?? null)
                ? array_values(array_filter(array_map('strval', $slot['enum']), static fn (string $v): bool => trim($v) !== ''))
                : [];

            $specs[$key] = [
                'key'      => $key,
                'label'    => trim((string) ($slot['label'] ?? $key)),
                'type'     => strtolower(trim((string) ($slot['type'] ?? 'string'))),
                'required' => array_key_exists('required', $slot) ? (bool) $slot['required'] : true,
                'hint'     => trim((string) ($slot['hint'] ?? '')),
                'enum'     => $enum,
            ];
        }

        return $specs;
    }

    /**
     * @param  array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>  $slotSpecs
     * @param  array<string, mixed>  $currentSlots
     * @param  array<string, mixed>  $extracted
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function mergeExtractedSlots(array $slotSpecs, array $currentSlots, array $extracted): array
    {
        $merged = $currentSlots;
        $applied = [];

        foreach ($slotSpecs as $key => $spec) {
            if (! array_key_exists($key, $extracted)) {
                continue;
            }

            $coerced = $this->sanitizeAndCoerceSlotValue($extracted[$key], $spec['type'], $spec['enum']);
            if ($coerced !== null) {
                $merged[$key] = $coerced;
                $applied[$key] = $coerced;
            }
        }

        return [$merged, $applied];
    }

    /**
     * @param  list<string>  $enum
     */
    private function sanitizeAndCoerceSlotValue(mixed $raw, string $type, array $enum): mixed
    {
        if ($raw === null || is_array($raw) || is_object($raw)) {
            return null;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || in_array(mb_strtolower($trimmed), self::JUNK_PLACEHOLDERS, true)) {
                return null;
            }
            $raw = $trimmed;
        }

        $value = match ($type) {
            'integer', 'int' => is_numeric($raw) ? (int) $raw : null,
            'number', 'float' => is_numeric($raw) ? (float) $raw : null,
            'boolean', 'bool' => is_bool($raw) ? $raw : filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            default => (string) $raw,
        };

        if ($value === null) {
            return null;
        }

        if ($enum !== [] && is_string($value) && ! in_array($value, $enum, true)) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>  $slotSpecs
     * @param  array<string, mixed>  $slots
     * @return list<string>
     */
    private function computeMissingRequiredKeys(array $slotSpecs, array $slots): array
    {
        $missing = [];
        foreach ($slotSpecs as $key => $spec) {
            if (! $spec['required']) {
                continue;
            }

            if (! array_key_exists($key, $slots) || $slots[$key] === null) {
                $missing[] = $key;
                continue;
            }

            if (is_string($slots[$key]) && trim($slots[$key]) === '') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>  $slotSpecs
     * @param  list<string>  $missingKeys
     */
    private function buildFallbackQuestion(array $slotSpecs, array $missingKeys, int $maxQuestions): string
    {
        $picked = array_slice($missingKeys, 0, $maxQuestions);
        $labels = array_map(static fn (string $k): string => mb_strtolower($slotSpecs[$k]['label'] ?? $k), $picked);

        return 'Dạ anh/chị cho em xin thêm thông tin ' . implode(' và ', $labels) . ' để em tư vấn chuẩn nhất cho mình ạ?';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveWritingProfileId(array $data, WorkflowDispatchInputDto $input): ?int
    {
        $raw = $data['writing_profile_id'] ?? ($input->payload['writing_profile_id'] ?? null);

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }
}
