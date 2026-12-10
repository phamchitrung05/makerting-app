<?php

namespace Modules\OmniInbox\Drivers\Facebook;

use Illuminate\Support\Facades\Http;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: HTTP Client giao tiếp Meta Facebook Graph API cho Messenger.
 * =====================================================================
 * Gói gọn toàn bộ lời gọi Graph API (kiểm tra kết nối Page `/me` + fallback
 * `/me/picture`, lấy hồ sơ khách theo PSID + fallback `/{page_id}/conversations`,
 * gửi payload `/me/messages`, ghép URL theo version và đọc Page Access Token).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - testConnection()                 : Kiểm tra Page Access Token qua `/me` hoặc fallback `/me/picture`.
 * - fetchSenderProfile()             : Lấy tên & ảnh đại diện khách theo PSID.
 * - fetchNameFromPageConversations() : Fallback lấy tên khách từ `/{page_id}/conversations`.
 * - postGraphMessages()              : Gửi POST `/me/messages` và chuẩn hóa lỗi `[FB #code]`.
 * - sendSenderAction()               : Gửi `sender_action` (`typing_on`/`typing_off`/`mark_seen`) best-effort.
 * - resolvePageAccessToken()         : Đọc `page_access_token` (fallback `access_token`) đã giải mã.
 * - graphUrl()                       : Ghép URL đầy đủ theo `graph_base_url` và `graph_version`.
 * =====================================================================
 */
class FacebookGraphClient
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra Page Access Token qua Graph API `/me` (fallback `/me/picture` khi gặp lỗi #100).
     * INPUT: InboxChannel $channel.
     * OUTPUT: array{ok: bool, message: string, profile?: array<string, mixed>}.
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array
    {
        $pageAccessToken = $this->resolvePageAccessToken($channel);
        if ($pageAccessToken === null) {
            return [
                'ok'      => false,
                'message' => 'Chưa cấu hình Page Access Token cho kênh Facebook.',
            ];
        }

        $timeout = (int) config('omniinbox.facebook.timeout_seconds', 15);
        $response = Http::timeout($timeout)->get($this->graphUrl('/me'), [
            'fields'       => 'id,name,picture{url}',
            'access_token' => $pageAccessToken,
        ]);

        $json = $response->json();
        if ($response->successful() && is_array($json) && ! empty($json['id'])) {
            return [
                'ok'      => true,
                'message' => "Kết nối Fanpage \"{$json['name']}\" (ID: {$json['id']}) thành công.",
                'profile' => [
                    'id'         => (string) $json['id'],
                    'name'       => (string) ($json['name'] ?? ''),
                    'avatar_url' => data_get($json, 'picture.data.url'),
                ],
            ];
        }

        // Token sinh từ Use case "Engage with customers on Messenger" có thể chưa bật
        // `pages_read_engagement` nên `/me` trả mã lỗi #100 -> kiểm tra fallback qua `/me/picture`.
        if ((int) data_get($json, 'error.code') === 100) {
            $picResponse = Http::timeout($timeout)->get($this->graphUrl('/me/picture'), [
                'redirect'     => 0,
                'access_token' => $pageAccessToken,
            ]);
            $picJson = $picResponse->json();
            $avatarUrl = data_get($picJson, 'data.url');

            if ($picResponse->successful() && is_string($avatarUrl) && $avatarUrl !== '') {
                return [
                    'ok'      => true,
                    'message' => 'Page Access Token hợp lệ! (Lưu ý: token chỉ đang có quyền nhắn tin, chưa bật pages_read_engagement để đọc tên Page).',
                    'profile' => [
                        'id'         => $channel->external_channel_id ?: null,
                        'name'       => $channel->name,
                        'avatar_url' => $avatarUrl,
                    ],
                ];
            }
        }

        $errMsg = data_get($json, 'error.message') ?? ('HTTP ' . $response->status());

        return [
            'ok'      => false,
            'message' => "Kết nối Facebook Graph API thất bại: {$errMsg}",
        ];
    }

    /**
     * CHỨC NĂNG: Lấy tên và ảnh đại diện khách theo PSID (`GET /{psid}`, fallback `/{page_id}/conversations`).
     * INPUT: InboxChannel $channel, string $psid.
     * OUTPUT: ?array{name?: ?string, avatar_url?: ?string}.
     *
     * @return array{name?: ?string, avatar_url?: ?string}|null
     */
    public function fetchSenderProfile(InboxChannel $channel, string $psid): ?array
    {
        $token = $this->resolvePageAccessToken($channel);
        if ($token === null || $psid === '') {
            return null;
        }

        $name = null;
        $avatarUrl = null;

        try {
            $response = Http::timeout(8)->get($this->graphUrl("/{$psid}"), [
                'fields'       => 'first_name,last_name,name,profile_pic',
                'access_token' => $token,
            ]);
            if ($response->successful()) {
                $data = $response->json();
                if (is_array($data)) {
                    $resolvedName = trim((string) ($data['name'] ?? trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''))));
                    $name = $resolvedName !== '' ? $resolvedName : null;
                    $avatarUrl = isset($data['profile_pic']) && is_string($data['profile_pic']) && $data['profile_pic'] !== ''
                        ? $data['profile_pic']
                        : null;
                }
            }
        } catch (\Throwable) {
            // Tiếp tục thử fallback bên dưới nếu /{psid} thất bại
        }

        if ($name === null && ! empty($channel->external_channel_id)) {
            $name = $this->fetchNameFromPageConversations((string) $channel->external_channel_id, $psid, $token);
        }

        if ($name === null && $avatarUrl === null) {
            return null;
        }

        return [
            'name'       => $name,
            'avatar_url' => $avatarUrl,
        ];
    }

    /**
     * CHỨC NĂNG: Gửi HTTP POST tới endpoint `/me/messages` và ném lỗi kèm mã `[FB #code]` nếu thất bại.
     * INPUT: string $pageAccessToken, array<string, mixed> $body.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function postGraphMessages(string $pageAccessToken, array $body): array
    {
        $response = Http::timeout((int) config('omniinbox.facebook.timeout_seconds', 15))
            ->withQueryParameters(['access_token' => $pageAccessToken])
            ->post($this->graphUrl('/me/messages'), $body);

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            $errMsg = data_get($json, 'error.message') ?? ('HTTP ' . $response->status());
            $errCode = data_get($json, 'error.code');
            $prefix = $errCode ? "[FB #{$errCode}] " : '';

            throw new RuntimeException($prefix . $errMsg);
        }

        return $json;
    }

    /**
     * CHỨC NĂNG: Gửi `sender_action` (`typing_on`, `typing_off`, `mark_seen`) tới khách hàng Messenger.
     * Bỏ qua lỗi mạng/API (best-effort) để không làm chậm hoặc ngắt luồng AI trả lời.
     * INPUT: string $pageAccessToken, string $recipientId, string $senderAction.
     * OUTPUT: bool (true nếu Facebook xác nhận HTTP 2xx).
     */
    public function sendSenderAction(
        string $pageAccessToken,
        string $recipientId,
        string $senderAction = 'typing_on',
    ): bool {
        if ($pageAccessToken === '' || $recipientId === '') {
            return false;
        }

        try {
            $response = Http::timeout(5)
                ->withQueryParameters(['access_token' => $pageAccessToken])
                ->post($this->graphUrl('/me/messages'), [
                    'recipient'     => ['id' => $recipientId],
                    'sender_action' => $senderAction,
                ]);

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * CHỨC NĂNG: Đọc `page_access_token` (hoặc fallback `access_token`) đã giải mã của kênh.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    public function resolvePageAccessToken(InboxChannel $channel): ?string
    {
        return $this->tokens->getCredential($channel, 'page_access_token')
            ?? $this->tokens->getCredential($channel, 'access_token');
    }

    /**
     * CHỨC NĂNG: Fallback lấy tên thật khách hàng từ danh sách participants của `/{page_id}/conversations`.
     * INPUT: string $pageId, string $psid, string $token. OUTPUT: ?string.
     */
    private function fetchNameFromPageConversations(string $pageId, string $psid, string $token): ?string
    {
        try {
            $response = Http::timeout(8)->get($this->graphUrl("/{$pageId}/conversations"), [
                'platform'     => 'messenger',
                'user_id'      => $psid,
                'fields'       => 'id,participants',
                'access_token' => $token,
            ]);
            if (! $response->successful()) {
                return null;
            }

            $participants = data_get($response->json(), 'data.0.participants.data', []);
            if (! is_array($participants)) {
                return null;
            }

            foreach ($participants as $participant) {
                if (! is_array($participant)) {
                    continue;
                }
                if ((string) ($participant['id'] ?? '') === $psid) {
                    $name = trim((string) ($participant['name'] ?? ''));

                    return $name !== '' ? $name : null;
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Ghép URL đầy đủ cho Facebook Graph API theo base URL và version cấu hình.
     * INPUT: string $path. OUTPUT: string URL.
     */
    private function graphUrl(string $path): string
    {
        $base = rtrim((string) config('omniinbox.facebook.graph_base_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('omniinbox.facebook.graph_version', 'v21.0'), '/');

        return "{$base}/{$version}/" . ltrim($path, '/');
    }
}
