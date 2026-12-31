<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Contracts\ConversationMessengerContract;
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
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cài đặt `ConversationMessengerContract` cho `OmniInbox`:
 * gửi tin nhân viên duyệt, gửi tin tự động có điều kiện và tra cứu hội thoại.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - sendStaffApproved(): gửi tin nhân viên duyệt ở mọi chế độ `ai_mode`.
 * - sendAutomatic(): gửi tin tự động khi `ai_auto`, không bị tạm dừng, có chốt `lockForUpdate()`.
 * - deliveryStatuses() / notifyChanged() / conversationsForCustomer() / describeConversation().
 * - prepareDelivery() / checkAutoModeEligibility() / persistAndDispatchOutbound().
 * - attachMediaAssets() / formatSummary() / fail() / failAuto().
 * =====================================================================
 */
class ConversationMessengerService implements ConversationMessengerContract
{
    /**
     * CHỨC NĂNG: Khởi tạo service với bộ quản lý driver kênh và service gắn media hội thoại.
     * INPUT: InboxDriverManager $drivers, ConversationMediaService $mediaService.
     */
    public function __construct(
        protected readonly InboxDriverManager $drivers,
        protected readonly ConversationMediaService $mediaService,
    ) {}

    /**
     * CHỨC NĂNG: Ghi và đưa vào hàng đợi tin nhắn nhân viên duyệt gửi cho khách ở mọi chế độ `ai_mode`.
     * INPUT : int $conversationId, string $text, list<array<string, mixed>> $attachments, ?int $staffUserId.
     * OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string}.
     * SIDE EFFECT: Ghi `inbox_messages`, cập nhật preview/thời gian cuối, gắn media, dispatch job & event sau commit.
     * @param  list<array<string, mixed>>  $attachments
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    public function sendStaffApproved(int $conversationId, string $text, array $attachments = [], ?int $staffUserId = null): array
    {
        $prepared = $this->prepareDelivery($conversationId, $text, $attachments, false);
        if ($prepared['error'] !== null) {
            return $this->fail($prepared['error']['reason'], $prepared['error']['message']);
        }

        /** @var InboxConversation $conversation */
        $conversation = $prepared['conversation'];
        /** @var InboxMessage $message */
        $message = DB::transaction(fn (): InboxMessage => $this->persistAndDispatchOutbound(
            $conversation, MessageSenderType::Staff->value, $staffUserId, $prepared['type'], $prepared['text'], $prepared['attachments'], 'staff_sent',
        ));

        return ['ok' => true, 'message_id' => (int) $message->id, 'reason' => null, 'message' => null];
    }

    /**
     * CHỨC NĂNG: Gửi tin tự động từ hệ thống chỉ khi hội thoại đang `ai_auto` và không bị nhân viên tạm dừng.
     * INPUT : int $conversationId, string $text, list<array<string, mixed>> $attachments.
     * OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string, retry_at: ?string}.
     * SIDE EFFECT: Khóa hàng bằng `lockForUpdate()` trong transaction, ghi `inbox_messages` (`AiAuto`),
     *              cập nhật preview/thời gian cuối, dispatch job và `ConversationUpdated` (`ai_auto_queued`) sau commit.
     * @param  list<array<string, mixed>>  $attachments
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string, retry_at: ?string}
     */
    public function sendAutomatic(int $conversationId, string $text, array $attachments = []): array
    {
        $prepared = $this->prepareDelivery($conversationId, $text, $attachments, true);
        if ($prepared['error'] !== null) {
            return $this->failAuto($prepared['error']['reason'], $prepared['error']['message'], $prepared['error']['retry_at'] ?? null);
        }

        /** @var InboxConversation $conversation */
        $conversation = $prepared['conversation'];

        /** @var array{ok: bool, message_id: ?int, reason: ?string, message: ?string, retry_at: ?string} */
        return DB::transaction(function () use ($conversation, $prepared): array {
            $locked = InboxConversation::query()->whereKey($conversation->id)->lockForUpdate()->first();
            if ($locked === null) {
                return $this->failAuto('conversation_not_found', 'Không tìm thấy hội thoại để gửi tin tự động.');
            }

            $rechecked = $this->checkAutoModeEligibility($locked);
            if ($rechecked !== null) {
                return $this->failAuto($rechecked['reason'], $rechecked['message'], $rechecked['retry_at']);
            }

            $locked->setRelation('channel', $conversation->channel);
            $locked->setRelation('contact', $conversation->contact);
            $msg = $this->persistAndDispatchOutbound(
                $locked, MessageSenderType::AiAuto->value, null, $prepared['type'], $prepared['text'], $prepared['attachments'], 'ai_auto_queued',
            );

            return ['ok' => true, 'message_id' => (int) $msg->id, 'reason' => null, 'message' => null, 'retry_at' => null];
        });
    }

    /**
     * CHỨC NĂNG: Đọc trạng thái gửi thực tế của nhiều tin nhắn trong đúng 1 truy vấn SQL.
     * INPUT : list<int> $messageIds. OUTPUT: array<int, array{status: string, error: ?string}>.
     *
     * @param  list<int>  $messageIds
     * @return array<int, array{status: string, error: ?string}>
     */
    public function deliveryStatuses(array $messageIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $messageIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        $rows = InboxMessage::query()
            ->select(['id', 'delivery_status', 'error_message'])
            ->whereIn('id', $ids)
            ->get();

        $statuses = [];
        foreach ($rows as $row) {
            $statuses[(int) $row->id] = [
                'status' => (string) $row->delivery_status,
                'error'  => $row->error_message !== null ? (string) $row->error_message : null,
            ];
        }

        return $statuses;
    }

    /**
     * CHỨC NĂNG: Phát sự kiện `ConversationUpdated` sau commit để màn hình chat tải lại dữ liệu.
     * INPUT : int $conversationId, string $reason. OUTPUT: void.
     */
    public function notifyChanged(int $conversationId, string $reason): void
    {
        if ($conversationId <= 0) {
            return;
        }

        $conversation = InboxConversation::query()->find($conversationId);
        if ($conversation === null) {
            return;
        }

        DB::afterCommit(static function () use ($conversation, $reason): void {
            ConversationUpdated::dispatch($conversation, null, $reason);
        });
    }

    /**
     * CHỨC NĂNG: Lấy danh sách hội thoại khách hàng (loại phòng nội bộ) theo `customer_id`, mới nhất trước.
     * INPUT : int $customerId, int $limit.
     * OUTPUT: list<array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}>.
     *
     * @return list<array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}>
     */
    public function conversationsForCustomer(int $customerId, int $limit = 10): array
    {
        if ($customerId <= 0 || $limit <= 0) {
            return [];
        }

        $conversations = InboxConversation::query()
            ->with(['channel', 'contact'])
            ->nonTraining()
            ->whereHas('contact', static function (Builder $query) use ($customerId): void {
                $query->where('customer_id', $customerId);
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get()
            ->reject(static fn (InboxConversation $conversation): bool => $conversation->isInternalAssistantRoom())
            ->take($limit)
            ->values();

        return $conversations
            ->map(fn (InboxConversation $conversation): array => $this->formatSummary($conversation))
            ->all();
    }

    /**
     * CHỨC NĂNG: Lấy thông tin rút gọn của một hội thoại, trả `null` nếu không tồn tại.
     * INPUT : int $conversationId.
     * OUTPUT: array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}|null.
     *
     * @return array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}|null
     */
    public function describeConversation(int $conversationId): ?array
    {
        if ($conversationId <= 0) {
            return null;
        }

        $conversation = InboxConversation::query()->with(['channel', 'contact'])->find($conversationId);

        return $conversation !== null ? $this->formatSummary($conversation) : null;
    }

    /**
     * CHỨC NĂNG: Kiểm tra toàn bộ điều kiện trước khi gửi (hội thoại, phòng nội bộ, chế độ AI nếu tự động,
     * trạng thái kênh, nội dung/tệp và khung trả lời) và chuẩn hóa payload.
     * INPUT: int $conversationId, string $text, list<array<string, mixed>> $attachments, bool $requireAutoMode.
     * OUTPUT: array{error: ?array{reason: string, message: string, retry_at?: ?string}, conversation: ?InboxConversation, text: string, attachments: list<array<string, mixed>>, type: string}.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @return array{error: ?array{reason: string, message: string, retry_at?: ?string}, conversation: ?InboxConversation, text: string, attachments: list<array<string, mixed>>, type: string}
     */
    protected function prepareDelivery(int $conversationId, string $text, array $attachments, bool $requireAutoMode): array
    {
        $reject = static fn (string $reason, string $message, ?string $retryAt = null): array => [
            'error'        => ['reason' => $reason, 'message' => $message, 'retry_at' => $retryAt],
            'conversation' => null,
            'text'         => '',
            'attachments'  => [],
            'type'         => MessageType::Text->value,
        ];

        $conversation = InboxConversation::query()->with(['channel', 'contact'])->find($conversationId);
        if ($conversation === null || $conversation->channel === null || $conversation->contact === null) {
            return $reject('conversation_not_found', 'Không tìm thấy hội thoại, kênh kết nối hoặc thông tin liên hệ của khách.');
        }

        if ($conversation->isInternalAssistantRoom()) {
            return $reject('internal_room', 'Không thể gửi tin khách hàng vào phòng nội bộ hoặc phòng huấn luyện AI.');
        }

        if ($requireAutoMode) {
            $autoBlock = $this->checkAutoModeEligibility($conversation);
            if ($autoBlock !== null) {
                return $reject($autoBlock['reason'], $autoBlock['message'], $autoBlock['retry_at']);
            }
        }

        /** @var InboxChannel $channel */
        $channel = $conversation->channel;
        if ((string) $channel->status !== ChannelStatus::Active->value) {
            $statusLabel = ChannelStatus::tryFrom((string) $channel->status)?->label() ?? (string) $channel->status;

            return $reject('channel_inactive', "Kênh chat hiện không hoạt động ({$statusLabel}).");
        }

        $cleanText = trim($text);
        $cleanAttachments = array_values(array_filter(
            $attachments,
            static fn (mixed $item): bool => is_array($item) && $item !== [],
        ));

        if ($cleanText === '' && $cleanAttachments === []) {
            return $reject('empty_message', 'Nội dung tin nhắn và tệp đính kèm không được cùng để trống.');
        }

        if ($this->drivers->supports((string) $channel->platform)) {
            $window = $this->drivers->forChannel($channel)->checkReplyWindow($channel, $conversation);
            if (! $window->canSendFreeReply) {
                return $reject('reply_window_closed', $window->reason ?: 'Khung thời gian trả lời miễn phí của nền tảng đã đóng.');
            }
        }

        return [
            'error'        => null,
            'conversation' => $conversation,
            'text'         => $cleanText,
            'attachments'  => $cleanAttachments,
            'type'         => $cleanAttachments !== [] && $cleanText === '' ? MessageType::Image->value : MessageType::Text->value,
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra chế độ `ai_mode` và mốc tạm dừng `ai_paused_until` cho đường gửi tự động.
     * INPUT: InboxConversation $conversation.
     * OUTPUT: array{reason: string, message: string, retry_at: ?string}|null.
     *
     * @return array{reason: string, message: string, retry_at: ?string}|null
     */
    protected function checkAutoModeEligibility(InboxConversation $conversation): ?array
    {
        $aiMode = (string) $conversation->ai_mode;

        if ($aiMode === ConversationAiMode::HumanTakeover->value) {
            return ['reason' => 'human_takeover', 'message' => 'Đoạn chat đang ở chế độ nhân viên tiếp quản, hệ thống không tự gửi tin.', 'retry_at' => null];
        }

        if ($aiMode === ConversationAiMode::AiDraft->value) {
            return ['reason' => 'ai_draft', 'message' => 'Đoạn chat đang ở chế độ soạn nháp chờ duyệt, hệ thống không tự gửi tin.', 'retry_at' => null];
        }

        if ($conversation->ai_paused_until !== null && $conversation->ai_paused_until->isFuture()) {
            return [
                'reason'   => 'staff_active',
                'message'  => 'Nhân viên vừa nhắn tay trong đoạn chat này, tạm hoãn gửi tin tự động.',
                'retry_at' => $conversation->ai_paused_until->toIso8601String(),
            ];
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Ghi `inbox_messages`, cập nhật preview/thời gian cuối mà không đụng trạng thái nháp/đã xem,
     * gắn media slot `sent`, dispatch `SendOutboundMessageJob` và `ConversationUpdated` sau commit.
     * INPUT: InboxConversation $conversation, string $senderType, ?int $senderUserId, string $messageType,
     *        string $cleanText, list<array<string, mixed>> $cleanAttachments, string $eventReason.
     * OUTPUT: InboxMessage.
     *
     * @param  list<array<string, mixed>>  $cleanAttachments
     */
    protected function persistAndDispatchOutbound(
        InboxConversation $conversation,
        string $senderType,
        ?int $senderUserId,
        string $messageType,
        string $cleanText,
        array $cleanAttachments,
        string $eventReason,
    ): InboxMessage {
        $now = now();

        /** @var InboxMessage $msg */
        $msg = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => $senderType,
            'sender_user_id'   => $senderUserId,
            'message_type'     => $messageType,
            'content'          => $cleanText !== '' ? $cleanText : null,
            'attachments_json' => $cleanAttachments !== [] ? $cleanAttachments : null,
            'delivery_status'  => MessageDeliveryStatus::Pending->value,
            'sent_at'          => $now,
        ]);

        // Không cập nhật unread_count, needs_human_attention hay staff_last_seen_message_id.
        $conversation->forceFill([
            'last_message_preview' => $cleanText !== '' ? Str::limit($cleanText, 280) : '[Đã gửi hình ảnh]',
            'last_message_at'      => $now,
        ])->save();

        $this->attachMediaAssets($conversation, $cleanAttachments);
        SendOutboundMessageJob::dispatch((int) $msg->id)->afterCommit();

        DB::afterCommit(static function () use ($conversation, $msg, $eventReason): void {
            ConversationUpdated::dispatch($conversation, $msg, $eventReason);
        });

        return $msg;
    }

    /**
     * CHỨC NĂNG: Gắn liên kết các tệp đính kèm có `media_asset_id` vào slot `sent` của hội thoại, bỏ qua nếu lỗi.
     * INPUT: InboxConversation $conversation, list<array<string, mixed>> $attachments. OUTPUT: void.
     *
     * @param  list<array<string, mixed>>  $attachments
     */
    protected function attachMediaAssets(InboxConversation $conversation, array $attachments): void
    {
        foreach ($attachments as $attachment) {
            $mediaAssetId = isset($attachment['media_asset_id']) && is_numeric($attachment['media_asset_id'])
                ? (int) $attachment['media_asset_id']
                : 0;

            if ($mediaAssetId <= 0) {
                continue;
            }

            try {
                $this->mediaService->attachAsset($conversation, $mediaAssetId, 'sent');
            } catch (Throwable) {
                // Bỏ qua lỗi gắn liên kết phụ để không chặn luồng gửi tin chính.
            }
        }
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa dữ liệu rút gọn của một hội thoại theo đúng định dạng contract.
     * INPUT: InboxConversation $conversation. OUTPUT: array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}.
     *
     * @return array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}
     */
    protected function formatSummary(InboxConversation $conversation): array
    {
        $displayName = trim((string) ($conversation->contact?->display_name ?? ''));
        $label = $displayName !== '' ? $displayName : ('Hội thoại #' . $conversation->id);

        return [
            'id'              => (int) $conversation->id,
            'label'           => $label,
            'platform'        => (string) ($conversation->channel?->platform ?? $conversation->contact?->platform ?? ''),
            'channel_name'    => $conversation->channel?->name !== null ? (string) $conversation->channel->name : null,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
        ];
    }

    /**
     * CHỨC NĂNG: Dựng mảng kết quả từ chối gửi tin chuẩn `ok=false` kèm mã lý do và thông báo tiếng Việt.
     * INPUT: string $reason, string $message. OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string}.
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    protected function fail(string $reason, string $message): array
    {
        return ['ok' => false, 'message_id' => null, 'reason' => $reason, 'message' => $message];
    }

    /**
     * CHỨC NĂNG: Dựng mảng kết quả từ chối gửi tự động đủ 5 key theo contract (`retry_at` khác `null` khi `staff_active`).
     * INPUT: string $reason, string $message, ?string $retryAt.
     * OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string, retry_at: ?string}.
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string, retry_at: ?string}
     */
    protected function failAuto(string $reason, string $message, ?string $retryAt = null): array
    {
        return ['ok' => false, 'message_id' => null, 'reason' => $reason, 'message' => $message, 'retry_at' => $retryAt];
    }
}
