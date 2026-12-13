<?php

namespace Modules\OmniInbox\Services\Training;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ xử lý lệnh `/` và `@tag` Bot trong Phòng Train Zalo
 * (`TrainingRoomService`).
 * =====================================================================
 *
 * Thực thi khép kín 9 lệnh chuẩn hóa + chế độ Trainer `@tag` kèm xác thực chặt
 * chỉ các UID nằm trong `owner_zalo_uids` mới được chạy lệnh:
 * - Nhóm 0 tốn LLM: `/help`, `/reset`, `/xoa #<id>`, `/list [domain|keyword]`.
 * - Nhóm gọi LLM: `/qa`, `/guide`, `/rule`, `/sua #<id>`, `/test [@agent]`, `@tag`.
 *
 * Mọi tri thức ghi qua lệnh đều đổ trực tiếp vào `ai_agent_knowledge_items`
 * với `source_type = 'owner_training'` thông qua `StudioKnowledgeRepositoryContract`.
 * =====================================================================
 */
class TrainingRoomService
{
    public const DEFAULT_TEST_AGENT_CODE = 'omni_inbox.sales_consultant';

    public function __construct(
        protected readonly TrainingCommandParser $parser,
        protected readonly TrainingLlmExtractor $llmExtractor,
        protected readonly StudioKnowledgeRepositoryContract $knowledgeRepository,
        protected readonly OmniInboxConfigService $config,
        protected readonly AgentStudioRunner $agentRunner,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn có chứa trigger lệnh `/` hoặc `@tag` Bot để chặn xử lý trong Phòng Train.
     */
    public function isTrainingTriggerMessage(InboxChannel $channel, InboxMessage $message): bool
    {
        $content = (string) ($message->content ?? '');
        if (str_starts_with(trim($content), '/')) {
            return true;
        }

        return $this->config->messageMentionsBot($channel, $message);
    }

    /**
     * CHỨC NĂNG: Kiểm tra chặt người gửi có UID nằm trong `owner_zalo_uids` của kênh hay không.
     */
    public function isAuthorizedOwner(InboxChannel $channel, InboxMessage $message): bool
    {
        $senderUid = trim((string) data_get($message->platform_payload_json, 'sender_uid', ''));
        if ($senderUid === '') {
            return false;
        }

        return in_array($senderUid, $this->resolveOwnerUids($channel), true);
    }

    /**
     * CHỨC NĂNG: Xử lý trọn vẹn 1 tin nhắn lệnh `/` hoặc `@tag` trong Phòng Train và gửi phản hồi ra Zalo/Messenger.
     *
     * @return array<string, mixed>
     */
    public function handleMessage(InboxConversation $conversation, InboxMessage $triggerMessage): array
    {
        $conversation->loadMissing(['channel', 'contact']);
        $channel = $conversation->channel;

        if (! $conversation->isTrainingRoom() || $channel === null) {
            return ['status' => 'ignored', 'reason' => 'not_training_room'];
        }

        $content = trim((string) ($triggerMessage->content ?? ''));
        $mentionsBot = $this->config->messageMentionsBot($channel, $triggerMessage);
        $cmd = $this->parser->parse($content, $mentionsBot);

        // Chặn tuyệt đối mọi lệnh `/` hoặc `@tag` từ người không thuộc `owner_zalo_uids`.
        if (! $this->isAuthorizedOwner($channel, $triggerMessage)) {
            if (str_starts_with($content, '/') || $cmd !== null) {
                $reply = 'Từ chối: chỉ Chủ shop (UID trong `owner_zalo_uids`) mới có quyền thực thi lệnh train AI.';
                $this->dispatchTrainingReply($conversation, $reply, (int) $triggerMessage->id);

                return ['status' => 'denied', 'reason' => 'unauthorized_sender'];
            }

            return ['status' => 'ignored', 'reason' => 'non_owner_casual'];
        }

        if ($cmd === null) {
            if (str_starts_with($content, '/')) {
                $reply = "Không nhận diện được lệnh. Gõ `/help` để xem danh sách lệnh train AI.";
                $this->dispatchTrainingReply($conversation, $reply, (int) $triggerMessage->id);

                return ['status' => 'unknown_command'];
            }

            return ['status' => 'ignored', 'reason' => 'casual_chat'];
        }

        $result = match ($cmd->command) {
            TrainingCommandDto::CMD_HELP    => $this->handleHelp(),
            TrainingCommandDto::CMD_RESET   => $this->handleReset($conversation, $triggerMessage),
            TrainingCommandDto::CMD_DELETE  => $this->handleDelete($cmd),
            TrainingCommandDto::CMD_LIST    => $this->handleList($cmd),
            TrainingCommandDto::CMD_QA      => $this->handleKnowledgeCreate($conversation, $triggerMessage, $cmd, 'qa'),
            TrainingCommandDto::CMD_GUIDE   => $this->handleKnowledgeCreate($conversation, $triggerMessage, $cmd, 'guideline'),
            TrainingCommandDto::CMD_RULE    => $this->handleKnowledgeCreate($conversation, $triggerMessage, $cmd, 'rule'),
            TrainingCommandDto::CMD_EDIT    => $this->handleEdit($cmd),
            TrainingCommandDto::CMD_TEST    => $this->handleTest($conversation, $triggerMessage, $cmd),
            TrainingCommandDto::CMD_MENTION => $this->handleMentionExplain($conversation, $triggerMessage, $cmd),
            default                         => ['status' => 'ignored', 'reply' => ''],
        };

        if (! empty($result['reply'])) {
            $this->dispatchTrainingReply($conversation, (string) $result['reply'], (int) $triggerMessage->id);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleHelp(): array
    {
        $reply = implode("\n", [
            '📘 HƯỚNG DẪN LỆNH PHÒNG TRAIN AI:',
            '• /qa [@shop|@tuvan|@thietke] <nội dung> — Dạy cặp Hỏi–Đáp (hiểu cả 10 tin trao đổi phía trên)',
            '• /guide [@domain] <quy chuẩn> — Dạy mẹo / quy chuẩn kỹ thuật',
            '• /rule [@domain] <quy tắc> — Dạy nguyên tắc bắt buộc tiêm thẳng vào prompt AI',
            '• /sua #<id> <nội dung mới> — Sửa nhanh mục tri thức theo ID',
            '• /xoa #<id> — Tạm tắt mục tri thức theo ID (0 tốn LLM)',
            '• /list [domain|từ khóa] — Xem danh sách tri thức gần đây kèm #ID',
            '• /test [@tuvan|@thietke|@agent] <câu hỏi> — Test thử Agent sau mốc /reset',
            '• /reset — Xóa sạch ngữ cảnh phiên /test tiếp theo',
            '• @tag Bot <thắc mắc> — Hỏi Trợ lý Trainer giải thích (không ghi DB)',
        ]);

        return ['status' => 'ok', 'command' => 'help', 'reply' => $reply];
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleReset(InboxConversation $conversation, InboxMessage $triggerMessage): array
    {
        $context = is_array($conversation->context_json) ? $conversation->context_json : [];
        $context['training_reset_after_message_id'] = (int) $triggerMessage->id;

        $conversation->forceFill(['context_json' => $context])->save();
        ConversationUpdated::dispatch($conversation->fresh(), null, 'training_reset');

        return [
            'status'                         => 'ok',
            'command'                        => 'reset',
            'training_reset_after_message_id'=> (int) $triggerMessage->id,
            'reply'                          => "🔄 Đã đặt lại mốc phiên test từ tin #{$triggerMessage->id}. Mọi lệnh `/test` tiếp theo sẽ bắt đầu sạch như hội thoại mới.",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleDelete(TrainingCommandDto $cmd): array
    {
        if ($cmd->targetId === null || $cmd->targetId <= 0) {
            return [
                'status' => 'invalid',
                'command' => 'delete',
                'reply'  => 'Vui lòng nhập ID cần tắt, ví dụ: `/xoa #12`.',
            ];
        }

        $item = $this->knowledgeRepository->findById($cmd->targetId);
        if ($item === null) {
            return [
                'status'  => 'not_found',
                'command' => 'delete',
                'reply'   => "Không tìm thấy mục tri thức #{$cmd->targetId}.",
            ];
        }

        $this->knowledgeRepository->deleteOrDisableById($cmd->targetId, hardDelete: false);

        return [
            'status'  => 'ok',
            'command' => 'delete',
            'item_id' => $cmd->targetId,
            'reply'   => "🗑️ Đã tạm tắt mục tri thức #{$cmd->targetId} ({$item->knowledge_domain} / {$item->knowledge_type}).",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleList(TrainingCommandDto $cmd): array
    {
        $filters = [];
        if ($cmd->domainHint !== null) {
            $filters['domains'] = [$cmd->domainHint];
        }
        if ($cmd->body !== '') {
            $filters['search'] = $cmd->body;
        }

        $items = $this->knowledgeRepository->listRecent($filters, 8);
        if ($items === []) {
            return [
                'status'  => 'ok',
                'command' => 'list',
                'items'   => [],
                'reply'   => '📭 Chưa có mục tri thức nào khớp điều kiện.',
            ];
        }

        $lines = ['📚 Danh sách tri thức gần đây:'];
        foreach ($items as $row) {
            $flag = ! empty($row['is_approved']) ? '✅' : '⏳';
            $title = Str::limit((string) $row['title_or_question'], 70, '...');
            $lines[] = "{$flag} #{$row['id']} [{$row['knowledge_domain']} · {$row['knowledge_type']}] {$title}";
        }

        return [
            'status'  => 'ok',
            'command' => 'list',
            'items'   => $items,
            'reply'   => implode("\n", $lines),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleKnowledgeCreate(
        InboxConversation $conversation,
        InboxMessage $triggerMessage,
        TrainingCommandDto $cmd,
        string $knowledgeType,
    ): array {
        if ($cmd->body === '') {
            return [
                'status'  => 'invalid',
                'command' => $knowledgeType,
                'reply'   => "Vui lòng nhập nội dung sau lệnh `/{$cmd->rawCommand}`, ví dụ: `/{$cmd->rawCommand} @shop <nội dung>`.",
            ];
        }

        $domain = $cmd->domainHint ?? KnowledgeDomain::ChungToanShop->value;
        $contextMessages = $this->loadContextBeforeMessage($conversation, (int) $triggerMessage->id, 10);
        $extracted = $this->llmExtractor->extractKnowledge($knowledgeType, $cmd->body, $contextMessages);
        $autoApprove = (bool) data_get($conversation->context_json, 'auto_approve_owner_training', true);

        $item = $this->knowledgeRepository->upsertKnowledge([
            'knowledge_domain'  => $domain,
            'knowledge_type'    => $knowledgeType,
            'source_type'       => KnowledgeSourceType::OwnerTraining->value,
            'category'          => $extracted['category'],
            'title_or_question' => $extracted['title_or_question'],
            'condition_text'    => $extracted['condition_text'],
            'content_or_answer' => $extracted['content_or_answer'],
            'tags_json'         => $extracted['tags'],
            'source_module'     => 'omni_inbox',
            'source_ref_type'   => 'inbox_conversation',
            'source_ref_id'     => (int) $conversation->id,
            'is_approved'       => $autoApprove,
        ], anonymize: true);

        $statusText = $item->is_approved ? 'Đã duyệt & áp dụng ngay' : 'Đang chờ duyệt trên Web Studio';

        return [
            'status'  => 'ok',
            'command' => $knowledgeType,
            'item_id' => (int) $item->id,
            'reply'   => "✅ Đã lưu #{$item->id} [{$item->knowledge_domain} · {$item->knowledge_type}] ({$statusText}):\n"
                . "• {$item->title_or_question}\n"
                . "→ {$item->content_or_answer}",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleEdit(TrainingCommandDto $cmd): array
    {
        if ($cmd->targetId === null || $cmd->targetId <= 0 || $cmd->body === '') {
            return [
                'status'  => 'invalid',
                'command' => 'edit',
                'reply'   => 'Cú pháp đúng: `/sua #<id> <nội dung cần sửa>`.',
            ];
        }

        $existing = $this->knowledgeRepository->findById($cmd->targetId);
        if ($existing === null) {
            return [
                'status'  => 'not_found',
                'command' => 'edit',
                'reply'   => "Không tìm thấy mục tri thức #{$cmd->targetId} để cập nhật.",
            ];
        }

        $rewritten = $this->llmExtractor->rewriteExisting($existing, $cmd->body);
        $updated = $this->knowledgeRepository->updateById($cmd->targetId, $rewritten, anonymize: true) ?? $existing;

        return [
            'status'  => 'ok',
            'command' => 'edit',
            'item_id' => (int) $updated->id,
            'reply'   => "✏️ Đã cập nhật #{$updated->id} [{$updated->knowledge_domain} · {$updated->knowledge_type}]:\n"
                . "• {$updated->title_or_question}\n"
                . "→ {$updated->content_or_answer}",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleTest(
        InboxConversation $conversation,
        InboxMessage $triggerMessage,
        TrainingCommandDto $cmd,
    ): array {
        if ($cmd->body === '') {
            return [
                'status'  => 'invalid',
                'command' => 'test',
                'reply'   => 'Vui lòng nhập câu hỏi cần test, ví dụ: `/test @tuvan Giá in 500 hộp giấy bao nhiêu?`.',
            ];
        }

        $agentCode = $cmd->agentHint ?: self::DEFAULT_TEST_AGENT_CODE;
        $resetAfterId = (int) data_get($conversation->context_json, 'training_reset_after_message_id', 0);
        $history = $this->loadTestWindowMessages($conversation, $resetAfterId, (int) $triggerMessage->id, 12);
        $channel = $conversation->channel;
        $personaName = $channel ? $this->config->aiPersonaName($channel) : null;
        $firstGreeting = $channel ? $this->config->firstReplyGreeting($channel) : null;
        $globalSales = $this->config->globalSalesInstructions();

        $lines = [
            "## PHIÊN TEST AGENT ({$agentCode}) TRONG PHÒNG TRAIN",
            '- Chú ý: Đây là phiên chạy thử trong Phòng Train (`is_training_room = true`). Tuyệt đối không ghi CRM hay báo nhân viên.',
        ];
        if ($channel !== null) {
            $lines[] = "- Kênh: {$channel->name} ({$channel->platform})";
        }
        if ($personaName !== null) {
            $lines[] = "- Tên xưng hô của bạn trên kênh này: {$personaName} (BẮT BUỘC xưng tên {$personaName} khi giới thiệu, trả lời câu hỏi tên hoặc ký tên; luôn giữ đúng cặp đại từ xưng hô của WritingStyle như 'em {$personaName}' - 'anh/chị' hoặc 'mình {$personaName}' - 'bạn'; KHÔNG dùng tên khác xuất hiện trong lịch sử test cũ).";
        }
        if ($firstGreeting !== null) {
            $lines[] = "- Câu chào mở đầu tham khảo khi khách hỏi lần đầu: \"{$firstGreeting}\"";
        }
        if ($globalSales !== null) {
            $lines[] = "- Chính sách bán hàng chung:\n{$globalSales}";
        }

        $historyLines = [];
        foreach ($history as $msg) {
            $line = $this->formatTestHistoryLine($msg);
            if ($line !== null) {
                $historyLines[] = $line;
            }
        }
        if ($historyLines !== []) {
            $lines[] = "\nLịch sử phiên test hiện tại (sau mốc reset):";
            array_push($lines, ...$historyLines);
        }
        $lines[] = "\nCâu hỏi đang test: {$cmd->body}";

        try {
            $result = $this->agentRunner->runSync(new AgentRunInputDto(
                agentCodeOrId: $agentCode,
                prompt: implode("\n", $lines),
                context: new AgentExecutionContext(
                    userId: $conversation->assigned_user_id ? (int) $conversation->assigned_user_id : null,
                    channelGroupId: $channel?->channel_group_id ? (int) $channel->channel_group_id : null,
                    variables: [
                        'inbox_conversation_id' => (int) $conversation->id,
                        'inbox_channel_id'      => $channel?->id ? (int) $channel->id : null,
                        'is_training_room'      => true,
                        'allow_knowledge_write' => false,
                    ],
                ),
                operation: 'training_room_test',
            ));

            $answer = trim((string) ($result->structuredData['reply_text'] ?? $result->text));
            if ($answer === '') {
                $answer = '(Agent không trả về nội dung văn bản.)';
            }

            return [
                'status'     => 'ok',
                'command'    => 'test',
                'agent_code' => $result->agentCode,
                'reply'      => "🧪 [TEST @{$result->agentCode}]\n{$answer}",
            ];
        } catch (Throwable $e) {
            return [
                'status'  => 'error',
                'command' => 'test',
                'reply'   => "❌ Không chạy test được Agent `{$agentCode}`: " . Str::limit($e->getMessage(), 200),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleMentionExplain(
        InboxConversation $conversation,
        InboxMessage $triggerMessage,
        TrainingCommandDto $cmd,
    ): array {
        $contextMessages = $this->loadContextBeforeMessage($conversation, (int) $triggerMessage->id, 10);
        $explanation = $this->llmExtractor->explainAsTrainer($cmd->body, $contextMessages, $conversation->channel);

        return [
            'status'  => 'ok',
            'command' => 'mention',
            'reply'   => "🤖 [Trainer]\n{$explanation}",
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa tin nhắn trong cửa sổ `/test` — chỉ giữ câu hỏi `/test` và câu trả lời `🧪 [TEST]`, bỏ qua log lệnh hệ thống.
     */
    protected function formatTestHistoryLine(InboxMessage $msg): ?string
    {
        $text = trim((string) ($msg->content ?? ''));
        if ($text === '') {
            return null;
        }

        if ($msg->sender_type === MessageSenderType::AiAuto->value) {
            if (! str_starts_with($text, '🧪 [TEST')) {
                return null;
            }
            $cleanAi = trim((string) preg_replace('/^🧪\s*\[TEST[^\]]*\]\s*/u', '', $text));

            return $cleanAi !== '' ? "- [AI]: {$cleanAi}" : null;
        }

        $parsed = $this->parser->parse($text, false);
        if ($parsed !== null && $parsed->command === TrainingCommandDto::CMD_TEST && $parsed->body !== '') {
            return "- [Khách test]: {$parsed->body}";
        }

        return null;
    }

    /**
     * @return Collection<int, InboxMessage>
     */
    protected function loadContextBeforeMessage(InboxConversation $conversation, int $beforeMessageId, int $limit = 10): Collection
    {
        return InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '<', $beforeMessageId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * @return Collection<int, InboxMessage>
     */
    protected function loadTestWindowMessages(
        InboxConversation $conversation,
        int $afterMessageId,
        int $beforeMessageId,
        int $limit = 12,
    ): Collection {
        return InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->when($afterMessageId > 0, static fn ($q) => $q->where('id', '>', $afterMessageId))
            ->where('id', '<', $beforeMessageId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * CHỨC NĂNG: Lưu tin nhắn phản hồi từ Phòng Train và đẩy `SendOutboundMessageJob`.
     */
    protected function dispatchTrainingReply(
        InboxConversation $conversation,
        string $replyText,
        ?int $replyToMessageId = null,
    ): InboxMessage {
        $now = now();

        /** @var InboxMessage $outbound */
        $outbound = InboxMessage::query()->create([
            'conversation_id'     => $conversation->id,
            'direction'           => MessageDirection::Outbound->value,
            'sender_type'         => MessageSenderType::AiAuto->value,
            'reply_to_message_id' => $replyToMessageId,
            'message_type'        => MessageType::Text->value,
            'content'             => $replyText,
            'delivery_status'     => MessageDeliveryStatus::Pending->value,
            'sent_at'             => $now,
        ]);

        $conversation->forceFill([
            'last_message_preview' => Str::limit($replyText, 280),
            'last_message_at'      => $now,
        ])->save();

        SendOutboundMessageJob::dispatch($outbound->id);

        return $outbound;
    }

    /**
     * @return list<string>
     */
    protected function resolveOwnerUids(InboxChannel $channel): array
    {
        $raw = data_get($channel->settings_json, 'owner_zalo_uids', []);
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $uids = [];
        foreach ($raw as $uid) {
            $clean = trim((string) $uid);
            if ($clean !== '') {
                $uids[] = $clean;
            }
        }

        return array_values(array_unique($uids));
    }
}
