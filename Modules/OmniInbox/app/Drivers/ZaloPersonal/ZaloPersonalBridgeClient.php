<?php

namespace Modules\OmniInbox\Drivers\ZaloPersonal;

use Illuminate\Support\Facades\Http;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: HTTP Client giao tiếp nội bộ giữa `ZaloPersonalDriver`
 * (Laravel) và dịch vụ Node.js Sidecar `services/zca-bridge`.
 * =====================================================================
 *
 * Bảo vệ mọi request bằng header `X-Bridge-Secret` (ưu tiên cấu hình riêng
 * trên kênh, fallback sang `config('omniinbox.zca_bridge.secret')`), kiểm tra
 * trạng thái HTTP/JSON và ném `RuntimeException` rõ ràng bằng tiếng Việt.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - health(): kiểm tra `GET /health` của Bridge.
 * - startQrLogin(InboxChannel $channel, array $options): gọi `POST /sessions/{code}/qr`.
 * - getSessionStatus(InboxChannel $channel, bool $consumeCredentials): gọi `GET /sessions/{code}/status`.
 * - restoreSession(InboxChannel $channel, array $credentials, array $options): gọi `POST /sessions/{code}/restore`.
 * - disconnectSession(InboxChannel $channel): gọi `POST /sessions/{code}/disconnect`.
 * - sendMessage(InboxChannel $channel, array $payload): gọi `POST /sessions/{code}/send`.
 * - sendTyping(InboxChannel $channel, string $threadId, string $threadType): gọi `POST /sessions/{code}/typing`.
 * - findUser(InboxChannel $channel, string $phone): gọi `POST /sessions/{code}/find-user`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel` và tham số lệnh phiên / gửi tin nhắn.
 * - OUTPUT: Mảng JSON phản hồi từ `zca-bridge`; ném `RuntimeException` khi lỗi.
 * =====================================================================
 */
class ZaloPersonalBridgeClient
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra tiến trình `zca-bridge` có đang hoạt động hay không.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $response = Http::timeout($this->timeoutSeconds())
            ->acceptJson()
            ->get($this->bridgeUrl('/health'));

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            throw new RuntimeException('Không kết nối được dịch vụ zca-bridge (HTTP ' . $response->status() . ').');
        }

        return $json;
    }

    /**
     * CHỨC NĂNG: Yêu cầu `zca-bridge` khởi tạo mã QR đăng nhập mới cho kênh.
     * INPUT: InboxChannel $channel, array<string, mixed> $options. OUTPUT: array<string, mixed>.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function startQrLogin(InboxChannel $channel, array $options = []): array
    {
        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/qr", array_filter([
            'user_agent'     => $options['user_agent'] ?? null,
            'webhook_url'    => $this->channelWebhookUrl($channel),
            'webhook_secret' => $this->resolveWebhookSecret($channel),
        ], static fn ($v): bool => $v !== null && $v !== ''));
    }

    /**
     * CHỨC NĂNG: Lấy trạng thái phiên hiện tại từ `zca-bridge` (có thể nhận credentials 1 lần).
     * INPUT: InboxChannel $channel, bool $consumeCredentials. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function getSessionStatus(InboxChannel $channel, bool $consumeCredentials = false): array
    {
        $secret = $this->requireBridgeSecret($channel);

        $response = Http::timeout($this->timeoutSeconds())
            ->withHeaders(['X-Bridge-Secret' => $secret])
            ->acceptJson()
            ->get($this->bridgeUrl("/sessions/{$this->encodeCode($channel)}/status"), [
                'consume_credentials' => $consumeCredentials ? '1' : '0',
            ]);

        return $this->unwrapResponse($response->status(), $response->json(), 'Kiểm tra trạng thái phiên Zalo cá nhân');
    }

    /**
     * CHỨC NĂNG: Gửi credentials đã lưu sang `zca-bridge` để khôi phục listener WebSocket.
     * INPUT: InboxChannel $channel, array<string, mixed> $credentials, array<string, mixed> $options.
     * OUTPUT: array<string, mixed>.
     *
     * @param  array<string, mixed>  $credentials
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function restoreSession(InboxChannel $channel, array $credentials, array $options = []): array
    {
        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/restore", array_filter([
            'credentials'    => $credentials,
            'webhook_url'    => $options['webhook_url'] ?? $this->channelWebhookUrl($channel),
            'webhook_secret' => $options['webhook_secret'] ?? $this->resolveWebhookSecret($channel),
        ], static fn ($v): bool => $v !== null && $v !== ''));
    }

    /**
     * CHỨC NĂNG: Ngắt phiên `zca-js` đang chạy cho kênh trên `zca-bridge`.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function disconnectSession(InboxChannel $channel): array
    {
        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/disconnect", []);
    }

    /**
     * CHỨC NĂNG: Gửi tin nhắn văn bản hoặc đính kèm tới User/Group qua `zca-bridge`.
     * INPUT: InboxChannel $channel, array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sendMessage(InboxChannel $channel, array $payload): array
    {
        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/send", $payload);
    }

    /**
     * CHỨC NĂNG: Gửi hoặc dừng trạng thái đang soạn tin (`sendTypingEvent` / keepalive) sang `zca-bridge`.
     * INPUT: InboxChannel $channel, string $threadId, string $threadType, array<string, mixed> $options.
     * OUTPUT: array<string, mixed>.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function sendTyping(
        InboxChannel $channel,
        string $threadId,
        string $threadType = 'user',
        array $options = [],
    ): array {
        $payload = [
            'thread_id'   => $threadId,
            'thread_type' => $threadType,
        ];

        if (isset($options['action'])) {
            $payload['action'] = (string) $options['action'];
        }
        if (array_key_exists('keepalive', $options)) {
            $payload['keepalive'] = (bool) $options['keepalive'];
        }
        if (isset($options['interval_ms'])) {
            $payload['interval_ms'] = (int) $options['interval_ms'];
        }
        if (isset($options['ttl_ms'])) {
            $payload['ttl_ms'] = (int) $options['ttl_ms'];
        }

        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/typing", $payload);
    }

    /**
     * CHỨC NĂNG: Tra cứu tài khoản Zalo theo số điện thoại thông qua `zca-bridge`.
     * INPUT: InboxChannel $channel, string $phone. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function findUser(InboxChannel $channel, string $phone): array
    {
        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/find-user", [
            'phone' => $phone,
        ]);
    }

    /**
     * CHỨC NĂNG: Tra cứu tên & avatar người dùng hoặc nhóm Zalo theo `thread_id` thông qua `zca-bridge`.
     * INPUT: InboxChannel $channel, string $threadId, ?string $threadType. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function getProfile(InboxChannel $channel, string $threadId, ?string $threadType = null): array
    {
        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/profile", array_filter([
            'thread_id'   => $threadId,
            'thread_type' => $threadType,
        ], static fn ($v): bool => $v !== null && $v !== ''));
    }

    /**
     * CHỨC NĂNG: Lấy đầy đủ danh sách thành viên nhóm Zalo thông qua `zca-bridge`.
     * INPUT: InboxChannel $channel, string $groupId. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function getGroupMembers(InboxChannel $channel, string $groupId): array
    {
        return $this->postJson($channel, "/sessions/{$this->encodeCode($channel)}/group-members", [
            'group_id' => $groupId,
        ]);
    }

    /**
     * CHỨC NĂNG: Thực hiện HTTP POST JSON kèm `X-Bridge-Secret` và chuẩn hóa lỗi trả về.
     * INPUT: InboxChannel $channel, string $path, array<string, mixed> $body.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function postJson(InboxChannel $channel, string $path, array $body): array
    {
        $secret = $this->requireBridgeSecret($channel);

        $response = Http::timeout($this->timeoutSeconds())
            ->withHeaders(['X-Bridge-Secret' => $secret])
            ->asJson()
            ->acceptJson()
            ->post($this->bridgeUrl($path), $body);

        return $this->unwrapResponse($response->status(), $response->json(), 'Giao tiếp zca-bridge');
    }

    /**
     * CHỨC NĂNG: Kiểm tra HTTP status & cờ `ok` từ JSON phản hồi của Bridge.
     * INPUT: int $status, mixed $json, string $actionLabel.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
     *
     * @return array<string, mixed>
     */
    protected function unwrapResponse(int $status, mixed $json, string $actionLabel): array
    {
        if ($status >= 200 && $status < 300 && is_array($json) && (($json['ok'] ?? true) !== false)) {
            return $json;
        }

        $msg = is_array($json) && ! empty($json['message'])
            ? (string) $json['message']
            : ('HTTP ' . $status);

        throw new RuntimeException("{$actionLabel} thất bại: {$msg}");
    }

    /**
     * CHỨC NĂNG: Lấy khóa bí mật `X-Bridge-Secret` (ưu tiên theo kênh, fallback cấu hình hệ thống).
     * INPUT: InboxChannel $channel. OUTPUT: string. EXCEPTION: RuntimeException.
     */
    protected function requireBridgeSecret(InboxChannel $channel): string
    {
        $candidates = [
            $this->tokens->getCredential($channel, 'bridge_secret'),
            config('omniinbox.zca_bridge.secret'),
        ];

        foreach ($candidates as $candidate) {
            $secret = trim((string) ($candidate ?? ''));
            if ($secret !== '') {
                return $secret;
            }
        }

        throw new RuntimeException('Chưa cấu hình OMNI_INBOX_ZCA_BRIDGE_SECRET để xác thực với zca-bridge.');
    }

    /**
     * CHỨC NĂNG: Lấy khóa bí mật ký HMAC Webhook đẩy ngược từ Bridge về Laravel.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    public function resolveWebhookSecret(InboxChannel $channel): ?string
    {
        $candidates = [
            $this->tokens->getCredential($channel, 'bridge_secret'),
            config('omniinbox.zca_bridge.webhook_hmac_secret'),
            config('omniinbox.zca_bridge.secret'),
        ];

        foreach ($candidates as $candidate) {
            $secret = trim((string) ($candidate ?? ''));
            if ($secret !== '') {
                return $secret;
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Tạo URL Webhook nội bộ cho kênh khi có khai báo `OMNI_INBOX_ZCA_WEBHOOK_BASE_URL`;
     * nếu để trống trả `null` để `zca-bridge` tự dùng `LARAVEL_BASE_URL` nội bộ (tránh bị đè bởi host trình duyệt/Cloudflare).
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    protected function channelWebhookUrl(InboxChannel $channel): ?string
    {
        $baseUrl = rtrim(trim((string) config('omniinbox.zca_bridge.webhook_base_url', '')), '/');
        if ($baseUrl === '') {
            return null;
        }

        return "{$baseUrl}/api/v1/webhooks/omni-inbox/{$channel->platform}/{$channel->code}";
    }

    /**
     * CHỨC NĂNG: Mã hóa an toàn `channel->code` vào đường dẫn API Bridge.
     * INPUT: InboxChannel $channel. OUTPUT: string.
     */
    protected function encodeCode(InboxChannel $channel): string
    {
        return rawurlencode((string) $channel->code);
    }

    /**
     * CHỨC NĂNG: Nối URL gốc của dịch vụ `zca-bridge` với path cụ thể.
     * INPUT: string $path. OUTPUT: string.
     */
    protected function bridgeUrl(string $path): string
    {
        $base = rtrim((string) config('omniinbox.zca_bridge.url', 'http://127.0.0.1:3099'), '/');

        return $base . '/' . ltrim($path, '/');
    }

    /**
     * CHỨC NĂNG: Thời gian timeout HTTP sang `zca-bridge` (mặc định 15 giây).
     * INPUT: không. OUTPUT: int.
     */
    protected function timeoutSeconds(): int
    {
        return max(3, (int) config('omniinbox.zca_bridge.timeout_seconds', 15));
    }
}
