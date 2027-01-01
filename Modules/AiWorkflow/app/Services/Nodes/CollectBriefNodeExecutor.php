<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Illuminate\Support\Str;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractFlowPauseNode;
use Modules\AiWorkflow\Services\Nodes\Support\BriefSlotGate;
use Modules\AiWorkflow\Services\Nodes\Support\ChannelPersonaPromptResolver;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\Enums\AiModelTier;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Collect Brief Node` (`collect_brief`).
 * =====================================================================
 *
 * Kết hợp **Tính cách Agent kênh + Lịch sử cuốn chiếu + Kho Tri thức** với
 * **PHP Gate kỷ luật 100%** (`BriefSlotGate`):
 * - Kế thừa tên nhân vật (`ai_persona_name`), tính cách (`system_prompt`),
 *   `WritingProfile` và ngữ cảnh chat gần nhất của đúng Agent gắn kênh (Hoa/Hùng).
 * - Nếu khách hỏi ngược thắc mắc phụ (vd khác nhau giữa PP & PET) và bật
 *   `answer_side_questions`: tra nhanh top 3 mục Kho Tri thức để giải đáp
 *   ngắn 1–2 câu rồi hỏi nốt thông số thiếu.
 * - PHP Gate kiểm tra đủ toàn bộ `required` mới cho qua cổng `complete`!
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), type(), defaultData(), configSchema().
 * - allowedSourceHandles(), validateData(), execute(), extractAndComposeWithLlm().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
class CollectBriefNodeExecutor extends AbstractFlowPauseNode
{
    private readonly BriefSlotGate $slotGate;

    private readonly ChannelPersonaPromptResolver $personaResolver;

    /** INPUT: Các dịch vụ phụ thuộc và tùy chọn. OUTPUT: Đối tượng sẵn sàng thực thi. */
    public function __construct(
        private readonly CoreAiGatewayContract $aiGateway,
        ?BriefSlotGate $slotGate = null,
        ?ChannelPersonaPromptResolver $personaResolver = null,
    ) {
        $this->slotGate = $slotGate ?? new BriefSlotGate();
        $this->personaResolver = $personaResolver ?? new ChannelPersonaPromptResolver();
    }

    /** INPUT: Không có. OUTPUT: Mã node ổn định lưu trong graph_json. */
    public function type(): string
    {
        return WorkflowNodeType::CollectBrief->value;
    }

    /** INPUT: Không có. OUTPUT: Cấu hình mặc định để tạo node mới. */
    public function defaultData(): array
    {
        return [
            'slots'                   => [],
            'max_questions_per_turn'  => 2,
            'timeout_seconds'         => 7200,
            'inherit_channel_persona' => true,
            'answer_side_questions'   => true,
        ];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [
            ['key' => 'slots', 'type' => 'slots_list', 'label' => 'Danh sách thông số cần thu thập', 'required' => true],
            ['key' => 'max_questions_per_turn', 'type' => 'number', 'label' => 'Số câu hỏi tối đa mỗi lượt'],
            ['key' => 'writing_profile_id', 'type' => 'writing_profile_picker', 'label' => 'Hồ sơ văn phong'],
            ['key' => 'inherit_channel_persona', 'type' => 'boolean', 'label' => 'Kế thừa tính cách & tên Agent kênh'],
            ['key' => 'answer_side_questions', 'type' => 'boolean', 'label' => 'Trả lời thắc mắc phụ từ Kho Tri thức'],
            ['key' => 'timeout_seconds', 'type' => 'number', 'label' => 'Thời gian chờ phản hồi (giây)'],
            ['key' => 'instruction', 'type' => 'textarea', 'label' => 'Hướng dẫn hỏi ngữ cảnh'],
        ];
    }

    /** INPUT: Cấu hình node. OUTPUT: Các cổng nguồn được phép nối. */
    public function allowedSourceHandles(array $data = []): array
    {
        return ['complete', 'deferred', 'timeout', 'escalate'];
    }

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Danh sách lỗi cấu hình. */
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

    /** INPUT: Node, state, sự kiện và ngữ cảnh. OUTPUT: DTO kết quả; SIDE EFFECT: thực thi bước Workflow. */
    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $slotSpecs = $this->slotGate->normalizeSlotSpecs($data['slots'] ?? []);
        $currentSlots = is_array($state['slots'] ?? null) ? $state['slots'] : [];
        $currentSlotsMeta = is_array($state[WorkflowRunStateManager::KEY_SLOTS_META] ?? null)
            ? $state[WorkflowRunStateManager::KEY_SLOTS_META]
            : [];
        $message = trim((string) ($input->messageText ?? ''));
        $isResuming = (bool) ($context['is_resuming_current_node'] ?? false);
        if ($slotSpecs === []) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'complete',
                statePatch: ['slots' => $currentSlots],
                output: ['completed_slots' => $currentSlots, 'skipped' => 'no_slots_configured'],
            );
        }
        $initialMissing = $this->slotGate->computeMissingRequiredKeys($slotSpecs, $currentSlots, $currentSlotsMeta);
        if (! $isResuming && $message === '' && $initialMissing === []) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'complete',
                statePatch: ['slots' => $currentSlots],
                output: ['completed_slots' => $currentSlots, 'fast_forwarded' => true],
            );
        }
        $unconfirmedInferred = $this->slotGate->computeUnconfirmedInferredKeys($slotSpecs, $currentSlots, $currentSlotsMeta);

        $maxQuestions = max(1, min(4, (int) ($data['max_questions_per_turn'] ?? 2)));
        $timeoutSeconds = $this->resolveTimeoutSeconds($data, default: (int) config('aiworkflow.default_timeout_seconds', 7200));

        $inheritPersona = array_key_exists('inherit_channel_persona', $data) ? (bool) $data['inherit_channel_persona'] : true;
        $answerSideQuestions = array_key_exists('answer_side_questions', $data) ? (bool) $data['answer_side_questions'] : true;

        $agentCode = $inheritPersona ? $this->personaResolver->resolveChannelAgentCode($state, $input) : null;
        $channelAgent = $inheritPersona ? $this->personaResolver->resolveAgentRecord($agentCode) : null;
        $personaName = $inheritPersona ? $this->personaResolver->resolvePersonaName($state, $input, $channelAgent) : null;
        $writingProfileId = $this->personaResolver->resolveWritingProfileId($data, $state, $input, $channelAgent);
        $personaSection = $this->personaResolver->buildPersonaSystemSection($inheritPersona ? $channelAgent : null, $personaName, $writingProfileId);
        $compactHistory = $this->personaResolver->extractConversationContext($input, compact: true);
        $knowledgeHits = $answerSideQuestions ? $this->personaResolver->searchRelevantKnowledge($channelAgent, $message, 3) : [];

        $isOwnerSummon = (bool) ($input->payload['is_owner_summon'] ?? false);

        try {
            $llmResult = $this->extractAndComposeWithLlm(
                slotSpecs: $slotSpecs,
                currentSlots: $currentSlots,
                missingKeys: $initialMissing,
                unconfirmedInferred: $unconfirmedInferred,
                message: $message,
                maxQuestions: $maxQuestions,
                personaSection: $personaSection,
                compactHistory: $compactHistory,
                knowledgeHits: $knowledgeHits,
                customInstruction: isset($data['instruction']) ? (string) $data['instruction'] : null,
                providerKey: isset($data['provider_key']) && $data['provider_key'] !== '' ? (string) $data['provider_key'] : null,
                modelId: isset($data['model_id']) && $data['model_id'] !== '' ? (string) $data['model_id'] : null,
                isOwnerSummon: $isOwnerSummon,
            );
        } catch (Throwable $e) {
            if ($this->shouldPropagateTransientAiError($e, $input)) {
                throw $e;
            }

            return WorkflowStepResultDto::failed('Lỗi trích xuất thông số CollectBrief: ' . $e->getMessage());
        }

        [$mergedSlots, $appliedExtractions] = $this->slotGate->mergeExtractedSlots($slotSpecs, $currentSlots, $llmResult['extracted_slots']);

        $inferredKeys = $llmResult['inferred_slots'];
        $slotsMetaPatch = [];
        foreach (array_keys($appliedExtractions) as $appliedKey) {
            $slotsMetaPatch[$appliedKey] = [
                'status' => in_array($appliedKey, $inferredKeys, true)
                    ? WorkflowRunStateManager::SLOT_STATUS_INFERRED
                    : WorkflowRunStateManager::SLOT_STATUS_CONFIRMED,
                'source' => in_array($appliedKey, $inferredKeys, true) ? 'llm_inferred' : 'customer_message',
            ];
        }
        $mergedSlotsMeta = array_merge($currentSlotsMeta, $slotsMetaPatch);

        $intent = $llmResult['intent'];
        if ($intent === 'provide_info' && $appliedExtractions === [] && $this->slotGate->isExplicitOptOutPhrase($message)) {
            $intent = 'defer_or_opt_out';
        }

        $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];

        if ($intent === 'escalate_human') {
            $reply = $llmResult['reply_text'] !== '' ? $llmResult['reply_text'] : null;
            $escOut = ['intent' => 'escalate_human', 'extracted_slots' => $appliedExtractions, 'persona_agent_code' => $agentCode];

            return in_array('escalate', $wiredHandles, true)
                ? WorkflowStepResultDto::succeeded(nextHandle: 'escalate', statePatch: ['slots' => $mergedSlots, 'slots_meta' => $slotsMetaPatch], output: $escOut, replyText: $reply, aiExecutionId: $llmResult['ai_run_id'])
                : WorkflowStepResultDto::succeeded(nextHandle: null, statePatch: ['slots' => $mergedSlots, 'slots_meta' => $slotsMetaPatch, '_terminal_status' => WorkflowRunStatus::Escalated->value, 'escalate_reason' => 'Khách yêu cầu gặp nhân viên hoặc khiếu nại trong bước gom thông số.'], output: $escOut, replyText: $reply, aiExecutionId: $llmResult['ai_run_id']);
        }

        $remainingMissing = $this->slotGate->computeMissingRequiredKeys($slotSpecs, $mergedSlots, $mergedSlotsMeta);

        $deferReply = $llmResult['reply_text'] !== ''
            ? $llmResult['reply_text']
            : 'Dạ vâng ạ, anh/chị cứ tham khảo thoải mái nhé. Khi nào cần hỗ trợ thêm thì nhắn lại em nha!';
        if ($intent === 'defer_or_opt_out') {
            $deferPatch = [
                'slots'                                         => $mergedSlots,
                'slots_meta'                                    => $slotsMetaPatch,
                WorkflowRunStateManager::KEY_FOLLOWUP_OPTED_OUT => true,
                'followup_opt_out_reason'                       => Str::limit($message, 200, ''),
            ];
            $deferOutput = [
                'intent'             => 'defer_or_opt_out',
                'followup_opted_out' => true,
                'extracted_slots'    => $appliedExtractions,
                'missing_slots'      => $remainingMissing,
                'persona_agent_code' => $agentCode,
            ];

            return in_array('deferred', $wiredHandles, true)
                ? WorkflowStepResultDto::succeeded(nextHandle: 'deferred', statePatch: $deferPatch, output: $deferOutput, replyText: $deferReply, aiExecutionId: $llmResult['ai_run_id'])
                : WorkflowStepResultDto::paused(pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT, statePatch: $deferPatch, missingSlots: $remainingMissing, output: $deferOutput, replyText: $deferReply, timeoutSeconds: null, aiExecutionId: $llmResult['ai_run_id']);
        }

        $baseStatePatch = [
            'slots'      => $mergedSlots,
            'slots_meta' => $slotsMetaPatch,
        ];
        if ($appliedExtractions !== []) {
            $baseStatePatch[WorkflowRunStateManager::KEY_FOLLOWUP_OPTED_OUT] = false;
        }

        if ($remainingMissing !== []) {
            $replyText = $llmResult['reply_text'] !== ''
                ? $llmResult['reply_text']
                : $this->slotGate->buildFallbackQuestion($slotSpecs, $remainingMissing, $maxQuestions);

            return WorkflowStepResultDto::paused(
                pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT,
                statePatch: $baseStatePatch,
                missingSlots: $remainingMissing,
                output: [
                    'extracted_slots'    => $appliedExtractions,
                    'current_slots'      => $mergedSlots,
                    'missing_slots'      => $remainingMissing,
                    'persona_agent_code' => $agentCode,
                    'persona_name'       => $personaName,
                    'knowledge_used'     => count($knowledgeHits),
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
            statePatch: $baseStatePatch,
            output: [
                'extracted_slots'    => $appliedExtractions,
                'completed_slots'    => $mergedSlots,
                'missing_slots'      => [],
                'persona_agent_code' => $agentCode,
            ],
            replyText: $ackReply,
            aiExecutionId: $llmResult['ai_run_id'],
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $slotSpecs
     * @param  array<string, mixed>  $currentSlots
     * @param  list<string>  $missingKeys
     * @param  list<string>  $unconfirmedInferred
     * @param  list<array{title: string, content: string}>  $knowledgeHits
     * @return array{extracted_slots: array<string, mixed>, inferred_slots: list<string>, intent: string, reply_text: string, ai_run_id: ?string}
     * INPUT: Slot, ngữ cảnh và tùy chọn AI. OUTPUT: Thông số/câu hỏi; SIDE EFFECT: gọi tầng Fast; EXCEPTION: lỗi AI.
     */
    private function extractAndComposeWithLlm(
        array $slotSpecs,
        array $currentSlots,
        array $missingKeys,
        array $unconfirmedInferred,
        string $message,
        int $maxQuestions,
        ?string $personaSection,
        ?string $compactHistory,
        array $knowledgeHits,
        ?string $customInstruction,
        ?string $providerKey,
        ?string $modelId,
        bool $isOwnerSummon = false,
    ): array {
        $slotProperties = [];
        $slotDescriptions = [];

        foreach ($slotSpecs as $key => $spec) {
            $jsonType = match ($spec['type']) {
                'integer', 'int'  => ['integer', 'null'],
                'number', 'float' => ['number', 'null'],
                'boolean', 'bool' => ['boolean', 'null'],
                default           => ['string', 'null'],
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
                    'required'             => array_keys($slotProperties),
                    'additionalProperties' => false,
                ],
                'inferred_slots' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'description' => 'Danh sách tên khóa slot chỉ suy đoán từ ảnh/ngữ cảnh (không do khách nói thẳng).',
                ],
                'intent' => [
                    'type' => 'string',
                    'enum' => ['provide_info', 'defer_or_opt_out', 'escalate_human'],
                ],
                'reply_text' => [
                    'type'        => 'string',
                    'description' => 'Câu trả lời tự nhiên gửi khách hàng nếu vẫn còn thiếu thông số hoặc đáp lịch sự khi khách xin suy nghĩ.',
                ],
            ],
            'required'             => ['extracted_slots', 'inferred_slots', 'intent', 'reply_text'],
            'additionalProperties' => false,
        ];

        $systemParts = [
            'Bạn là nhân viên tư vấn đang thu thập thông số đặt hàng qua tin nhắn chat.',
            "QUY TẮC BÓC TÁCH DỮ LIỆU (`extracted_slots`) & Ý ĐỊNH (`intent`):\n"
            . "- Nguồn thông số hợp lệ bao gồm CẢ tin nhắn của Khách hàng lẫn tin nhắn của **Chủ shop / Nhân viên bổ sung thông số thay cho khách** (có nhãn `[Chủ shop / Nhân viên...]` hoặc xuất hiện trong lịch sử ô chat gần đây). Khi Chủ shop / Nhân viên cung cấp chất liệu, kích thước, số lượng, giá, SĐT hoặc bảo 'lên đơn nháp': BẮT BUỘC bóc tách đầy đủ vào `extracted_slots` y như thông số chính thức.\n"
            . "- Chỉ điền giá trị thực sự có trong tin nhắn mới hoặc được Chủ shop/Khách nêu rõ trong ngữ cảnh gần đây; trường chưa ai nói tới trả `null`.\n"
            . "- Nếu trong ngữ cảnh gần đây đã có ảnh thiết kế / nhãn / poster sẵn (hoặc Chủ shop bảo 'lên đơn nháp' kèm mẫu đã gửi) và có trường enum tình trạng thiết kế (vd `need_design`), hãy điền giá trị tương ứng như `'Đã có file in'` thay vì hỏi lại.\n"
            . "- Với trường mô tả sản phẩm (vd `product_spec`), chỉ giữ tên sản phẩm + chất liệu + quy cách/dung tích cốt lõi (vd `'Ly nhựa 500ml thường'` thay vì `'Ly nhựa 500ml loại thông dụng, gồm in'`); KHÔNG nhồi cụm giao tiếp như `'gồm in'`, `'lấy giúp em'`, `'nhé'` vào giá trị slot.\n"
            . "- Nếu ghi nhiều mẫu cùng quy cách kiểu 'mỗi loại 11 tờ, tổng 22 tờ' hoặc '2 loại mỗi loại 11 tờ', hãy điền tổng số lượng vào trường số lượng (`22`).\n"
            . "- Nếu một thông số chỉ suy đoán từ ảnh chứ chưa ai nói rõ, liệt kê tên khóa đó trong `inferred_slots`.\n"
            . "- Đặt `intent = \"defer_or_opt_out\"` nếu khách bảo \"để suy nghĩ thêm\", \"để hỏi lại sếp/người nhà\", \"đừng nhắn nữa\", \"khi nào cần anh/chị tự liên hệ\"; lúc đó viết câu đáp lịch sự 1 câu, TUYỆT ĐỐI KHÔNG hỏi gặng thêm.\n"
            . "- Đặt `intent = \"escalate_human\"` nếu khách khiếu nại, yêu cầu gặp nhân viên thật hoặc đàm phán chiết khấu đặc biệt; ngược lại đặt `intent = \"provide_info\"`.",
            "QUY TẮC HỎI THÔNG SỐ CÒN THIẾU (`reply_text`):\n"
            . "- Nếu khách hỏi thắc mắc phụ, trả lời ngắn 1–2 câu dựa trên KHO TRI THỨC bên dưới rồi khéo léo hỏi tiếp thông số thiếu.\n"
            . ($isOwnerSummon
                ? "- Lượt này là **Chủ shop / Nhân viên đang bổ sung thông số thay cho khách**: nếu vẫn còn thiếu trường `[BẮT BUỘC]`, hỏi ngắn gọn 1 câu trực tiếp với Chủ shop/Nhân viên đúng phần còn thiếu (KHÔNG lặp lại lời chào cũ với khách).\n"
                : '')
            . "- Hỏi TỐI ĐA {$maxQuestions} trường `[BẮT BUỘC]` còn thiếu (ưu tiên từ trên xuống, KHÔNG hỏi lại trường đã có).\n"
            . "- Giữ đúng 1 cặp đại từ xưng hô chuẩn tiếng Việt (`mình ↔ bạn` hoặc `em ↔ anh/chị`), không ghép lệch `em ↔ bạn`.\n"
            . '- Nếu sau lượt này đã đủ tất cả trường `[BẮT BUỘC]`, để `reply_text = ""` để chuyển ngay sang bước tiếp theo.',
            "DANH SÁCH TRƯỜNG CẦN THU THẬP:\n" . implode("\n", $slotDescriptions),
        ];

        if ($unconfirmedInferred !== []) {
            $systemParts[] = 'CÁC TRƯỜNG MỚI SUY ĐOÁN TỪ ẢNH CẦN XÁC NHẬN LẠI VỚI KHÁCH: ' . implode(', ', $unconfirmedInferred);
        }

        if ($personaSection !== null) {
            $systemParts[] = $personaSection;
        }

        if ($knowledgeHits !== []) {
            $kbLines = array_map(
                static fn (array $k): string => "- {$k['title']}: {$k['content']}",
                $knowledgeHits,
            );
            $systemParts[] = "KHO TRI THỨC THAM KHẢO NHANH (chỉ dùng nếu khách hỏi tới):\n" . implode("\n", $kbLines);
        }

        if ($customInstruction !== null && trim($customInstruction) !== '') {
            $systemParts[] = "HƯỚNG DẪN NGHIỆP VỤ BỔ SUNG:\n" . trim($customInstruction);
        }

        $userParts = [];
        if ($compactHistory !== null) {
            $userParts[] = "NGỮ CẢNH & LỊCH SỬ Ô CHAT GẦN ĐÂY:\n" . $compactHistory;
        }
        $userParts[] = 'Thông số đã ghi nhận trước đó: ' . json_encode($currentSlots, JSON_UNESCAPED_UNICODE);
        $userParts[] = 'Các trường bắt buộc đang thiếu trước lượt này: ' . json_encode($missingKeys, JSON_UNESCAPED_UNICODE);
        $userParts[] = "Tin nhắn mới của khách hàng:\n\"\"\"\n" . ($message !== '' ? $message : '[Khởi tạo bước hỏi thông số]') . "\n\"\"\"";

        $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
            messages: [
                ['role' => 'system', 'content' => implode("\n\n", $systemParts)],
                ['role' => 'user', 'content' => implode("\n\n", $userParts)],
            ],
            schema: $schema,
            options: ['temperature' => 0.3, 'max_tokens' => 650],
            providerKey: $providerKey,
            modelId: $modelId,
            module: 'aiworkflow',
            operation: 'workflow.collect_brief', tier: AiModelTier::Fast,
        ));

        $aiRunId = method_exists($this->aiGateway, 'lastRun') ? $this->aiGateway->lastRun()?->id : null;
        $parsed = is_array($response->data) ? $response->data : (json_decode($response->text, true) ?: []);

        $rawIntent = (string) ($parsed['intent'] ?? 'provide_info');
        $intent = in_array($rawIntent, ['provide_info', 'defer_or_opt_out', 'escalate_human'], true)
            ? $rawIntent
            : 'provide_info';
        $inferredSlots = is_array($parsed['inferred_slots'] ?? null)
            ? array_values(array_filter(array_map('strval', $parsed['inferred_slots'])))
            : [];

        return [
            'extracted_slots' => is_array($parsed['extracted_slots'] ?? null) ? $parsed['extracted_slots'] : [],
            'inferred_slots'  => $inferredSlots,
            'intent'          => $intent,
            'reply_text'      => trim((string) ($parsed['reply_text'] ?? '')),
            'ai_run_id'       => $aiRunId,
        ];
    }
}
