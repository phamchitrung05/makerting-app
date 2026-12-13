<?php

namespace Modules\OmniInbox\Drivers;

use Illuminate\Http\Request;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
use Modules\OmniInbox\Contracts\QrSessionCapableDriverContract;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalBridgeClient;
use Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalWebhookParser;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\DTOs\ReplyWindowStatusDto;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver Facade tích hợp Zalo Cá nhân (`zalo_personal`)
 * thông qua `zca-bridge` hỗ trợ cả chat 1-1 (`user`) và Nhóm (`group`).
 * =====================================================================
 *
 * Cấu trúc tương đồng `ZaloOaDriver`:
 * - Implement `InboxChannelDriverContract`, `TypingIndicatorDriverContract`
 *   và `QrSessionCapableDriverContract`.
 * - Ủy quyền gọi HTTP nội bộ sang `ZaloPersonalBridgeClient` và xác thực/bóc
 *   tách Webhook HMAC sang `ZaloPersonalWebhookParser`.
 * - Lưu credentials phiên QR (`cookie`, `imei`, `user_agent`, `own_uid`) đã
 *   mã hóa qua `ChannelTokenService` / `CredentialVault`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - platform() / verifyWebhook() / parseWebhook() / checkReplyWindow() / send() / testConnection()
 * - sendTypingIndicator()
 * - startQrLogin() / pollQrStatus() / restoreSession() / disconnectSession()
 * - findUserByPhone()
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, `InboxConversation`, `Request`, `OutboundMessageDto`.
 * - OUTPUT: Trạng thái QR/session, danh sách `InboundMessageDto`, kết quả gửi tin.
 * =====================================================================
 */
class ZaloPersonalDriver implements InboxChannelDriverContract, QrSessionCapableDriverContract, TypingIndicatorDriverContract
{
    private readonly ZaloPersonalBridgeClient $bridge;
    private readonly ZaloPersonalWebhookParser $webhook;

    /**
     * CHỨC NĂNG: Khởi tạo driver Zalo Cá nhân với ChannelTokenService, CredentialVault và 2 sub-client tùy chọn.
     * INPUT: ChannelTokenService $tokens, CredentialVault $vault, ?ZaloPersonalBridgeClient $bridge, ?ZaloPersonalWebhookParser $webhook.
     * OUTPUT: instance driver.
     */
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
        ?ZaloPersonalBridgeClient $bridge = null,
        ?ZaloPersonalWebhookParser $webhook = null,
    ) {
        $this->bridge = $bridge ?? new ZaloPersonalBridgeClient($tokens);
        $this->webhook = $webhook ?? new ZaloPersonalWebhookParser($tokens);
    }

    /**
     * CHỨC NĂNG: Trả về mã nền tảng tương ứng trong enum `InboxPlatform`.
     * INPUT: không. OUTPUT: string ('zalo_personal').
     */
    public function platform(): string
    {
        return InboxPlatform::ZaloPersonal->value;
    }

    /**
     * CHỨC NĂNG: Xác minh Webhook GET (`verify_token`) hoặc POST (`X-Zca-Bridge-Signature`).
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: bool.
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool
    {
        return $this->webhook->verifyWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Bóc tách sự kiện từ `zca-bridge` thành danh sách `InboundMessageDto`.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: list<InboundMessageDto>.
     *
     * @return list<\Modules\OmniInbox\DTOs\InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array
    {
        return $this->webhook->parseWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Kiểm tra cửa sổ trả lời (Zalo cá nhân không bị khóa 48h như Zalo OA).
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ReplyWindowStatusDto.
     */
    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto
    {
        return new ReplyWindowStatusDto(
            canSendFreeReply: true,
            requiresTagOrTemplate: false,
            expiresAt: null,
            reason: null,
        );
    }

    /**
     * CHỨC NĂNG: Gửi tin nhắn văn bản hoặc hình ảnh/tệp cho User hoặc Group qua `zca-bridge`.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message.
     * OUTPUT: array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}.
     * EXCEPTION: RuntimeException khi nội dung trống hoặc Bridge trả lỗi.
     *
     * @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}
     */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array
    {
        $text = trim((string) ($message->text ?? ''));
        if ($text !== '' && $message->buttons !== []) {
            $buttonHints = collect($message->buttons)
                ->map(static fn (array $btn): string => trim((string) ($btn['title'] ?? '')) . (! empty($btn['url']) ? " ({$btn['url']})" : ''))
                ->filter()
                ->implode(' | ');
            if ($buttonHints !== '') {
                $text .= "\n\n" . $buttonHints;
            }
        }

        $attachments = [];
        foreach ($message->attachments as $att) {
            if (! is_array($att)) {
                continue;
            }
            $url = $this->resolveAbsoluteAttachmentUrl((string) ($att['url'] ?? ''));
            if ($url !== '') {
                $attachments[] = array_filter([
                    'url'      => $url,
                    'filename' => isset($att['filename']) && is_string($att['filename']) ? trim($att['filename']) : null,
                ], static fn ($v): bool => $v !== null && $v !== '');
            }
        }

        if ($text === '' && $attachments === []) {
            throw new RuntimeException('Nội dung gửi đi trống, không có văn bản hoặc tệp đính kèm.');
        }

        $threadType = strtolower(trim((string) ($conversation->thread_type ?: 'user'))) === 'group'
            ? 'group'
            : 'user';

        $mentions = $threadType === 'group' && $text !== ''
            ? $this->sanitizeOutgoingMentions($message->platformOptions['mentions'] ?? [])
            : [];

        $quoteMeta = $this->sanitizeOutgoingQuote($message->platformOptions['quote'] ?? null);

        $payload = [
            'thread_id'   => $message->recipientExternalId,
            'thread_type' => $threadType,
            'content'     => $text,
            'attachments' => $attachments,
        ];
        if ($mentions !== []) {
            $payload['mentions'] = $mentions;
        }
        if ($quoteMeta !== null) {
            $payload['quote'] = $quoteMeta;
        }

        try {
            $res = $this->bridge->sendMessage($channel, $payload);
        } catch (Throwable $e) {
            if ($quoteMeta === null) {
                throw $e;
            }
            // Fallback an toàn: nếu Zalo từ chối /quote (tin cũ/không tương thích), gửi lại tin thường để không mất tin.
            unset($payload['quote']);
            $res = $this->bridge->sendMessage($channel, $payload);
        }

        $externalMsgId = isset($res['external_message_id']) && $res['external_message_id'] !== ''
            ? (string) $res['external_message_id']
            : null;

        return [
            'external_message_id' => $externalMsgId,
            'delivery_status'     => 'sent',
            'raw'                 => $res,
        ];
    }

    /**
     * CHỨC NĂNG: Gửi hoặc duy trì/dừng trạng thái đang nhập (`typing_on` | `typing_keepalive` | `typing_off`) qua `zca-bridge`.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, string $action. OUTPUT: void.
     */
    public function sendTypingIndicator(
        InboxChannel $channel,
        InboxConversation $conversation,
        string $action = 'typing_on',
    ): void {
        if (! in_array($action, ['typing_on', 'typing_keepalive', 'typing_off'], true)) {
            return;
        }

        $conversation->loadMissing('contact');
        $threadId = trim((string) ($conversation->contact?->external_user_id ?? ''));
        if ($threadId === '') {
            return;
        }

        $threadType = strtolower(trim((string) ($conversation->thread_type ?: 'user'))) === 'group'
            ? 'group'
            : 'user';

        $options = match ($action) {
            'typing_keepalive' => [
                'action'      => 'typing_on',
                'keepalive'   => true,
                'interval_ms' => 3500,
                'ttl_ms'      => max(20, app(\Modules\OmniInbox\Services\OmniInboxConfigService::class)->aiTimeoutSeconds() + 15) * 1000,
            ],
            'typing_off' => [
                'action' => 'typing_off',
            ],
            default => [],
        };

        try {
            $this->bridge->sendTyping($channel, $threadId, $threadType, $options);
        } catch (Throwable) {
            // Best-effort: lỗi typing tuyệt đối không được chặn luồng gửi tin chính.
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra trạng thái phiên Zalo Cá nhân đang chạy trên `zca-bridge`.
     * INPUT: InboxChannel $channel.
     * OUTPUT: array{ok: bool, message: string, profile?: array<string, mixed>}.
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array
    {
        try {
            $status = $this->bridge->getSessionStatus($channel, consumeCredentials: false);
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'message' => $e->getMessage(),
            ];
        }

        $state = (string) ($status['state'] ?? 'disconnected');
        if ($state !== 'connected') {
            $detail = ! empty($status['last_error']) ? " ({$status['last_error']})" : '';

            return [
                'ok'      => false,
                'message' => "Phiên Zalo Cá nhân đang ở trạng thái [{$state}]{$detail}. Vui lòng quét lại mã QR hoặc khôi phục phiên.",
            ];
        }

        $ownUid = (string) ($status['own_uid'] ?? $channel->external_channel_id ?? '');
        $displayName = (string) ($status['display_name'] ?? $channel->name);

        return [
            'ok'      => true,
            'message' => "Kết nối Zalo Cá nhân \"{$displayName}\" (UID: {$ownUid}) thành công.",
            'profile' => [
                'id'         => $ownUid !== '' ? $ownUid : null,
                'name'       => $displayName,
                'avatar_url' => isset($status['avatar_url']) ? (string) $status['avatar_url'] : null,
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Yêu cầu `zca-bridge` tạo mã QR đăng nhập mới cho kênh.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function startQrLogin(InboxChannel $channel): array
    {
        $channel->forceFill([
            'auth_type' => ChannelAuthType::QrSession->value,
        ])->save();

        return $this->bridge->startQrLogin($channel);
    }

    /**
     * CHỨC NĂNG: Poll trạng thái quét QR; nếu đã kết nối và có `credentials` mới thì mã hóa lưu Vault.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function pollQrStatus(InboxChannel $channel): array
    {
        $status = $this->bridge->getSessionStatus($channel, consumeCredentials: true);
        $credentials = is_array($status['credentials'] ?? null) ? $status['credentials'] : null;

        if (($status['state'] ?? '') === 'connected' && $credentials !== null) {
            $ownUid = trim((string) ($status['own_uid'] ?? $channel->external_channel_id ?? ''));

            $this->tokens->writeCredentials($channel, array_filter([
                'cookie'           => $credentials['cookie'] ?? null,
                'imei'             => $credentials['imei'] ?? null,
                'user_agent'       => $credentials['user_agent'] ?? null,
                'own_uid'          => $ownUid !== '' ? $ownUid : null,
                'session_saved_at' => now()->toIso8601String(),
            ], static fn ($v): bool => $v !== null && $v !== ''), merge: true);

            $updates = [
                'auth_type'     => ChannelAuthType::QrSession->value,
                'status'        => ChannelStatus::Active->value,
                'settings_json' => $this->buildCleanedAutoRestoreSettings($channel, false),
            ];
            if ($ownUid !== '') {
                $this->releaseArchivedExternalChannelId((string) $channel->platform, $ownUid);
                $updates['external_channel_id'] = $ownUid;
            }
            if (! empty($status['avatar_url'])) {
                $updates['avatar_url'] = (string) $status['avatar_url'];
            }
            if (trim((string) $channel->name) === '' && ! empty($status['display_name'])) {
                $updates['name'] = (string) $status['display_name'];
            }
            $channel->forceFill($updates)->save();

            unset($status['credentials']);
        }

        return $status;
    }

    /**
     * CHỨC NĂNG: Gửi credentials đã lưu từ `CredentialVault` sang `zca-bridge` để khôi phục phiên.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
     *
     * @return array<string, mixed>
     */
    public function restoreSession(InboxChannel $channel): array
    {
        $creds = $this->tokens->readCredentials($channel);
        $cookie = $creds['cookie'] ?? null;
        $imei = trim((string) ($creds['imei'] ?? ''));
        $userAgent = trim((string) ($creds['user_agent'] ?? ''));

        if (empty($cookie) || $imei === '' || $userAgent === '') {
            throw new RuntimeException('Kênh Zalo Cá nhân chưa có dữ liệu phiên QR đã lưu. Vui lòng quét lại mã QR.');
        }

        $res = $this->bridge->restoreSession($channel, [
            'cookie'     => $cookie,
            'imei'       => $imei,
            'user_agent' => $userAgent,
        ]);

        if (($res['state'] ?? '') === 'connected') {
            $updates = [
                'status'        => ChannelStatus::Active->value,
                'settings_json' => $this->buildCleanedAutoRestoreSettings($channel, false),
            ];
            if (! empty($res['own_uid']) && ! $channel->external_channel_id) {
                $updates['external_channel_id'] = (string) $res['own_uid'];
            }
            if (! empty($res['avatar_url'])) {
                $updates['avatar_url'] = (string) $res['avatar_url'];
            }
            $channel->forceFill($updates)->save();
        }

        return $res;
    }

    /**
     * CHỨC NĂNG: Ngắt phiên WebSocket hiện tại trên `zca-bridge` và đánh dấu ngắt thủ công.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function disconnectSession(InboxChannel $channel): array
    {
        $res = $this->bridge->disconnectSession($channel);

        $channel->forceFill([
            'settings_json' => $this->buildCleanedAutoRestoreSettings($channel, true),
        ])->save();

        return $res;
    }

    /**
     * CHỨC NĂNG: Tra cứu người dùng Zalo theo số điện thoại thông qua `zca-bridge`.
     * INPUT: InboxChannel $channel, string $phone. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function findUserByPhone(InboxChannel $channel, string $phone): array
    {
        return $this->bridge->findUser($channel, $phone);
    }

    /**
     * CHỨC NĂNG: Lấy tên và ảnh đại diện của người dùng hoặc nhóm Zalo theo `thread_id` từ `zca-bridge`.
     * INPUT: InboxChannel $channel, string $externalUserId.
     * OUTPUT: ?array{name?: ?string, avatar_url?: ?string}.
     *
     * @return array{name?: ?string, avatar_url?: ?string}|null
     */
    public function fetchSenderProfile(InboxChannel $channel, string $externalUserId): ?array
    {
        $threadId = trim($externalUserId);
        if ($threadId === '') {
            return null;
        }

        $threadType = InboxConversation::query()
            ->where('inbox_channel_id', $channel->id)
            ->whereHas('contact', static fn ($q) => $q->where('external_user_id', $threadId))
            ->value('thread_type');

        try {
            $res = $this->bridge->getProfile(
                $channel,
                $threadId,
                is_string($threadType) && $threadType !== '' ? $threadType : null,
            );
            $profile = is_array($res['profile'] ?? null) ? $res['profile'] : null;
            if ($profile === null) {
                return null;
            }

            $name = isset($profile['name']) && is_string($profile['name']) ? trim($profile['name']) : null;
            $avatarUrl = isset($profile['avatar_url']) && is_string($profile['avatar_url']) ? trim($profile['avatar_url']) : null;

            if (($name === null || $name === '') && ($avatarUrl === null || $avatarUrl === '')) {
                return null;
            }

            return array_filter([
                'name'       => $name !== '' ? $name : null,
                'avatar_url' => $avatarUrl !== '' ? $avatarUrl : null,
            ], static fn ($v): bool => $v !== null);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Lấy danh sách toàn bộ thành viên trong nhóm Zalo Cá nhân (live từ `zca-bridge`,
     * fallback lịch sử tin nhắn nếu phiên bridge tạm ngắt) kèm gắn nhãn Trợ lý AI / Chủ shop / Khách hàng.
     * INPUT: InboxChannel $channel, InboxConversation $conversation.
     * OUTPUT: array{group: array<string, mixed>, members: list<array<string, mixed>>, source: string}.
     *
     * @return array{group: array<string, mixed>, members: list<array<string, mixed>>, source: string}
     */
    public function fetchGroupMembers(InboxChannel $channel, InboxConversation $conversation): array
    {
        $conversation->loadMissing('contact');
        $groupId = trim((string) ($conversation->contact?->external_user_id ?? ''));
        $ownUid = trim((string) ($this->tokens->getCredential($channel, 'own_uid') ?? $channel->external_channel_id ?? ''));
        $ownerUids = $this->resolveOwnerUids($channel);

        $groupMeta = [
            'id'           => $groupId,
            'name'         => $conversation->contact?->display_name,
            'avatar_url'   => $conversation->contact?->avatar_url,
            'total_member' => 0,
        ];
        $members = [];
        $source = 'history_fallback';

        if ($groupId !== '') {
            try {
                $res = $this->bridge->getGroupMembers($channel, $groupId);
                if (is_array($res['group'] ?? null)) {
                    $groupMeta = array_merge($groupMeta, array_filter([
                        'name'         => $res['group']['name'] ?? null,
                        'avatar_url'   => $res['group']['avatar_url'] ?? null,
                        'total_member' => isset($res['group']['total_member']) ? (int) $res['group']['total_member'] : null,
                    ], static fn ($v): bool => $v !== null));
                }

                foreach ((array) ($res['members'] ?? []) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $uid = trim((string) ($item['uid'] ?? ''));
                    if ($uid === '') {
                        continue;
                    }
                    $isSelf = ! empty($item['is_self']) || ($ownUid !== '' && $uid === $ownUid);
                    $isOwner = ! $isSelf && in_array($uid, $ownerUids, true);

                    $members[] = [
                        'uid'          => $uid,
                        'display_name' => trim((string) ($item['display_name'] ?? '')) ?: ('Thành viên ' . substr($uid, -6)),
                        'avatar_url'   => ! empty($item['avatar_url']) ? (string) $item['avatar_url'] : null,
                        'group_role'   => (string) ($item['group_role'] ?? 'member'),
                        'is_assistant' => $isSelf,
                        'is_owner'     => $isOwner,
                        'role_label'   => $isSelf ? 'Trợ lý AI' : ($isOwner ? 'Chủ shop' : 'Khách hàng'),
                    ];
                }
                $source = 'live';
            } catch (Throwable) {
                $members = [];
            }
        }

        if ($members === []) {
            $seen = [];
            $msgs = $conversation->messages()->orderByDesc('id')->limit(120)->get(['platform_payload_json']);
            foreach ($msgs as $msg) {
                $payload = is_array($msg->platform_payload_json) ? $msg->platform_payload_json : [];
                $uid = trim((string) ($payload['sender_uid'] ?? ''));
                if ($uid === '' || isset($seen[$uid])) {
                    continue;
                }
                $seen[$uid] = true;
                $isSelf = ! empty($payload['is_self']) || ($ownUid !== '' && $uid === $ownUid) || ($payload['sender_role'] ?? null) === 'assistant';
                $isOwner = ! $isSelf && (in_array($uid, $ownerUids, true) || ($payload['sender_role'] ?? null) === 'owner');
                $members[] = [
                    'uid'          => $uid,
                    'display_name' => trim((string) ($payload['sender_name'] ?? '')) ?: ('Thành viên ' . substr($uid, -6)),
                    'avatar_url'   => ! empty($payload['sender_avatar']) ? (string) $payload['sender_avatar'] : null,
                    'group_role'   => 'member',
                    'is_assistant' => $isSelf,
                    'is_owner'     => $isOwner,
                    'role_label'   => $isSelf ? 'Trợ lý AI' : ($isOwner ? 'Chủ shop' : 'Khách hàng'),
                ];
            }
        }

        usort($members, static function (array $a, array $b): int {
            $rank = static fn (array $m): int => $m['is_assistant']
                ? 0
                : ($m['is_owner'] ? 1 : ($m['group_role'] === 'creator' ? 2 : ($m['group_role'] === 'admin' ? 3 : 4)));

            $cmp = $rank($a) <=> $rank($b);

            return $cmp !== 0 ? $cmp : strcmp((string) $a['display_name'], (string) $b['display_name']);
        });

        $groupMeta['total_member'] = max((int) ($groupMeta['total_member'] ?? 0), count($members));

        return [
            'group'   => $groupMeta,
            'members' => $members,
            'source'  => $source,
        ];
    }

    /**
     * CHỨC NĂNG: Đọc danh sách UID Zalo của chủ shop / nhân viên nội bộ từ `settings_json`.
     * INPUT: InboxChannel $channel. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    private function resolveOwnerUids(InboxChannel $channel): array
    {
        $raw = data_get($channel->settings_json, 'owner_zalo_uids', []);
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($uid): string => trim((string) $uid), $raw),
            static fn (string $uid): bool => $uid !== '',
        )));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa URL đính kèm tương đối (`/storage/...`) thành URL đầy đủ `http(s)://...`
     * để `zca-bridge` tải được Buffer trên cả local lẫn VPS.
     * INPUT: string $rawUrl. OUTPUT: string.
     */
    private function resolveAbsoluteAttachmentUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '') {
            return '';
        }

        if (preg_match('/^https?:\/\//i', $url) === 1) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }

        $baseUrl = rtrim(trim((string) (
            config('omniinbox.zca_bridge.webhook_base_url')
            ?: config('app.url')
            ?: url('/')
        )), '/');

        if ($baseUrl === '' || preg_match('/^https?:\/\//i', $baseUrl) !== 1) {
            return url($url);
        }

        return $baseUrl . '/' . ltrim($url, '/');
    }

    /**
     * CHỨC NĂNG: Giải phóng `external_channel_id` đang bị bản ghi đã xóa mềm nắm giữ để tránh lỗi SQL 1062 khi quét lại QR.
     * INPUT: string $platform, string $externalChannelId. OUTPUT: void.
     */
    private function releaseArchivedExternalChannelId(string $platform, string $externalChannelId): void
    {
        InboxChannel::onlyTrashed()
            ->where('platform', $platform)
            ->where('external_channel_id', $externalChannelId)
            ->get()
            ->each(static function (InboxChannel $trashed): void {
                $settings = $trashed->settings_json ?? [];
                $settings['archived_external_channel_id'] = $trashed->external_channel_id;
                $trashed->forceFill([
                    'external_channel_id' => null,
                    'settings_json'       => $settings,
                ])->save();
            });
    }

    /**
     * CHỨC NĂNG: Xóa bộ đếm lỗi/dừng auto-restore trong `settings_json` và cập nhật cờ ngắt thủ công.
     * INPUT: InboxChannel $channel, bool $manualDisconnect. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    private function buildCleanedAutoRestoreSettings(InboxChannel $channel, bool $manualDisconnect): array
    {
        $settings = is_array($channel->settings_json) ? $channel->settings_json : [];
        unset(
            $settings['zca_manual_disconnect'],
            $settings['zca_auto_restore_attempts'],
            $settings['zca_auto_restore_stopped'],
            $settings['zca_auto_restore_last_attempt_at'],
            $settings['zca_auto_restore_last_error'],
        );

        if ($manualDisconnect) {
            $settings['zca_manual_disconnect'] = true;
        }

        return $settings;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách `@mention` hợp lệ gửi sang `zca-bridge` cho Nhóm Zalo.
     * INPUT: mixed $rawMentions. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    private function sanitizeOutgoingMentions(mixed $rawMentions): array
    {
        if (! is_array($rawMentions)) {
            return [];
        }

        $mentions = [];
        foreach ($rawMentions as $item) {
            if (! is_array($item)) {
                continue;
            }
            $uid = trim((string) ($item['uid'] ?? ''));
            if ($uid === '') {
                continue;
            }

            $entry = [
                'uid' => $uid,
                'pos' => max(0, (int) ($item['pos'] ?? 0)),
                'len' => max(0, (int) ($item['len'] ?? 0)),
            ];
            if (! empty($item['mention_text']) && is_string($item['mention_text'])) {
                $entry['mention_text'] = $item['mention_text'];
                if ($entry['len'] <= 0) {
                    $entry['len'] = mb_strlen($entry['mention_text'], 'UTF-8');
                }
            }
            if ($entry['len'] > 0 || ! empty($entry['mention_text'])) {
                $mentions[] = $entry;
            }
        }

        return $mentions;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa payload `quote_meta` gửi sang `zca-bridge` cho API Reply Quote Zalo.
     * INPUT: mixed $rawQuoteOption (`platformOptions['quote']`). OUTPUT: ?array<string, mixed>.
     *
     * @return array<string, mixed>|null
     */
    private function sanitizeOutgoingQuote(mixed $rawQuoteOption): ?array
    {
        if (! is_array($rawQuoteOption)) {
            return null;
        }

        $meta = is_array($rawQuoteOption['quote_meta'] ?? null)
            ? $rawQuoteOption['quote_meta']
            : $rawQuoteOption;

        $uidFrom = trim((string) ($meta['uidFrom'] ?? ''));
        $msgId = trim((string) ($meta['msgId'] ?? ''));
        $cliMsgId = trim((string) ($meta['cliMsgId'] ?? ''));
        $msgType = trim((string) ($meta['msgType'] ?? 'webchat'));
        $ts = trim((string) ($meta['ts'] ?? ''));

        if ($uidFrom === '' || $msgId === '' || $cliMsgId === '' || $ts === '') {
            return null;
        }
        if ($msgType === 'group.poll') {
            return null;
        }

        $content = $meta['content'] ?? ($rawQuoteOption['content'] ?? '');
        if ($msgType === 'webchat' && ! is_string($content)) {
            return null;
        }

        return [
            'uidFrom'  => $uidFrom,
            'msgId'    => $msgId,
            'cliMsgId' => $cliMsgId,
            'msgType'  => $msgType !== '' ? $msgType : 'webchat',
            'ts'       => $ts,
            'content'  => $content ?? '',
            'ttl'      => isset($meta['ttl']) && is_numeric($meta['ttl']) ? max(0, (int) $meta['ttl']) : 0,
        ];
    }
}
