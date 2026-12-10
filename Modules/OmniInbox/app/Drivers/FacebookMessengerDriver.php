<?php

namespace Modules\OmniInbox\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\Facebook\FacebookGraphClient;
use Modules\OmniInbox\Drivers\Facebook\FacebookWebhookParser;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\DTOs\ReplyWindowStatusDto;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver Facade tích hợp Facebook Fanpage Messenger (Graph API).
 * =====================================================================
 * Giữ nguyên toàn bộ hợp đồng `InboxChannelDriverContract`: kiểm tra cửa sổ
 * 24 giờ và điều phối gửi tin văn bản/ảnh/file/button template; ủy quyền
 * xác thực + bóc tách Webhook sang `FacebookWebhookParser` và giao tiếp
 * Graph API sang `FacebookGraphClient`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - platform() / checkReplyWindow() / send()  : Điều phối chính của kênh Facebook Messenger.
 * - verifyWebhook() / parseWebhook()          : Ủy quyền sang FacebookWebhookParser.
 * - testConnection() / fetchSenderProfile()   : Ủy quyền sang FacebookGraphClient.
 * - baseBody() / mapButtons()                 : Helper dựng payload gửi `/me/messages`.
 * =====================================================================
 */
class FacebookMessengerDriver implements InboxChannelDriverContract, TypingIndicatorDriverContract
{
    private readonly FacebookWebhookParser $webhook;
    private readonly FacebookGraphClient $graph;

    /**
     * CHỨC NĂNG: Khởi tạo driver Facebook Messenger với ChannelTokenService, CredentialVault và 2 sub-client tùy chọn.
     * INPUT: ChannelTokenService $tokens, CredentialVault $vault, ?FacebookWebhookParser $webhook, ?FacebookGraphClient $graph.
     * OUTPUT: instance driver.
     */
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
        ?FacebookWebhookParser $webhook = null,
        ?FacebookGraphClient $graph = null,
    ) {
        $this->webhook = $webhook ?? new FacebookWebhookParser($tokens, $vault);
        $this->graph = $graph ?? new FacebookGraphClient($tokens);
    }

    /**
     * CHỨC NĂNG: Trả về mã nền tảng tương ứng trong enum `InboxPlatform`.
     * INPUT: không. OUTPUT: string ('facebook_messenger').
     */
    public function platform(): string
    {
        return InboxPlatform::FacebookMessenger->value;
    }

    /**
     * CHỨC NĂNG: Xác minh Webhook GET (`hub.verify_token`) và POST (`X-Hub-Signature-256`).
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: bool.
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool
    {
        return $this->webhook->verifyWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Bóc tách payload Webhook `object=page` thành danh sách `InboundMessageDto`.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: list<InboundMessageDto>.
     *
     * @return list<\Modules\OmniInbox\DTOs\InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array
    {
        return $this->webhook->parseWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Kiểm tra cửa sổ phản hồi miễn phí 24 giờ kể từ tin cuối của khách.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ReplyWindowStatusDto.
     */
    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto
    {
        if ($conversation->last_customer_message_at === null) {
            return new ReplyWindowStatusDto(
                canSendFreeReply: false,
                requiresTagOrTemplate: true,
                expiresAt: null,
                reason: 'Chưa ghi nhận tin nhắn đến từ khách hàng trên Fanpage.',
            );
        }

        $hours = (int) config('omniinbox.facebook.reply_window_hours', 24);
        $expiresAt = CarbonImmutable::instance($conversation->last_customer_message_at)->addHours($hours);
        $withinWindow = now()->lessThan($expiresAt);

        return new ReplyWindowStatusDto(
            canSendFreeReply: $withinWindow,
            requiresTagOrTemplate: ! $withinWindow,
            expiresAt: $expiresAt,
            reason: $withinWindow
                ? null
                : "Đã quá cửa sổ {$hours} giờ kể từ tin nhắn cuối của khách theo chính sách Meta Messenger.",
        );
    }

    /**
     * CHỨC NĂNG: Gửi tin nhắn văn bản, hình ảnh/file hoặc nút bấm Template qua Graph API `/me/messages`.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message.
     * OUTPUT: array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}.
     * EXCEPTION: RuntimeException nếu thiếu token, quá cửa sổ 24h không có tag, nội dung trống hoặc Graph API lỗi.
     *
     * @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}
     */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array
    {
        $pageAccessToken = $this->graph->resolvePageAccessToken($channel);
        if ($pageAccessToken === null) {
            throw new RuntimeException('Kênh Facebook Messenger chưa có Page Access Token hợp lệ.');
        }

        $window = $this->checkReplyWindow($channel, $conversation);
        $explicitTag = isset($message->platformOptions['tag']) ? trim((string) $message->platformOptions['tag']) : null;
        if (! $window->canSendFreeReply && ($explicitTag === null || $explicitTag === '')) {
            throw new RuntimeException($window->reason ?? 'Ngoài cửa sổ 24 giờ của Meta Messenger.');
        }

        $messagingType = $explicitTag ? 'MESSAGE_TAG' : (string) ($message->platformOptions['messaging_type'] ?? 'RESPONSE');
        $lastMessageId = null;
        $lastRaw = [];

        // 1. Gửi nút bấm template nếu có buttons.
        if ($message->buttons !== [] && trim((string) $message->text) !== '') {
            $body = $this->baseBody($message->recipientExternalId, $messagingType, $explicitTag);
            $body['message'] = [
                'attachment' => [
                    'type' => 'template',
                    'payload' => [
                        'template_type' => 'button',
                        'text'          => (string) $message->text,
                        'buttons'       => $this->mapButtons($message->buttons),
                    ],
                ],
            ];

            $res = $this->graph->postGraphMessages($pageAccessToken, $body);
            $lastMessageId = $res['message_id'] ?? null;
            $lastRaw = $res;
        } else {
            // 2. Gửi văn bản (nếu có).
            if (trim((string) $message->text) !== '') {
                $body = $this->baseBody($message->recipientExternalId, $messagingType, $explicitTag);
                $body['message'] = ['text' => (string) $message->text];

                $res = $this->graph->postGraphMessages($pageAccessToken, $body);
                $lastMessageId = $res['message_id'] ?? null;
                $lastRaw = $res;
            }

            // 3. Gửi từng tệp/ảnh đính kèm (hỗ trợ gửi kèm ảnh sau text).
            foreach ($message->attachments as $att) {
                $url = trim((string) ($att['url'] ?? ''));
                if ($url === '') {
                    continue;
                }
                $attType = ($att['type'] ?? 'image') === 'file' ? 'file' : 'image';

                $body = $this->baseBody($message->recipientExternalId, $messagingType, $explicitTag);
                $body['message'] = [
                    'attachment' => [
                        'type' => $attType,
                        'payload' => [
                            'url'         => $url,
                            'is_reusable' => true,
                        ],
                    ],
                ];

                $res = $this->graph->postGraphMessages($pageAccessToken, $body);
                $lastMessageId = $res['message_id'] ?? $lastMessageId;
                $lastRaw = $res;
            }
        }

        if ($lastRaw === []) {
            throw new RuntimeException('Nội dung gửi đi trống, không có văn bản hoặc tệp đính kèm.');
        }

        return [
            'external_message_id' => is_string($lastMessageId) ? $lastMessageId : null,
            'delivery_status'     => 'sent',
            'raw'                 => $lastRaw,
        ];
    }

    /**
     * CHỨC NĂNG: Gửi `sender_action` (`typing_on`/`typing_off`/`mark_seen`) tới khách trên Facebook Messenger.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, string $action.
     * OUTPUT: void. SIDE EFFECT: HTTP POST best-effort tới Graph API `/me/messages`.
     */
    public function sendTypingIndicator(
        InboxChannel $channel,
        InboxConversation $conversation,
        string $action = 'typing_on',
    ): void {
        if (! in_array($action, ['typing_on', 'typing_off', 'mark_seen'], true)) {
            return;
        }

        $pageAccessToken = $this->graph->resolvePageAccessToken($channel);
        $recipientId = trim((string) ($conversation->contact?->external_user_id ?? ''));
        if ($pageAccessToken === null || $recipientId === '') {
            return;
        }

        $this->graph->sendSenderAction($pageAccessToken, $recipientId, $action);
    }

    /**
     * CHỨC NĂNG: Kiểm tra Page Access Token qua Graph API `/me` (fallback `/me/picture`).
     * INPUT: InboxChannel $channel.
     * OUTPUT: array{ok: bool, message: string, profile?: array<string, mixed>}.
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array
    {
        return $this->graph->testConnection($channel);
    }

    /**
     * CHỨC NĂNG: Lấy tên và ảnh đại diện khách hàng theo PSID từ Facebook Graph API.
     * INPUT: InboxChannel $channel, string $psid.
     * OUTPUT: ?array{name?: ?string, avatar_url?: ?string}.
     *
     * @return array{name?: ?string, avatar_url?: ?string}|null
     */
    public function fetchSenderProfile(InboxChannel $channel, string $psid): ?array
    {
        return $this->graph->fetchSenderProfile($channel, $psid);
    }

    /**
     * CHỨC NĂNG: Tạo phần thân payload chuẩn `/me/messages` gồm `messaging_type`, `recipient` và `tag` (nếu có).
     * INPUT: string $recipientId, string $messagingType, ?string $tag. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    private function baseBody(string $recipientId, string $messagingType, ?string $tag): array
    {
        $body = [
            'messaging_type' => $messagingType,
            'recipient'      => ['id' => $recipientId],
        ];

        if ($tag !== null && $tag !== '') {
            $body['tag'] = $tag;
        }

        return $body;
    }

    /**
     * CHỨC NĂNG: Chuyển đổi danh sách tối đa 3 nút bấm sang chuẩn Button Template (`web_url` / `postback`) của Meta.
     * INPUT: list<array<string, mixed>> $buttons. OUTPUT: list<array<string, mixed>>.
     *
     * @param  list<array<string, mixed>>  $buttons
     * @return list<array<string, mixed>>
     */
    private function mapButtons(array $buttons): array
    {
        $mapped = [];
        foreach (array_slice($buttons, 0, 3) as $btn) {
            if (! is_array($btn)) {
                continue;
            }
            $title = mb_substr(trim((string) ($btn['title'] ?? 'Chọn')), 0, 20, 'UTF-8');
            if (! empty($btn['url'])) {
                $mapped[] = [
                    'type'  => 'web_url',
                    'url'   => (string) $btn['url'],
                    'title' => $title,
                ];
            } else {
                $mapped[] = [
                    'type'    => 'postback',
                    'title'   => $title,
                    'payload' => (string) ($btn['payload'] ?? $title),
                ];
            }
        }

        return $mapped;
    }
}
