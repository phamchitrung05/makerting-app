<?php

namespace Modules\OmniInbox\Services\Executive;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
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
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cài đặt `OwnerRoomMessengerContract` cho module
 * `OmniInbox`, liệt kê và chọn đúng phòng Điều hành đã xác thực chủ shop,
 * đồng thời gửi tin nội bộ (cảnh báo công nợ, báo cáo workflow) mà không
 * bị nhầm sang người lạ.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận `OmniInboxConfigService` và `InboxDriverManager`.
 * - describeRoom(): mô tả ngắn phòng Điều hành hợp lệ mới nhất hoặc `null`.
 * - listRooms(): liệt kê các phòng Điều hành hợp lệ kèm `admin_user_id`.
 * - send(): gửi tin vào phòng Điều hành hợp lệ mới nhất.
 * - sendToRoom(): gửi tin vào đúng phòng theo ID, không tự chuyển phòng khác.
 * - deliver(): kiểm tra khung trả lời, ghi tin trong transaction, dispatch job và event.
 * - eligibleRoomQuery(): truy vấn nền lọc hội thoại điều hành đang hoạt động.
 * - eligibleRooms(): duyệt tối đa 50 hội thoại mới nhất và lọc phòng hợp lệ.
 * - resolveRoom(): trả phòng Điều hành hợp lệ mới nhất.
 * - roomLabel(): tạo nhãn hiển thị dùng chung cho `describeRoom()` và `listRooms()`.
 * - isEligibleRoom(): xác thực phòng được bật tay hoặc đúng UID chủ shop.
 * - fail(): tạo mảng phản hồi lỗi chuẩn contract.
 * =====================================================================
 */
class OwnerRoomMessengerService implements OwnerRoomMessengerContract
{
    /**
     * CHỨC NĂNG: Khởi tạo service với cấu hình UID chủ shop và bộ quản lý driver kênh.
     * INPUT: OmniInboxConfigService $config, InboxDriverManager $drivers.
     * OUTPUT: instance `OwnerRoomMessengerService`.
     */
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly InboxDriverManager $drivers,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm và trả thông tin ngắn của phòng Điều hành hợp lệ mới nhất.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: array{id: int, label: string, channel_name: ?string}|null.
     * SIDE EFFECT: Không có (chỉ đọc DB).
     * =====================================================================
     *
     * @return array{id: int, label: string, channel_name: ?string}|null
     */
    public function describeRoom(): ?array
    {
        $room = $this->resolveRoom();
        if ($room === null) {
            return null;
        }

        return [
            'id'           => (int) $room->id,
            'label'        => $this->roomLabel($room),
            'channel_name' => $room->channel?->name !== null ? (string) $room->channel->name : null,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Liệt kê toàn bộ phòng Điều hành hợp lệ (mới nhất trước)
     * kèm tài khoản quản trị đại diện quyền (`admin_user_id`) để chọn nơi nhận tin.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: list<array{id: int, label: string, channel_name: ?string, admin_user_id: ?int}>.
     * SIDE EFFECT: Không có (chỉ đọc DB).
     * =====================================================================
     *
     * @return list<array{id: int, label: string, channel_name: ?string, admin_user_id: ?int}>
     */
    public function listRooms(): array
    {
        return $this->eligibleRooms()
            ->map(function (InboxConversation $room): array {
                /** @var InboxChannel $channel */
                $channel = $room->channel;

                return [
                    'id'            => (int) $room->id,
                    'label'         => $this->roomLabel($room),
                    'channel_name'  => $channel->name !== null ? (string) $channel->name : null,
                    'admin_user_id' => $this->config->executiveAdminUserId($channel, $room),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gửi một tin nhắn chữ vào phòng Điều hành hợp lệ mới nhất của chủ shop.
     * =====================================================================
     * INPUT : string $text (nội dung tin nhắn).
     * OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string}.
     * SIDE EFFECT: Ghi `inbox_messages`, cập nhật preview/thời gian cuối trên `inbox_conversations`,
     *              dispatch `SendOutboundMessageJob` và `ConversationUpdated` sau commit.
     * EXCEPTION/TRANSACTION: Ủy quyền `deliver()` thực thi trong `DB::transaction`.
     * =====================================================================
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    public function send(string $text): array
    {
        $cleanText = trim($text);
        if ($cleanText === '') {
            return $this->fail(
                'empty_message',
                'Nội dung tin nhắn không được để trống.',
            );
        }

        $room = $this->resolveRoom();
        if ($room === null) {
            return $this->fail(
                'owner_room_missing',
                'Chưa có phòng Điều hành để nhận tin.',
            );
        }

        return $this->deliver($room, $cleanText);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gửi một tin nhắn chữ vào đúng phòng Điều hành `$roomId`;
     * không tự chuyển sang phòng khác và không bị giới hạn 50 hội thoại.
     * =====================================================================
     * INPUT : int $roomId, string $text.
     * OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string}.
     * SIDE EFFECT: Ghi `inbox_messages`, cập nhật `inbox_conversations`,
     *              dispatch `SendOutboundMessageJob` và `ConversationUpdated` sau commit.
     * EXCEPTION/TRANSACTION: Ủy quyền `deliver()` thực thi trong `DB::transaction`.
     * =====================================================================
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    public function sendToRoom(int $roomId, string $text): array
    {
        $cleanText = trim($text);
        if ($cleanText === '') {
            return $this->fail(
                'empty_message',
                'Nội dung tin nhắn không được để trống.',
            );
        }

        /** @var ?InboxConversation $room */
        $room = $this->eligibleRoomQuery()
            ->whereKey($roomId)
            ->first();

        if ($room === null || ! $this->isEligibleRoom($room)) {
            return $this->fail(
                'owner_room_missing',
                'Phòng Điều hành đã chọn không còn nhận tin được.',
            );
        }

        return $this->deliver($room, $cleanText);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi gửi tin vào phòng đã được xác thực: kiểm tra khung
     * trả lời miễn phí, lưu tin nhắn trong transaction, đẩy job và event sau commit.
     * =====================================================================
     * INPUT : InboxConversation $room (đã nạp `channel`), string $cleanText (đã trim).
     * OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string}.
     * SIDE EFFECT: Ghi `inbox_messages`, cập nhật `inbox_conversations`,
     *              dispatch `SendOutboundMessageJob` và `ConversationUpdated` sau commit.
     * EXCEPTION/TRANSACTION: Ghi DB trong `DB::transaction`; job và event phát sau commit.
     * =====================================================================
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    protected function deliver(InboxConversation $room, string $cleanText): array
    {
        /** @var InboxChannel $channel */
        $channel = $room->channel;
        if ($this->drivers->supports((string) $channel->platform)) {
            $window = $this->drivers->forChannel($channel)->checkReplyWindow($channel, $room);
            if (! $window->canSendFreeReply) {
                return $this->fail(
                    'reply_window_closed',
                    $window->reason ?: 'Khung thời gian trả lời miễn phí của nền tảng đã đóng.',
                );
            }
        }

        /** @var InboxMessage $message */
        $message = DB::transaction(function () use ($room, $cleanText): InboxMessage {
            $now = now();

            /** @var InboxMessage $msg */
            $msg = InboxMessage::query()->create([
                'conversation_id' => $room->id,
                'direction'       => MessageDirection::Outbound->value,
                'sender_type'     => MessageSenderType::AiAuto->value,
                'sender_user_id'  => null,
                'message_type'    => MessageType::Text->value,
                'content'         => $cleanText,
                'delivery_status' => MessageDeliveryStatus::Pending->value,
                'sent_at'         => $now,
            ]);

            $room->forceFill([
                'last_message_preview' => Str::limit($cleanText, 280),
                'last_message_at'      => $now,
            ])->save();

            SendOutboundMessageJob::dispatch((int) $msg->id)->afterCommit();

            DB::afterCommit(static function () use ($room, $msg): void {
                ConversationUpdated::dispatch($room, $msg, 'owner_alert_queued');
            });

            return $msg;
        });

        return [
            'ok'         => true,
            'message_id' => (int) $message->id,
            'reason'     => null,
            'message'    => null,
        ];
    }

    /**
     * CHỨC NĂNG: Dựng truy vấn nền cho các hội thoại Điều hành (không phải phòng train,
     * có liên hệ và thuộc kênh đang hoạt động).
     * INPUT : Không có.
     * OUTPUT: Builder<InboxConversation>.
     */
    protected function eligibleRoomQuery(): Builder
    {
        return InboxConversation::query()
            ->with(['channel', 'contact'])
            ->where('is_executive_room', true)
            ->where('is_training', false)
            ->whereHas('contact')
            ->whereHas('channel', static function (Builder $query): void {
                $query->where('status', ChannelStatus::Active->value);
            });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Duyệt tối đa 50 hội thoại điều hành mới nhất, lọc qua
     * `isEligibleRoom()` và dừng sớm khi đủ `$limit` (nếu có).
     * =====================================================================
     * INPUT : ?int $limit (số phòng tối đa cần trả, `null` để lấy tất cả).
     * OUTPUT: Collection<int, InboxConversation> (đã nạp sẵn `channel` và `contact`).
     * SIDE EFFECT: Không có (chỉ đọc DB).
     * =====================================================================
     *
     * @return Collection<int, InboxConversation>
     */
    protected function eligibleRooms(?int $limit = null): Collection
    {
        if ($limit !== null && $limit <= 0) {
            return collect();
        }

        $candidates = $this->eligibleRoomQuery()
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $rooms = [];
        foreach ($candidates as $conversation) {
            if (! $this->isEligibleRoom($conversation)) {
                continue;
            }

            $rooms[] = $conversation;

            if ($limit !== null && count($rooms) >= $limit) {
                break;
            }
        }

        return collect($rooms);
    }

    /**
     * CHỨC NĂNG: Chọn phòng Điều hành hợp lệ mới nhất (phần tử đầu của `eligibleRooms(1)`).
     * INPUT : Không có.
     * OUTPUT: ?InboxConversation (đã nạp sẵn `channel` và `contact`).
     */
    protected function resolveRoom(): ?InboxConversation
    {
        /** @var ?InboxConversation $room */
        $room = $this->eligibleRooms(1)->first();

        return $room;
    }

    /**
     * CHỨC NĂNG: Dựng nhãn hiển thị cho phòng Điều hành, fallback `Phòng Điều hành #<id>` khi tên trống.
     * INPUT : InboxConversation $room.
     * OUTPUT: string.
     */
    protected function roomLabel(InboxConversation $room): string
    {
        $displayName = trim((string) ($room->contact?->display_name ?? ''));

        return $displayName !== '' ? $displayName : ('Phòng Điều hành #' . $room->id);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra một hội thoại ứng viên có thực sự thuộc chủ shop/quản trị viên
     * hay không để tránh gửi nhầm tin nội bộ cho người lạ nhắn vào kênh Điều hành.
     * =====================================================================
     * INPUT : InboxConversation $conversation (đã nạp `channel` và `contact`).
     * OUTPUT: bool.
     * SIDE EFFECT: Có thể truy vấn tồn tại tin nhắn của chủ shop trong nhóm (`inbox_messages`).
     * =====================================================================
     */
    protected function isEligibleRoom(InboxConversation $conversation): bool
    {
        $channel = $conversation->channel;
        $contact = $conversation->contact;

        if ($channel === null || $contact === null) {
            return false;
        }

        if ((string) $channel->status !== ChannelStatus::Active->value) {
            return false;
        }

        // 1. Phòng được quản trị viên bật tay làm phòng Điều hành.
        $adminUserId = data_get($conversation->context_json, 'executive_admin_user_id');
        if ((is_int($adminUserId) && $adminUserId > 0)
            || (is_string($adminUserId) && trim($adminUserId) !== '' && (! is_numeric($adminUserId) || (int) $adminUserId > 0))) {
            return true;
        }

        $ownerUids = $this->config->ownerUids($channel);
        if ($ownerUids === []) {
            return false;
        }

        $threadType = (string) ($conversation->thread_type ?: 'user');

        // 2. Chat riêng 1-1: chỉ hợp lệ khi UID đối phương thuộc danh sách chủ shop.
        if ($threadType === 'user') {
            $externalUid = trim((string) ($contact->external_user_id ?? ''));

            return $externalUid !== '' && in_array($externalUid, $ownerUids, true);
        }

        // 3. Nhóm chat: chỉ hợp lệ khi từng có ít nhất một tin nhắn do chủ shop gửi.
        if ($threadType === 'group') {
            return InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->whereIn('platform_payload_json->sender_uid', $ownerUids)
                ->exists();
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Dựng mảng kết quả từ chối gửi tin chuẩn `ok=false` kèm mã lý do và thông báo tiếng Việt.
     * INPUT: string $reason, string $message.
     * OUTPUT: array{ok: bool, message_id: ?int, reason: ?string, message: ?string}.
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    protected function fail(string $reason, string $message): array
    {
        return [
            'ok'         => false,
            'message_id' => null,
            'reason'     => $reason,
            'message'    => $message,
        ];
    }
}
