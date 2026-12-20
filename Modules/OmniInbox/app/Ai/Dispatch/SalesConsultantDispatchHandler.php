<?php

namespace Modules\OmniInbox\Ai\Dispatch;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Contracts\AgentDispatchHandlerContract;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\DTOs\AgentDispatchRequestDto;
use Modules\Core\DTOs\AgentDispatchResultDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Handler điều phối Agent Tư vấn OmniInbox (Tầng 4)
 * (`SalesConsultantDispatchHandler`), đăng ký vào `AgentDispatchRegistryContract`.
 * =====================================================================
 *
 * Phụ trách toàn bộ phạm vi `moduleScope = 'omni_inbox'` — bao gồm cả Agent
 * gốc (`omni_inbox.sales_consultant`) lẫn mọi bản nhân bản (Hoa, Hùng...).
 *
 * Luồng vận hành chuẩn 2 bước:
 * 1. `mode = 'draft'`: Truyền nguyên văn chỉ thị Chủ shop (`bossDirective`) vào
 *    `ConversationAiOrchestrator::handleConversation(forceDraftOnly: true)` để
 *    Agent Tư vấn tự đọc lại lịch sử chat + ảnh Vision + áp dụng đúng tên nhân
 *    vật (`ai_persona_name`), `WritingProfile` & Skill của nó rồi lưu nháp vào
 *    `pending_ai_draft_text` trả về cho Center Agent trình Chủ shop duyệt.
 * 2. `mode = 'send'`: Nếu `confirmed = false`, chỉ trả lại bản nháp chờ duyệt;
 *    khi `confirmed = true`, gửi đúng nguyên văn bản nháp (hoặc `edited_content`)
 *    qua `SendOutboundMessageJob` mà KHÔNG gọi lại LLM lần 2.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - moduleScope() / label() / description() / inputHint() / supportedModes() / requiredPermission()
 * - describeTargets(): liệt kê các kênh đang gắn với từng `agentCode` + `ai_persona_name`.
 * - dispatch(): kiểm duyệt hội thoại, phân biệt Hoa/Hùng theo kênh và xử lý `draft`/`send`.
 * - generateDelegatedDraft() / sendApprovedDraft(): tách gọn 2 pha soạn nháp và duyệt gửi.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AgentDispatchRequestDto` + `AgentExecutionContextContract`.
 * - OUTPUT: `AgentDispatchResultDto` (bản nháp chờ duyệt, yêu cầu xác nhận hoặc kết quả gửi).
 * =====================================================================
 */
class SalesConsultantDispatchHandler implements AgentDispatchHandlerContract
{
    private const DUPLICATE_WINDOW_SECONDS = 60;

    private const MAX_SEND_CHARS = 4000;

    public function moduleScope(): string
    {
        return 'omni_inbox';
    }

    public function label(): string
    {
        return 'Nhân viên Tư vấn Đa kênh (OmniInbox)';
    }

    public function description(): string
    {
        return 'Giao chỉ thị nội bộ của Chủ shop cho Agent Tư vấn phụ trách kênh/hội thoại (tự hỗ trợ các bản nhân bản như Hoa, Hùng). Agent con sẽ tự đọc ngữ cảnh chat và dùng đúng văn phong/skill của mình để soạn & gửi khách.';
    }

    public function inputHint(): string
    {
        return 'Truyền `target_id` = `conversation_id` của khách, `directive` = nguyên văn chỉ thị của Chủ shop, `mode` = "draft" (mặc định, trình sếp duyệt) hoặc "send" kèm `confirmed = true` sau khi sếp đồng ý.';
    }

    /** @return list<string> */
    public function supportedModes(): array
    {
        return ['draft', 'send'];
    }

    public function requiredPermission(): ?string
    {
        return 'omni_inbox.manage';
    }

    /**
     * CHỨC NĂNG: Trả danh sách các kênh hoạt động (không phải kênh Điều hành) đang gắn với `$agentCode`,
     * kèm `ai_persona_name` giúp Center Agent phân biệt Hoa vs Hùng.
     *
     * @return list<array<string, mixed>>
     */
    public function describeTargets(string $agentCode, AgentExecutionContextContract $context): array
    {
        $config = app(OmniInboxConfigService::class);
        $channels = InboxChannel::query()
            ->where('status', ChannelStatus::Active->value)
            ->orderBy('id')
            ->get(['id', 'name', 'platform', 'settings_json']);

        $targets = [];
        foreach ($channels as $channel) {
            if ($config->isExecutiveChannel($channel)) {
                continue;
            }

            if ($config->agentPresetKey($channel) !== $agentCode) {
                continue;
            }

            $targets[] = [
                'channel_id'      => $channel->id,
                'channel_name'    => (string) $channel->name,
                'platform'        => (string) $channel->platform,
                'ai_persona_name' => $config->aiPersonaName($channel),
            ];
        }

        return $targets;
    }

    /**
     * CHỨC NĂNG: Xác thực hội thoại/kênh, đối chiếu đúng agent phụ trách kênh (Hoa vs Hùng) và điều phối `draft`/`send`.
     */
    public function dispatch(
        AgentDispatchRequestDto $request,
        AgentExecutionContextContract $context,
    ): AgentDispatchResultDto {
        $conversationId = (int) ($request->targetId ?? 0);
        if ($conversationId <= 0) {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'error',
                agentCode: $request->agentCode,
                message: 'Thiếu `target_id` (ID cuộc hội thoại `conversation_id` cần xử lý).',
                errorCode: 'missing_target_id',
            );
        }

        /** @var ?InboxConversation $conversation */
        $conversation = InboxConversation::query()
            ->with(['channel', 'contact'])
            ->find($conversationId);

        if ($conversation === null) {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'error',
                agentCode: $request->agentCode,
                message: "Không tìm thấy cuộc hội thoại #{$conversationId}.",
                errorCode: 'conversation_not_found',
            );
        }

        if ($conversation->is_training || $conversation->is_executive_room) {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'blocked',
                agentCode: $request->agentCode,
                message: "Bạn vừa truyền nhầm `target_id = {$conversation->id}` là ID của chính Phòng Điều hành hoặc Phòng Train AI nội bộ. Phải truyền `target_id` = `conversation_id` của cuộc hội thoại KHÁCH HÀNG (lấy từ `omni_inbox.search_messages`, `studio.query_data`, hoặc `[TÁC VỤ ỦY QUYỀN ĐANG CHỜ SẾP DUYỆT GỬI]`).",
                errorCode: 'internal_room_blocked',
                data: [
                    'invalid_target_id' => $conversation->id,
                    'is_executive_room' => (bool) $conversation->is_executive_room,
                    'is_training'       => (bool) $conversation->is_training,
                ],
            );
        }

        $channel = $conversation->channel;
        if ($channel === null || $channel->status !== ChannelStatus::Active->value) {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'blocked',
                agentCode: $request->agentCode,
                message: 'Kênh kết nối của hội thoại này không ở trạng thái hoạt động.',
                errorCode: 'channel_not_active',
            );
        }

        $config = app(OmniInboxConfigService::class);
        $channelAgentCode = $config->agentPresetKey($channel);
        $personaName = $config->aiPersonaName($channel);
        $explicitAgent = (bool) ($request->params['explicit_agent'] ?? ($request->agentCode !== ''));

        // Phân biệt rõ Hoa vs Hùng: nếu sếp/Center chỉ đích danh agent A nhưng kênh đang gán cho agent B -> báo lại rõ!
        if ($explicitAgent && $request->agentCode !== '' && $request->agentCode !== $channelAgentCode) {
            $personaSuffix = $personaName ? " (tên nhân vật: {$personaName})" : '';

            return new AgentDispatchResultDto(
                ok: false,
                status: 'blocked',
                agentCode: $channelAgentCode,
                message: "Hội thoại #{$conversation->id} trên kênh \"{$channel->name}\" đang do agent `{$channelAgentCode}`{$personaSuffix} phụ trách, không phải `{$request->agentCode}`. Hãy gọi lại với đúng `agent_code` hoặc báo cho Chủ shop.",
                errorCode: 'agent_channel_mismatch',
                data: [
                    'conversation_id'      => $conversation->id,
                    'channel_id'           => $channel->id,
                    'channel_name'         => (string) $channel->name,
                    'requested_agent_code' => $request->agentCode,
                    'assigned_agent_code'  => $channelAgentCode,
                    'ai_persona_name'      => $personaName,
                ],
            );
        }

        $effectiveAgentCode = $channelAgentCode;

        if ($request->mode === 'draft') {
            return $this->generateDelegatedDraft($conversation, $channel, $effectiveAgentCode, $personaName, $request, $context);
        }

        return $this->sendApprovedDraft($conversation, $channel, $effectiveAgentCode, $personaName, $request, $context);
    }

    /**
     * CHỨC NĂNG: Gọi `ConversationAiOrchestrator` kèm `bossDirective` để Agent con tự soạn nháp theo văn phong & Skill.
     */
    private function generateDelegatedDraft(
        InboxConversation $conversation,
        InboxChannel $channel,
        string $agentCode,
        ?string $personaName,
        AgentDispatchRequestDto $request,
        AgentExecutionContextContract $context,
    ): AgentDispatchResultDto {
        $directive = trim($request->directive);
        if ($directive === '') {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'error',
                agentCode: $agentCode,
                message: 'Thiếu `directive` (chỉ thị nội bộ từ Chủ shop để Agent Tư vấn soạn câu trả lời).',
                errorCode: 'empty_directive',
            );
        }

        try {
            $result = app(ConversationAiOrchestrator::class)->handleConversation(
                conversationId: $conversation->id,
                expectedDebounceToken: null,
                forceDraftOnly: true,
                initiatorUserId: $context->userId(),
                analysisOnly: false,
                bossDirective: $directive,
                overrideAgentCode: $agentCode,
            );
        } catch (Throwable $e) {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'error',
                agentCode: $agentCode,
                message: 'Agent Tư vấn gặp lỗi khi soạn nháp: ' . $e->getMessage(),
                errorCode: 'orchestrator_failed',
            );
        }

        if (($result['status'] ?? '') === 'skipped') {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'error',
                agentCode: $agentCode,
                message: 'Agent Tư vấn không tạo được bản nháp (' . (string) ($result['reason'] ?? 'skipped') . ').',
                errorCode: 'draft_skipped',
                data: ['reason' => $result['reason'] ?? null],
            );
        }

        $conversation->refresh();
        $draftText = trim((string) ($conversation->pending_ai_draft_text ?? $result['draft_text'] ?? ''));
        $meta = is_array($conversation->pending_ai_draft_meta_json) ? $conversation->pending_ai_draft_meta_json : [];
        $meta['delegation_source'] = 'center_agent';
        $meta['boss_directive'] = $directive;
        $meta['delegated_agent_code'] = $agentCode;
        if ($personaName !== null) {
            $meta['ai_persona_name'] = $personaName;
        }
        $conversation->forceFill(['pending_ai_draft_meta_json' => $meta])->save();

        $customerName = trim((string) ($conversation->contact?->display_name ?? 'Khách hàng'));

        return new AgentDispatchResultDto(
            ok: true,
            status: 'draft_ready',
            agentCode: $agentCode,
            message: 'Agent Tư vấn đã tự soạn nháp theo đúng văn phong & ngữ cảnh hội thoại. Hãy trình nguyên văn bản nháp này để Chủ shop duyệt trước khi gọi `mode="send"` với `confirmed=true`.',
            data: [
                'conversation_id' => $conversation->id,
                'customer_name'   => $customerName,
                'channel_id'      => $channel->id,
                'channel_name'    => (string) $channel->name,
                'platform'        => (string) $channel->platform,
                'ai_persona_name' => $personaName,
                'draft_text'      => $draftText,
                'execution_id'    => $result['execution_id'] ?? null,
                'ai_run_id'       => $result['ai_run_id'] ?? null,
            ],
        );
    }

    /**
     * CHỨC NĂNG: Duyệt gửi đúng bản nháp Agent Tư vấn vừa soạn (hoặc `edited_content`) qua `SendOutboundMessageJob`.
     */
    private function sendApprovedDraft(
        InboxConversation $conversation,
        InboxChannel $channel,
        string $agentCode,
        ?string $personaName,
        AgentDispatchRequestDto $request,
        AgentExecutionContextContract $context,
    ): AgentDispatchResultDto {
        $originalDraft = trim((string) ($conversation->pending_ai_draft_text ?? ''));
        $editedContent = isset($request->params['edited_content']) && is_string($request->params['edited_content'])
            ? trim($request->params['edited_content'])
            : '';

        // Chưa có bản nháp sẵn -> soạn nháp trước và yêu cầu Chủ shop duyệt (tuyệt đối không gửi mù).
        if ($originalDraft === '' && $editedContent === '') {
            if (trim($request->directive) === '') {
                return new AgentDispatchResultDto(
                    ok: false,
                    status: 'error',
                    agentCode: $agentCode,
                    message: 'Hội thoại chưa có bản nháp nào chờ duyệt. Hãy gọi `mode="draft"` kèm `directive` trước.',
                    errorCode: 'no_pending_draft',
                );
            }

            $drafted = $this->generateDelegatedDraft($conversation, $channel, $agentCode, $personaName, $request, $context);
            if (! $drafted->ok) {
                return $drafted;
            }

            return new AgentDispatchResultDto(
                ok: true,
                status: 'confirmation_required',
                agentCode: $agentCode,
                message: 'Chưa gửi vì chưa có bản nháp được duyệt. Agent con vừa soạn bản nháp bên dưới — hãy trình Chủ shop xác nhận rồi gọi lại `mode="send", confirmed=true`.',
                data: $drafted->data,
            );
        }

        $finalText = $editedContent !== '' ? $editedContent : $originalDraft;
        if (mb_strlen($finalText, 'UTF-8') > self::MAX_SEND_CHARS) {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'error',
                agentCode: $agentCode,
                message: 'Nội dung gửi vượt quá giới hạn ' . self::MAX_SEND_CHARS . ' ký tự.',
                errorCode: 'content_too_long',
            );
        }

        $customerName = trim((string) ($conversation->contact?->display_name ?? 'Khách hàng'));

        if (! $request->confirmed) {
            return new AgentDispatchResultDto(
                ok: true,
                status: 'confirmation_required',
                agentCode: $agentCode,
                message: 'Chưa gửi tin. Hãy báo rõ tên khách, nhân vật/kênh và nguyên văn bản nháp bên dưới để Chủ shop xác nhận trước khi gọi `confirmed=true`.',
                data: [
                    'conversation_id' => $conversation->id,
                    'customer_name'   => $customerName,
                    'channel_id'      => $channel->id,
                    'channel_name'    => (string) $channel->name,
                    'platform'        => (string) $channel->platform,
                    'ai_persona_name' => $personaName,
                    'draft_text'      => $finalText,
                ],
            );
        }

        // Chống gửi lặp cùng 1 nội dung trong 60 giây.
        $recentDuplicate = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->where('content', $finalText)
            ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_WINDOW_SECONDS))
            ->exists();

        if ($recentDuplicate) {
            return new AgentDispatchResultDto(
                ok: false,
                status: 'blocked',
                agentCode: $agentCode,
                message: 'Nội dung này vừa được gửi tới khách trong vòng 60 giây trước, đã chặn gửi trùng.',
                errorCode: 'duplicate_message_blocked',
            );
        }

        $draftMeta = is_array($conversation->pending_ai_draft_meta_json) ? $conversation->pending_ai_draft_meta_json : [];
        $attachments = is_array($draftMeta['attachments'] ?? null) ? $draftMeta['attachments'] : [];
        $wasEdited = $originalDraft !== '' && $finalText !== $originalDraft;
        $userId = $context->userId();
        $seenWatermark = app(ConversationSeenWatermarkService::class);

        $replyToId = isset($draftMeta['reply_to_message_id']) && is_numeric($draftMeta['reply_to_message_id'])
            ? (int) $draftMeta['reply_to_message_id']
            : null;
        if ($replyToId !== null) {
            $existsInConv = InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->where('id', $replyToId)
                ->exists();
            if (! $existsInConv) {
                $replyToId = null;
            }
        }

        $message = DB::transaction(function () use (
            $conversation,
            $userId,
            $agentCode,
            $personaName,
            $originalDraft,
            $finalText,
            $wasEdited,
            $attachments,
            $draftMeta,
            $replyToId,
            $seenWatermark,
        ): InboxMessage {
            $now = now();
            $messageType = $attachments !== [] && $finalText === ''
                ? MessageType::Image->value
                : MessageType::Text->value;

            /** @var InboxMessage $msg */
            $msg = InboxMessage::query()->create([
                'conversation_id'       => $conversation->id,
                'direction'             => MessageDirection::Outbound->value,
                'sender_type'           => MessageSenderType::AiAuto->value,
                'sender_user_id'        => $userId,
                'reply_to_message_id'   => $replyToId,
                'message_type'          => $messageType,
                'content'               => $finalText !== '' ? $finalText : null,
                'attachments_json'      => $attachments !== [] ? $attachments : null,
                'ai_suggested_content'  => $originalDraft !== '' ? $originalDraft : $finalText,
                'was_ai_edited'         => $wasEdited,
                'delivery_status'       => MessageDeliveryStatus::Pending->value,
                'platform_payload_json' => array_filter([
                    'source'               => 'center_agent_delegation',
                    'delegated_agent_code' => $agentCode,
                    'ai_persona_name'      => $personaName,
                    'boss_directive'       => $draftMeta['boss_directive'] ?? null,
                    'approved_by_user_id'  => $userId,
                ], static fn ($v): bool => $v !== null),
                'sent_at'               => $now,
            ]);

            $preview = $finalText !== '' ? Str::limit($finalText, 280) : '[AI đã gửi hình ảnh]';
            $conversation->forceFill(array_merge([
                'pending_ai_draft_text'      => null,
                'pending_ai_draft_meta_json' => null,
                'unread_count'               => 0,
                'needs_human_attention'      => false,
                'last_message_preview'       => $preview,
                'last_message_at'            => $now,
            ], $seenWatermark->staffMessageAttributes($conversation, $msg, $now)))->save();

            SendOutboundMessageJob::dispatch($msg->id);

            return $msg;
        });

        ConversationUpdated::dispatch($conversation, $message, 'ai_draft_approved');

        return new AgentDispatchResultDto(
            ok: true,
            status: 'executed',
            agentCode: $agentCode,
            message: 'Đã đưa đúng bản trả lời của Agent Tư vấn vào hàng đợi gửi tới khách hàng.',
            data: [
                'message_id'      => $message->id,
                'conversation_id' => $conversation->id,
                'customer_name'   => $customerName,
                'channel_id'      => $channel->id,
                'channel_name'    => (string) $channel->name,
                'ai_persona_name' => $personaName,
                'delivery_status' => $message->delivery_status,
                'content'         => $finalText,
                'was_ai_edited'   => $wasEdited,
            ],
        );
    }
}
