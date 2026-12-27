<?php

namespace Modules\OmniInbox\Ai\Memory;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Contracts\ScenarioMatcherContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\OmniInbox\Ai\Rules\AgentRuleAssembler;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleSnapshotService;
use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ lắp ghép ngữ cảnh & Memory 6 phần (`AgentMemoryAssembler`)
 * thành prompt hoàn chỉnh đưa vào `AgentStudioRunner`.
 * =====================================================================
 *
 * Kết hợp các tầng Memory và tầng Rules đã tách riêng:
 * 1. `CustomerProfileMemory`     — hồ sơ khách hàng & ngữ cảnh kênh/nhóm.
 * 2. `AgentRuleAssembler`        — toàn bộ quy tắc & chỉ dẫn hành vi trong box chat
 *                                  (`SalesPolicyRule`, `FirstReplyGreetingRule`,
 *                                  `GroupChatBehaviorRule`, `ContactExtractionRule`...).
 * 3. `WritingStyle` Snapshot     — DNA văn phong & đoạn neo nhịp điệu.
 * 4. `VisualStyle` Snapshot      — DNA hình ảnh & trạng thái cho phép sinh mockup.
 * 5. `ConversationInsightMemory` — tiến độ Bộ sườn Công việc 3 chặng.
 * 6. `ConversationWindowMemory`  — lịch sử chat phân vùng theo mốc đã xem của nhân viên.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildPrompt(): lắp ghép toàn bộ 6 phần ngữ cảnh + khối YÊU CẦU cho lượt chạy AI.
 * - buildRuleContext(): dựng `AgentRuleContextDto` truyền cho tầng `Ai/Rules`.
 * - buildWritingStyleSection(): dựng mục hồ sơ giọng văn áp dụng.
 * - buildVisualStyleSection(): dựng mục phong cách hình ảnh / mockup mặc định.
 * - buildTaskRequirementSection(): dựng khối YÊU CẦU schema JSON cho chế độ `analysis_only` hoặc trả lời khách.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Channel, Conversation, WritingProfile/Snapshot, VisualStyle, windowBundle, flags.
 * - OUTPUT: Chuỗi prompt Markdown hoàn chỉnh gửi tới `AgentStudioRunner`.
 * =====================================================================
 */
class AgentMemoryAssembler
{
    public function __construct(
        protected readonly CustomerProfileMemory $customerProfileMemory,
        protected readonly ConversationInsightMemory $insightMemory,
        protected readonly ConversationWindowMemory $windowMemory,
        protected readonly ?AgentRuleAssembler $ruleAssembler = null,
        protected readonly ?OmniInboxConfigService $config = null,
        protected readonly ?WritingProfileSnapshotService $writingSnapshotService = null,
        protected readonly ?VisualStyleSnapshotService $visualSnapshotService = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp prompt 6 phần đưa vào `AgentStudioRunner` (kèm phân vùng
     * trước/sau dấu kẹp đã xem, tầng Quy tắc hành vi và Bộ sườn Công việc 3 chặng).
     * =====================================================================
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    public function buildPrompt(
        InboxChannel $channel,
        InboxConversation $conversation,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
        array $windowBundle,
        bool $analysisOnly = false,
        ?WritingProfileSnapshotDto $writingSnapshot = null,
        bool $forceDraftOnly = false,
        ?string $bossDirective = null,
        int|string|null $agentCodeOrId = null,
    ): string {
        $sections = $this->assembleContextSections(
            channel: $channel,
            conversation: $conversation,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            autoImageAllowed: $autoImageAllowed,
            windowBundle: $windowBundle,
            analysisOnly: $analysisOnly,
            writingSnapshot: $writingSnapshot,
            forceDraftOnly: $forceDraftOnly,
            bossDirective: $bossDirective,
            agentCodeOrId: $agentCodeOrId,
        );
        $sections[] = $this->buildTaskRequirementSection($analysisOnly, $forceDraftOnly, $bossDirective);

        return implode("\n\n", $sections);
    }

    /**
     * CHỨC NĂNG: Lắp ghép trọn bộ 6 lớp ngữ cảnh ô chat (CRM, Quy tắc hành vi/nhóm,
     * DNA Văn phong, DNA Hình ảnh, Checklist 3 chặng, Lịch sử cuốn chiếu + cửa sổ tin gần nhất)
     * dành riêng cho `AiWorkflow` — bỏ phần ép JSON Schema của chế độ tự do để Workflow tự điều phối.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    public function buildWorkflowContextSection(
        InboxChannel $channel,
        InboxConversation $conversation,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
        array $windowBundle,
        ?WritingProfileSnapshotDto $writingSnapshot = null,
        bool $forceDraftOnly = false,
    ): string {
        $sections = $this->assembleContextSections(
            channel: $channel,
            conversation: $conversation,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            autoImageAllowed: $autoImageAllowed,
            windowBundle: $windowBundle,
            analysisOnly: false,
            writingSnapshot: $writingSnapshot,
            forceDraftOnly: $forceDraftOnly,
            bossDirective: null,
        );

        return implode("\n\n", $sections);
    }

    /**
     * CHỨC NĂNG: Lõi lắp ghép 6 khối ngữ cảnh dùng chung cho cả chế độ Agent tự do và `AiWorkflow`,
     * chỉ biên dịch `AgentRuleAssembler` đúng 1 lần duy nhất cho mỗi lượt chat.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     * @return list<string>
     */
    protected function assembleContextSections(
        InboxChannel $channel,
        InboxConversation $conversation,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
        array $windowBundle,
        bool $analysisOnly,
        ?WritingProfileSnapshotDto $writingSnapshot,
        bool $forceDraftOnly,
        ?string $bossDirective,
        int|string|null $agentCodeOrId = null,
    ): array {
        $sections = [
            $this->customerProfileMemory->formatSection($channel, $conversation),
        ];

        $ruleContext = $this->buildRuleContext($channel, $conversation, $windowBundle, $analysisOnly, $forceDraftOnly, $bossDirective);
        $ruleAssembler = $this->ruleAssembler ?? app(AgentRuleAssembler::class);
        $compiledRules = $ruleAssembler->compile($ruleContext);
        $includeMessageIds = in_array('reply_quote', $compiledRules['active_keys'], true);

        if ($compiledRules['section'] !== null) {
            $sections[] = $compiledRules['section'];
        }

        if ($writingProfile !== null) {
            $sections[] = $this->formatWritingStyleSection($writingProfile, $writingSnapshot);
        }

        $sections[] = $this->buildVisualStyleSection($visualStyle, $autoImageAllowed);
        $sections[] = $this->insightMemory->formatChecklistSection($conversation);

        if (! $analysisOnly) {
            $scenarioSection = $this->buildScenarioGuidanceSection($agentCodeOrId, $conversation, $windowBundle);
            if ($scenarioSection !== null) {
                $sections[] = $scenarioSection;
            }
        }

        $sections[] = $this->windowMemory->formatSection($conversation, $windowBundle, includeMessageIds: $includeMessageIds);

        return $sections;
    }

    /**
     * CHỨC NĂNG: Kẹp tối đa 1–2 Thẻ Kinh nghiệm Tình huống (Pha 2) nếu Agent đang bật `scenarios_enabled`.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    protected function buildScenarioGuidanceSection(
        int|string|null $agentCodeOrId,
        InboxConversation $conversation,
        array $windowBundle,
    ): ?string {
        if ($agentCodeOrId === null || ! app()->bound(ScenarioMatcherContract::class) || ! Schema::hasTable('ai_scenarios')) {
            return null;
        }

        try {
            $agentId = is_numeric($agentCodeOrId)
                ? (int) $agentCodeOrId
                : (int) (AiAgent::query()->where('code', (string) $agentCodeOrId)->value('id') ?? 0);

            if ($agentId <= 0) {
                return null;
            }

            $recentTexts = [];
            $summary = trim((string) ($conversation->rolling_summary_text ?? ''));
            if ($summary !== '') {
                $recentTexts[] = mb_substr($summary, 0, 500, 'UTF-8');
            }
            foreach ($windowBundle['all']->take(-6) as $msg) {
                if ($msg instanceof InboxMessage && trim((string) $msg->content) !== '') {
                    $recentTexts[] = trim((string) $msg->content);
                }
            }
            $contextText = trim(implode("\n", $recentTexts));
            if ($contextText === '') {
                return null;
            }

            /** @var ScenarioMatcherContract $matcher */
            $matcher = app(ScenarioMatcherContract::class);
            $matched = $matcher->matchForAgent($agentId, $contextText, ['chuyen_mon_tu_van', 'chung_toan_shop'], 2);

            return $matcher->formatPromptSection($matched);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Bản rút gọn ngữ cảnh ô chat (CRM + Lịch sử cuốn chiếu + tin gần nhất)
     * dành cho node nhẹ như `CollectBrief` / `FollowupWait` để vẫn nhớ mạch chat mà tiết kiệm token.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    public function buildWorkflowCompactContext(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
    ): string {
        return implode("\n\n", [
            $this->customerProfileMemory->formatSection($channel, $conversation),
            $this->windowMemory->formatSection($conversation, $windowBundle, includeMessageIds: false),
        ]);
    }

    /**
     * CHỨC NĂNG: Đóng gói ngữ cảnh hội thoại thành `AgentRuleContextDto` truyền sang `Ai/Rules`.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    protected function buildRuleContext(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        bool $analysisOnly,
        bool $forceDraftOnly = false,
        ?string $bossDirective = null,
    ): AgentRuleContextDto {
        $isGroup = $conversation->thread_type === 'group';
        $isFirstOutboundReply = ! $analysisOnly && ! $conversation->messages()
            ->where('direction', MessageDirection::Outbound->value)
            ->exists();

        $latestMsg = $windowBundle['all']->last();
        $latestPayload = $latestMsg instanceof InboxMessage && is_array($latestMsg->platform_payload_json)
            ? $latestMsg->platform_payload_json
            : [];
        $latestSenderRole = isset($latestPayload['sender_role']) && is_string($latestPayload['sender_role'])
            ? $latestPayload['sender_role']
            : null;

        $hasPendingOwnerSummon = ! $analysisOnly
            && $isGroup
            && ($this->config ?? app(OmniInboxConfigService::class))
                ->hasPendingOwnerSummon($channel, $conversation, $windowBundle['all']);

        return new AgentRuleContextDto(
            channel: $channel,
            conversation: $conversation,
            windowBundle: $windowBundle,
            analysisOnly: $analysisOnly,
            isGroup: $isGroup,
            isFirstOutboundReply: $isFirstOutboundReply,
            latestSenderRole: $latestSenderRole,
            forceDraftOnly: $forceDraftOnly,
            bossDirective: $bossDirective,
            hasPendingOwnerSummon: $hasPendingOwnerSummon,
        );
    }

    /**
     * CHỨC NĂNG: Dựng mục `## 3. HỒ SƠ GIỌNG VĂN ÁP DỤNG` từ `WritingProfile` / Snapshot DNA
     * (dùng chung cho cả Agent Tư vấn và Center Agent trên kênh Điều hành riêng).
     * INPUT: WritingProfile $writingProfile, ?WritingProfileSnapshotDto $writingSnapshot. OUTPUT: string.
     */
    public function formatWritingStyleSection(
        WritingProfile $writingProfile,
        ?WritingProfileSnapshotDto $writingSnapshot = null,
    ): string {
        try {
            $snapshot = $writingSnapshot ?? ($this->writingSnapshotService ?? app(WritingProfileSnapshotService::class))->snapshot($writingProfile);
            $voiceLines = [
                "## 3. HỒ SƠ GIỌNG VĂN ÁP DỤNG (WritingStyle #{$writingProfile->id}: {$writingProfile->name})",
                $snapshot->compiledSystemPrompt,
            ];
            if ($snapshot->styleAnchors !== []) {
                $anchorExcerpts = array_map(
                    static fn (array $a): string => '- [' . ($a['role'] ?: 'mẫu') . '] ' . ($a['excerpt'] ?? ''),
                    array_slice($snapshot->styleAnchors, 0, 3)
                );
                $voiceLines[] = "Đoạn neo nhịp điệu (chỉ học nhịp, KHÔNG chép nguyên văn):\n" . implode("\n", $anchorExcerpts);
            }
            if ($snapshot->sourceSpecificItems !== []) {
                $voiceLines[] = 'Dữ kiện riêng bài mẫu (KHÔNG được lặp lại): ' . implode(', ', $snapshot->sourceSpecificItems);
            }

            return implode("\n\n", $voiceLines);
        } catch (Throwable) {
            return "## 3. WRITING PROFILE\n- writing_profile_id: {$writingProfile->id} ({$writingProfile->name})";
        }
    }

    /**
     * CHỨC NĂNG: Dựng mục `## 4. PHONG CÁCH HÌNH ẢNH MẶC ĐỊNH` từ `VisualStyle` và cờ sinh ảnh.
     * INPUT: ?VisualStyle $visualStyle, bool $autoImageAllowed. OUTPUT: string.
     */
    protected function buildVisualStyleSection(?VisualStyle $visualStyle, bool $autoImageAllowed): string
    {
        if ($visualStyle !== null) {
            try {
                $vSnap = ($this->visualSnapshotService ?? app(VisualStyleSnapshotService::class))->snapshot($visualStyle);

                return implode("\n", [
                    "## 4. PHONG CÁCH HÌNH ẢNH MẶC ĐỊNH (VisualStyle #{$visualStyle->id}: {$visualStyle->name})",
                    '- Trạng thái cho phép AI tự sinh ảnh mockup (`ai_auto_generate_image`): ' . ($autoImageAllowed ? 'CÓ' : 'KHÔNG'),
                    '- Reference Media ID: ' . ($vSnap->referenceMediaId ?? 'Không có'),
                    '- Tóm tắt DNA hình ảnh: ' . json_encode($vSnap->dnaJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            } catch (Throwable) {
                return "## 4. VISUAL STYLE\n- visual_style_id: {$visualStyle->id} ({$visualStyle->name}) | ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ' : 'KHÔNG');
            }
        }

        return "## 4. HÌNH ẢNH MOCKUP\n- ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ (chưa chỉ định Visual Style mặc định)' : 'KHÔNG');
    }

    /**
     * CHỨC NĂNG: Dựng khối `## YÊU CẦU` định dạng đầu ra JSON cho chế độ `analysis_only`,
     * soạn gợi ý/chỉ thị chủ shop (`forceDraftOnly` / `bossDirective`) hoặc trả lời tự động.
     */
    protected function buildTaskRequirementSection(
        bool $analysisOnly,
        bool $forceDraftOnly = false,
        ?string $bossDirective = null,
    ): string {
        if ($analysisOnly) {
            return "## YÊU CẦU (CHẾ ĐỘ CHỈ PHÂN TÍCH — analysis_only)\n"
                . "Chỉ phân tích hội thoại cho AI Assistant và tuân thủ các quy tắc ở mục 2, KHÔNG soạn tin gửi khách (`should_reply` đặt là `false`, `silence_reason` đặt là `\"analysis_only\"`, `reply_text` đặt là chuỗi rỗng `\"\"`) và KHÔNG gọi `media.generate_image` hay `omni_inbox.escalate_to_staff`.\n"
                . "- `summary`: tóm tắt cô đọng 2-4 câu phần `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]` (nếu không có tin mới thì tóm tắt ngắn trạng thái hiện tại và ghi rõ chưa có tin mới).\n"
                . "- `stage_updates`: đánh giá đúng 3 chặng (`collect_customer_info`, `consult_and_close`, `after_sales_care`).\n"
                . "- `next_actions`: đề xuất 2-3 hành động cụ thể bám sát chặng đang cần hoàn thành tiếp theo.";
        }

        $hasDirective = trim((string) ($bossDirective ?? '')) !== '';
        $silenceLine = ($forceDraftOnly || $hasDirective)
            ? '- `should_reply` & `silence_reason`: ' . ($hasDirective ? 'Chủ shop đang trực tiếp ra chỉ thị' : 'Nhân viên đang chủ động bấm yêu cầu AI soạn gợi ý phản hồi')
                . ' → **BẮT BUỘC đặt `should_reply: true`**, `silence_reason: ""` và viết `reply_text` tự nhiên, hữu ích để nhân viên tham khảo/sửa và gửi cho khách (KHÔNG được trả `reply_text: ""`).'
            : '- `should_reply` & `silence_reason`: kiểm tra kỹ `Quy tắc Kết thúc hội thoại & Chống lặp`. Nếu khách chỉ xác nhận/cảm ơn/gửi sticker kết thúc không có yêu cầu mới hoặc câu định nói bị lặp lại ý vừa nhắn → đặt `should_reply: false`, ghi lý do ngắn vào `silence_reason` và đặt `reply_text: ""`. Ngược lại đặt `should_reply: true` và `silence_reason: ""`.';

        return "## YÊU CẦU\n"
            . "Hãy tuân thủ toàn bộ quy tắc hành vi ở mục 2 và trả về JSON chuẩn theo schema gồm `should_reply`, `silence_reason`, `reply_text`, `summary`, `stage_updates` và `next_actions`:\n"
            . $silenceLine . "\n"
            . "- `reply_text`: khi `should_reply = true`, soạn **1 câu trả lời trực tiếp, tự nhiên nhất gửi cho khách hàng** ngay sau tin nhắn mới nhất ở trên. Nếu cần kiểm tra thêm mẫu câu trả lời/hướng dẫn đã duyệt hãy gọi `studio.search_knowledge`; nếu ngoài khả năng xử lý hãy gọi `omni_inbox.escalate_to_staff`.\n"
            . "- `summary`: tóm tắt cô đọng 2-4 câu diễn biến mới trong phần `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`.\n"
            . "- `stage_updates`: cập nhật trạng thái hoàn thành 3 chặng bộ sườn.\n"
            . "- `next_actions`: đề xuất 2-3 hành động cụ thể tiếp theo cho nhân viên hoặc AI.";
    }
}
