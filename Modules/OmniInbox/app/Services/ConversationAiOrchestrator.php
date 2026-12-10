<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleSnapshotService;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối AI 24/7 cho OmniInbox (`ConversationAiOrchestrator`).
 * =====================================================================
 *
 * Chịu trách nhiệm:
 * 1. Kiểm tra điều kiện hợp lệ (debounce_token, ai_mode, ai_paused_until).
 * 2. Giải quyết cấu hình kế thừa 3 tầng (OmniInboxSettings -> Channel -> Conversation):
 *    - `WritingProfile` mặc định -> biên dịch DNA qua `WritingProfileSnapshotService`.
 *    - `VisualStyle` mặc định -> trích xuất DNA/shots qua `VisualStyleSnapshotService`.
 *    - `ai_agent_preset_key`, `global_sales_instructions`, `max_history_messages`.
 * 3. Đồng bộ `SalesConsultantPreset` & Skills vào `AiAgentStudio`, chạy `AgentStudioRunner::runSync()`.
 * 4. Tách ảnh mockup (nếu Agent có gọi `media.generate_image`), sau đó:
 *    - `ai_draft` (hoặc quá cửa sổ 24h/48h, hoặc gọi tạo nháp tay): lưu vào
 *      `pending_ai_draft_text` + `pending_ai_draft_meta_json`.
 *    - `ai_auto` (và còn trong cửa sổ miễn phí): tạo `InboxMessage` (`sender_type = ai_auto`)
 *      và đẩy `SendOutboundMessageJob`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): inject config, drivers, AgentStudioRunner và registries/sync services.
 * - handleConversation(...): điều phối toàn bộ luồng AI cho một hội thoại.
 * - ensureAgentArtifactsSynced(): đồng bộ Skills & Preset OmniInbox vào `AiAgentStudio`.
 * - resolveWritingProfile() / resolveVisualStyle(): chọn hồ sơ khả dụng theo chuỗi kế thừa.
 * - buildPrompt(...): dựng prompt hoàn chỉnh gồm CRM, chỉ dẫn chung, DNA giọng/ảnh và lịch sử chat.
 * - extractGeneratedAttachments(array $toolTraces): trích ảnh mockup từ trace tool `media.generate_image`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$conversationId`, `$expectedDebounceToken`, `$forceDraftOnly`, `$initiatorUserId`.
 * - OUTPUT: mảng trạng thái (`skipped` | `auto_sent` | `draft_saved`) kèm execution/ai_run metadata.
 * =====================================================================
 */
class ConversationAiOrchestrator
{
    /**
     * CHỨC NĂNG: Khởi tạo orchestrator với các service cấu hình, driver và AiAgentStudio.
     * INPUT: OmniInboxConfigService, InboxDriverManager, AgentStudioRunner, AgentPresetRegistry,
     *        AgentPresetSyncService, AgentSkillRegistryContract, AgentSkillSyncService.
     * OUTPUT: instance ConversationAiOrchestrator.
     */
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly InboxDriverManager $drivers,
        protected readonly AgentStudioRunner $runner,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
        protected readonly AgentSkillRegistryContract $skillRegistry,
        protected readonly AgentSkillSyncService $skillSync,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Điều phối chạy AI Agent cho hội thoại — lưu nháp hoặc gửi tự động.
     * =====================================================================
     *
     * INPUT:
     * - $conversationId: int ID cuộc hội thoại.
     * - $expectedDebounceToken: ?string token chống chạy trùng từ `ProcessInboundDebounceJob`.
     * - $forceDraftOnly: bool (true khi nhân viên bấm tạo nháp thủ công -> bỏ qua pause/takeover).
     * - $initiatorUserId: ?int ID nhân viên kích hoạt (fallback sang `assigned_user_id`/`created_by`).
     *
     * OUTPUT:
     * - array<string, mixed>: `{status: 'skipped'|'auto_sent'|'draft_saved', ...}`.
     *
     * SIDE EFFECT:
     * - Gọi LLM qua `AgentStudioRunner::runSync()`.
     * - Nếu `auto_sent`: INSERT `InboxMessage` (`ai_auto`), xóa nháp cũ, dispatch `SendOutboundMessageJob`.
     * - Nếu `draft_saved`: UPDATE `pending_ai_draft_text` và `pending_ai_draft_meta_json`.
     * =====================================================================
     *
     * @return array<string, mixed>
     */
    public function handleConversation(
        int $conversationId,
        ?string $expectedDebounceToken = null,
        bool $forceDraftOnly = false,
        ?int $initiatorUserId = null,
    ): array {
        $conversation = InboxConversation::query()
            ->with(['channel', 'contact', 'tags'])
            ->find($conversationId);

        if ($conversation === null || $conversation->channel === null) {
            return ['status' => 'skipped', 'reason' => 'conversation_not_found'];
        }

        /** @var InboxChannel $channel */
        $channel = $conversation->channel;

        if ($channel->status !== ChannelStatus::Active->value) {
            return ['status' => 'skipped', 'reason' => 'channel_inactive'];
        }

        if ($expectedDebounceToken !== null && $conversation->debounce_token !== $expectedDebounceToken) {
            return ['status' => 'skipped', 'reason' => 'debounce_superseded'];
        }

        if (! $forceDraftOnly) {
            if ($conversation->ai_mode === ConversationAiMode::HumanTakeover->value) {
                return ['status' => 'skipped', 'reason' => 'human_takeover'];
            }

            if ($conversation->ai_paused_until !== null && $conversation->ai_paused_until->isFuture()) {
                return ['status' => 'skipped', 'reason' => 'ai_paused'];
            }
        }

        $this->ensureAgentArtifactsSynced();

        $writingProfile = $this->resolveWritingProfile($channel, $conversation);
        $visualStyle = $this->resolveVisualStyle($channel, $conversation);
        $autoImageAllowed = $this->config->autoGenerateImageEnabled($channel);
        $presetCode = $this->config->agentPresetKey($channel);

        $prompt = $this->buildPrompt(
            channel: $channel,
            conversation: $conversation,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            autoImageAllowed: $autoImageAllowed,
        );

        $actingUserId = $initiatorUserId ?? $conversation->assigned_user_id ?? $channel->created_by;

        $context = new AgentExecutionContext(
            userId: $actingUserId ? (int) $actingUserId : null,
            channelGroupId: $channel->channel_group_id ? (int) $channel->channel_group_id : null,
            conversationId: null,
            variables: array_filter([
                'inbox_conversation_id'   => $conversation->id,
                'inbox_channel_id'        => $channel->id,
                'writing_profile_id'      => $writingProfile?->id,
                'visual_style_id'         => $visualStyle?->id,
                'ai_auto_generate_image'  => $autoImageAllowed,
                'preferred_image_folder'  => 'omni-inbox',
            ], static fn ($v): bool => $v !== null),
        );

        $replyWindowOpen = true;
        $replyWindowReason = null;
        $driver = $this->drivers->supports((string) $channel->platform)
            ? $this->drivers->forChannel($channel)
            : null;

        if ($driver !== null) {
            $window = $driver->checkReplyWindow($channel, $conversation);
            $replyWindowOpen = $window->canSendFreeReply;
            $replyWindowReason = $window->reason;
        }

        // Bật bong bóng 3 chấm (`typing_on`) trên máy khách khi AI sắp tự động trả lời.
        if (! $forceDraftOnly
            && $conversation->ai_mode === ConversationAiMode::AiAuto->value
            && $replyWindowOpen
            && $driver instanceof TypingIndicatorDriverContract
        ) {
            $driver->sendTypingIndicator($channel, $conversation, 'typing_on');
        }

        $result = $this->runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $presetCode,
            prompt: $prompt,
            context: $context,
            operation: $forceDraftOnly ? 'inbox_manual_draft' : 'inbox_auto_consult',
            timeout: max(15, (int) config('omniinbox.ai.timeout_seconds', 45)),
        ));

        $replyText = trim($result->text);
        $attachments = $this->extractGeneratedAttachments($result->toolTraces);
        if ($attachments !== []) {
            $mediaService = app(ConversationMediaService::class);
            foreach ($attachments as $att) {
                if (! empty($att['media_asset_id'])) {
                    $mediaService->attachAsset($conversation, (int) $att['media_asset_id'], 'ai_design');
                }
            }
        }

        $shouldAutoSend = ! $forceDraftOnly
            && $conversation->ai_mode === ConversationAiMode::AiAuto->value
            && $replyWindowOpen
            && ($replyText !== '' || $attachments !== []);

        if ($shouldAutoSend) {
            $messageType = $attachments !== [] && $replyText === ''
                ? MessageType::Image->value
                : MessageType::Text->value;

            $now = now();
            /** @var InboxMessage $outbound */
            $outbound = InboxMessage::query()->create([
                'conversation_id'       => $conversation->id,
                'direction'             => MessageDirection::Outbound->value,
                'sender_type'           => MessageSenderType::AiAuto->value,
                'message_type'          => $messageType,
                'content'               => $replyText !== '' ? $replyText : null,
                'attachments_json'      => $attachments !== [] ? $attachments : null,
                'delivery_status'       => MessageDeliveryStatus::Pending->value,
                'ai_run_id'             => $result->aiRunId,
                'ai_suggested_content'  => $replyText !== '' ? $replyText : null,
                'sent_at'               => $now,
            ]);

            $preview = $replyText !== '' ? Str::limit($replyText, 280) : '[AI đã gửi hình ảnh]';
            // Không xóa `unread_count` hay đẩy `staff_last_seen_message_id` khi AI Auto tự trả lời
            // để nhân viên quay lại vẫn thấy đoạn trao đổi giữa khách và AI là phần chưa xem.
            $conversation->forceFill([
                'pending_ai_draft_text'      => null,
                'pending_ai_draft_meta_json' => null,
                'last_message_preview'       => $preview,
                'last_message_at'            => $now,
            ])->save();

            SendOutboundMessageJob::dispatch($outbound->id);
            ConversationUpdated::dispatch($conversation, $outbound, 'ai_auto_queued');

            return [
                'status'       => 'auto_sent',
                'message_id'   => $outbound->id,
                'execution_id' => $result->executionId,
                'ai_run_id'    => $result->aiRunId,
                'attachments'  => $attachments,
            ];
        }

        $draftMeta = [
            'generated_at'         => now()->toIso8601String(),
            'agent_code'           => $result->agentCode,
            'execution_id'         => $result->executionId,
            'ai_run_id'            => $result->aiRunId,
            'writing_profile_id'   => $writingProfile?->id,
            'writing_profile_name' => $writingProfile?->name,
            'visual_style_id'      => $visualStyle?->id,
            'visual_style_name'    => $visualStyle?->name,
            'attachments'          => $attachments,
            'outside_reply_window' => ! $replyWindowOpen,
            'reply_window_reason'  => $replyWindowReason,
        ];

        $conversation->forceFill([
            'pending_ai_draft_text'      => $replyText,
            'pending_ai_draft_meta_json' => $draftMeta,
        ])->save();

        ConversationUpdated::dispatch($conversation, null, 'ai_draft_saved');

        return [
            'status'       => 'draft_saved',
            'draft_text'   => $replyText,
            'draft_meta'   => $draftMeta,
            'execution_id' => $result->executionId,
            'ai_run_id'    => $result->aiRunId,
        ];
    }

    /**
     * CHỨC NĂNG: Đảm bảo Skills và Preset của OmniInbox đã được đồng bộ vào `AiAgentStudio`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: gọi `syncOne(..., false)` cho skill và preset.
     */
    protected function ensureAgentArtifactsSynced(): void
    {
        foreach ([SalesConsultationSkill::CODE, VietnameseVoiceCraftSkill::CODE] as $skillCode) {
            $skill = $this->skillRegistry->get($skillCode);
            if ($skill !== null) {
                $this->skillSync->syncOne($skill, false);
            }
        }

        $preset = $this->presetRegistry->get(SalesConsultantPreset::CODE);
        if ($preset !== null) {
            $agent = $this->presetSync->syncOne($preset, false);
            if (class_exists(UpdateContactInfoTool::class)) {
                $tools = is_array($agent->enabled_tools_json) ? $agent->enabled_tools_json : [];
                if (! in_array(UpdateContactInfoTool::KEY, $tools, true)) {
                    $tools[] = UpdateContactInfoTool::KEY;
                    $agent->forceFill([
                        'enabled_tools_json' => array_values(array_unique($tools)),
                    ])->save();
                }
            }
        }
    }

    /**
     * CHỨC NĂNG: Tìm `WritingProfile` đang khả dụng (`isUsable()`) theo cấu hình kế thừa 3 tầng.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ?WritingProfile.
     */
    protected function resolveWritingProfile(InboxChannel $channel, InboxConversation $conversation): ?WritingProfile
    {
        if (! class_exists(WritingProfile::class)) {
            return null;
        }

        $id = $this->config->defaultWritingProfileId($channel, $conversation);
        if ($id === null) {
            return null;
        }

        $profile = WritingProfile::query()->find($id);
        if ($profile === null || ! $profile->isUsable()) {
            return null;
        }

        return $profile;
    }

    /**
     * CHỨC NĂNG: Tìm `VisualStyle` đang khả dụng (`isUsable()`) theo cấu hình kế thừa 3 tầng.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ?VisualStyle.
     */
    protected function resolveVisualStyle(InboxChannel $channel, InboxConversation $conversation): ?VisualStyle
    {
        if (! class_exists(VisualStyle::class)) {
            return null;
        }

        $id = $this->config->defaultVisualStyleId($channel, $conversation);
        if ($id === null) {
            return null;
        }

        $style = VisualStyle::query()->find($id);
        if ($style === null || ! $style->isUsable()) {
            return null;
        }

        return $style;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp prompt 5 phần đưa vào `AgentStudioRunner`.
     * =====================================================================
     *
     * INPUT:
     * - $channel, $conversation: ngữ cảnh kênh & hội thoại hiện tại.
     * - $writingProfile, $visualStyle: hồ sơ giọng văn & hình ảnh (có thể null).
     * - $autoImageAllowed: bool cho phép AI gọi sinh ảnh mockup hay không.
     *
     * OUTPUT:
     * - string: prompt Markdown hoàn chỉnh (CRM, Global instructions, Writing DNA,
     *   Visual DNA, lịch sử N tin nhắn gần nhất và yêu cầu đầu ra).
     * =====================================================================
     */
    protected function buildPrompt(
        InboxChannel $channel,
        InboxConversation $conversation,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
    ): string {
        $historyLimit = $this->config->maxHistoryMessages();
        $messages = $conversation->messages()
            ->reorder()
            ->orderByDesc('id')
            ->limit($historyLimit)
            ->get()
            ->reverse()
            ->values();

        $sections = [];

        $contact = $conversation->contact;
        $sections[] = implode("\n", [
            '## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG',
            "- ID hội thoại OmniInbox: {$conversation->id}",
            "- Kênh: {$channel->name} ({$channel->platform})",
            '- Khách hàng: ' . ($contact?->display_name ?? 'Khách'),
            '- SĐT: ' . ($contact?->phone ?: 'Chưa có') . ' | Email: ' . ($contact?->email ?: 'Chưa có'),
            '- Địa chỉ: ' . ($contact?->address ?: 'Chưa có'),
            '- Ghi chú CRM: ' . ($contact?->notes ?: 'Không có'),
            '- Ngữ cảnh trang/kênh (context_json): ' . json_encode($conversation->context_json ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $instructionLines = [];
        if ($globalNotes = $this->config->globalSalesInstructions()) {
            $instructionLines[] = $globalNotes;
        }

        $specialCases = $this->config->specialCaseScenarios();
        if ($specialCases !== []) {
            $instructionLines[] = '### Tình huống đặc biệt (áp dụng khi đúng ngữ cảnh hội thoại)';
            foreach ($specialCases as $case) {
                $cond = $case['condition'] !== '' ? " (Khi: {$case['condition']})" : '';
                $instructionLines[] = "- **{$case['title']}**{$cond}: Dựa theo hướng dẫn sau để diễn đạt linh hoạt cho khớp văn phong: \"{$case['guidance']}\"";
            }
        }

        if ($instructionLines !== []) {
            $sections[] = "## 2. CHỈ DẪN BÁN HÀNG CHUNG & KỊCH BẢN ĐẶC BIỆT\n" . implode("\n", $instructionLines);
        }

        if ($writingProfile !== null) {
            try {
                $snapshot = app(WritingProfileSnapshotService::class)->snapshot($writingProfile);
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
                $sections[] = implode("\n\n", $voiceLines);
            } catch (Throwable) {
                $sections[] = "## 3. WRITING PROFILE\n- writing_profile_id: {$writingProfile->id} ({$writingProfile->name})";
            }
        }

        if ($visualStyle !== null) {
            try {
                $vSnap = app(VisualStyleSnapshotService::class)->snapshot($visualStyle);
                $sections[] = implode("\n", [
                    "## 4. PHONG CÁCH HÌNH ẢNH MẶC ĐỊNH (VisualStyle #{$visualStyle->id}: {$visualStyle->name})",
                    '- Trạng thái cho phép AI tự sinh ảnh mockup (`ai_auto_generate_image`): ' . ($autoImageAllowed ? 'CÓ' : 'KHÔNG'),
                    '- Reference Media ID: ' . ($vSnap->referenceMediaId ?? 'Không có'),
                    '- Tóm tắt DNA hình ảnh: ' . json_encode($vSnap->dnaJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            } catch (Throwable) {
                $sections[] = "## 4. VISUAL STYLE\n- visual_style_id: {$visualStyle->id} ({$visualStyle->name}) | ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ' : 'KHÔNG');
            }
        } else {
            $sections[] = "## 4. HÌNH ẢNH MOCKUP\n- ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ (chưa chỉ định Visual Style mặc định)' : 'KHÔNG');
        }

        $transcriptLines = ['## 5. LỊCH SỬ TIN NHẮN GẦN ĐÂY (THEO THỨ TỰ THỜI GIAN)'];
        if ($messages->isEmpty()) {
            $transcriptLines[] = '(Chưa có tin nhắn nào)';
        } else {
            foreach ($messages as $m) {
                $role = match ($m->direction) {
                    MessageDirection::Inbound->value  => 'Khách',
                    MessageDirection::Outbound->value => $m->sender_type === MessageSenderType::AiAuto->value ? 'AI' : 'Nhân viên',
                    default                           => (string) $m->direction,
                };
                $time = $m->sent_at ? $m->sent_at->format('d/m H:i') : '';
                $body = trim((string) $m->content);
                $attSummary = $this->summarizeMessageAttachments($m);
                if ($attSummary !== '') {
                    $body = $body !== '' ? "{$body} {$attSummary}" : $attSummary;
                }
                $transcriptLines[] = "- [{$time}] {$role}: {$body}";
            }
        }
        $sections[] = implode("\n", $transcriptLines);

        $updateContactHint = class_exists(UpdateContactInfoTool::class)
            ? ' Nếu khách có nhắn hoặc cập nhật SĐT, địa chỉ, email hay tên thật, hãy gọi ngay `omni_inbox.update_contact_info` để lưu vào mục Thông tin khách hàng.'
            : '';

        $isFirstOutboundReply = ! $conversation->messages()
            ->where('direction', MessageDirection::Outbound->value)
            ->exists();
        $firstGreeting = $this->config->firstReplyGreeting($channel);

        $greetingHint = '';
        if ($firstGreeting !== null) {
            $greetingHint = $isFirstOutboundReply
                ? " Đây là lượt phản hồi ĐẦU TIÊN của shop với khách hàng này (trước đó chưa có tin AI hay nhân viên trả lời): hãy mở đầu bằng cách diễn đạt tự nhiên, linh hoạt tương tự câu chào mẫu sau (tự điều chỉnh xưng hô và giọng điệu cho khớp với WritingStyle hiện tại, không rập khuôn từng chữ): \"{$firstGreeting}\", sau đó trả lời thẳng vào nội dung khách hỏi trong cùng 1 tin nhắn."
                : ' Hội thoại này đã có phản hồi trước đó từ shop, hãy trả lời tiếp mạch tự nhiên và không lặp lại lời chào giới thiệu bản thân.';
        }

        $sections[] = "## YÊU CẦU\nHãy soạn **1 câu trả lời trực tiếp, tự nhiên nhất gửi cho khách hàng** ngay sau tin nhắn mới nhất ở trên.{$greetingHint}{$updateContactHint} Nếu cần kiểm tra thêm mẫu câu trả lời cũ hãy gọi `omni_inbox.search_approved_qa`; nếu ngoài khả năng xử lý hãy gọi `omni_inbox.escalate_to_staff`. Chỉ xuất nội dung tin nhắn gửi khách.";

        return implode("\n\n", $sections);
    }

    /**
     * CHỨC NĂNG: Tóm tắt đính kèm trong lịch sử chat theo đúng loại (Sticker / Hình ảnh / Tệp)
     * để AI không nhầm Sticker biểu cảm thành ảnh mẫu sản phẩm khách gửi.
     * INPUT: InboxMessage $message. OUTPUT: string.
     */
    protected function summarizeMessageAttachments(InboxMessage $message): string
    {
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $isInbound = $message->direction === MessageDirection::Inbound->value;

        $stickerCount = 0;
        $seenStickers = [];
        $imageCount = 0;
        $fileCount = 0;

        foreach ($attachments as $att) {
            if (! is_array($att)) {
                continue;
            }

            $type = strtolower((string) ($att['type'] ?? ''));
            $isSticker = $type === MessageType::Sticker->value
                || ! empty($att['sticker_id'])
                || $message->message_type === MessageType::Sticker->value;

            if ($isSticker) {
                $key = ! empty($att['sticker_id'])
                    ? 'id:' . (string) $att['sticker_id']
                    : (! empty($att['url']) ? 'url:' . (string) $att['url'] : 'idx:' . $stickerCount);
                if (! isset($seenStickers[$key])) {
                    $seenStickers[$key] = true;
                    $stickerCount++;
                }

                continue;
            }

            if ($type === MessageType::Image->value || $type === 'gif') {
                $imageCount++;
            } else {
                $fileCount++;
            }
        }

        if ($stickerCount === 0 && $imageCount === 0 && $fileCount === 0) {
            if ($message->message_type === MessageType::Sticker->value) {
                $stickerCount = 1;
            } elseif ($message->message_type === MessageType::Image->value) {
                $imageCount = 1;
            } elseif ($message->message_type === MessageType::File->value) {
                $fileCount = 1;
            }
        }

        $parts = [];
        if ($stickerCount > 0) {
            $parts[] = $isInbound
                ? '[Khách gửi Sticker biểu cảm — KHÔNG phải ảnh mẫu sản phẩm]'
                : '[Đã gửi Sticker]';
        }
        if ($imageCount > 0) {
            $parts[] = $isInbound
                ? "[Khách gửi {$imageCount} hình ảnh]"
                : "[Đính kèm {$imageCount} hình ảnh]";
        }
        if ($fileCount > 0) {
            $parts[] = "[Đính kèm {$fileCount} tệp tin]";
        }

        return implode(' ', $parts);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trích xuất danh sách ảnh/tệp mockup từ trace gọi tool `media.generate_image`.
     * =====================================================================
     *
     * INPUT:
     * - $toolTraces: list<array<string, mixed>> danh sách trace tool từ `AgentStudioRunner`.
     *
     * OUTPUT:
     * - list<array<string, mixed>>: mảng attachment `{type, media_asset_id?, url, name?, mime?}`.
     * =====================================================================
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return list<array<string, mixed>>
     */
    protected function extractGeneratedAttachments(array $toolTraces): array
    {
        $attachments = [];
        $seenAssetIds = [];
        foreach ($toolTraces as $trace) {
            if (($trace['tool_key'] ?? '') !== 'media.generate_image' || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $rawPreview = (string) ($trace['result_preview'] ?? '');
            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode($rawPreview, true);

            $mediaAssetId = is_array($decoded) && isset($decoded['media_asset_id'])
                ? (int) $decoded['media_asset_id']
                : null;
            if ($mediaAssetId === null && preg_match('/"media_asset_id"\s*:\s*(\d+)/', $rawPreview, $m)) {
                $mediaAssetId = (int) $m[1];
            }

            $url = is_array($decoded) && isset($decoded['url']) ? trim((string) $decoded['url']) : '';

            if ($mediaAssetId) {
                if (isset($seenAssetIds[$mediaAssetId])) {
                    continue;
                }
                $seenAssetIds[$mediaAssetId] = true;

                if (class_exists(MediaAsset::class)) {
                    $asset = MediaAsset::query()->find($mediaAssetId);
                    if ($asset !== null) {
                        $dto = MediaItemDto::fromModel($asset);
                        $attachments[] = [
                            'type'           => $dto->kind === MediaAsset::KIND_IMAGE ? 'image' : 'file',
                            'media_asset_id' => $dto->id,
                            'url'            => $dto->url,
                            'name'           => $dto->title,
                            'mime'           => $dto->mime,
                        ];
                        continue;
                    }
                }
            }

            if ($url !== '') {
                $attachments[] = [
                    'type' => 'image',
                    'url'  => $url,
                ];
            }
        }

        return $attachments;
    }
}
