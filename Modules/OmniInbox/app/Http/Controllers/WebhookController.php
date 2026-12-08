<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Drivers\ZaloOaDriver;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\InboundMessageIngestService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Webhook Receiver công khai tiếp nhận sự kiện từ các
 * nền tảng chat (Facebook Messenger, Zalo OA...) cho OmniInbox.
 * =====================================================================
 *
 * Route công khai không gắn `auth:sanctum`, bảo vệ bằng cơ chế verify token
 * ở request GET (Meta challenge) và kiểm tra chữ ký HMAC ở request POST.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(InboxDriverManager $drivers, InboundMessageIngestService $ingest): inject driver & ingest service.
 * - verify(Request $request, string $platform, string $channelCode): xác minh Webhook challenge GET.
 * - receive(Request $request, string $platform, string $channelCode): xác thực chữ ký POST và lưu tin nhắn.
 * - zaloTestPing(Request $request, string $channelCode): endpoint test Zalo OA luôn trả HTTP 200 (không lưu DB).
 * - findChannel(string $platform, string $channelCode): tìm kênh khớp nền tảng & mã kênh.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP GET/POST webhook từ Meta/Zalo kèm tham số `{platform}`, `{channelCode}`.
 * - OUTPUT: Plain text `hub.challenge` (GET 200) hoặc JSON `EVENT_RECEIVED` (POST 200),
 *           hoặc lỗi 403/404; side effect: lưu contact/conversation/message và kích hoạt AI debounce.
 * =====================================================================
 */
class WebhookController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo WebhookController với InboxDriverManager và InboundMessageIngestService.
     * INPUT: InboxDriverManager $drivers, InboundMessageIngestService $ingest.
     * OUTPUT: instance controller.
     */
    public function __construct(
        protected readonly InboxDriverManager $drivers,
        protected readonly InboundMessageIngestService $ingest,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Xử lý GET /api/v1/webhooks/omni-inbox/{platform}/{channelCode}
     * để xác minh Webhook challenge (Meta `hub.challenge`).
     * =====================================================================
     *
     * INPUT:
     * - $request: Request chứa `hub_mode`/`hub.mode`, `hub_verify_token`/`hub.verify_token`, `hub_challenge`/`hub.challenge`.
     * - $platform: mã nền tảng.
     * - $channelCode: mã kênh duy nhất trên URL.
     *
     * OUTPUT:
     * - Response|JsonResponse: plain text `hub.challenge` (200) hoặc lỗi 403/404.
     * =====================================================================
     */
    public function verify(Request $request, string $platform, string $channelCode): Response|JsonResponse
    {
        $channel = $this->findChannel($platform, $channelCode);
        if ($channel === null || ! $this->drivers->supports($platform)) {
            $this->logWebhookDiagnostic('verify_404', $request, $platform, $channelCode, $channel, true);

            return BaseResponse::error('Kênh webhook không tồn tại hoặc chưa hỗ trợ.', 404);
        }

        $driver = $this->drivers->driver($platform);
        if (! $driver->verifyWebhook($channel, $request)) {
            $this->logWebhookDiagnostic('verify_403', $request, $platform, $channelCode, $channel, true);

            return BaseResponse::error('Xác minh Webhook thất bại.', 403);
        }

        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? 'OK');

        return response($challenge, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xử lý POST /api/v1/webhooks/omni-inbox/{platform}/{channelCode}
     * để xác thực chữ ký, chuẩn hóa tin nhắn vào DB và phản hồi 200 OK ngay.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request chứa payload webhook và header chữ ký (vd `X-Hub-Signature-256`).
     * - $platform: mã nền tảng.
     * - $channelCode: mã kênh duy nhất trên URL.
     *
     * OUTPUT:
     * - JsonResponse: `{status: EVENT_RECEIVED, received, persisted}` (200) hoặc lỗi 403/404.
     *
     * SIDE EFFECT:
     * - Parse sự kiện qua driver và gọi `InboundMessageIngestService::ingest()` lưu DB + dispatch event.
     * =====================================================================
     */
    public function receive(Request $request, string $platform, string $channelCode): JsonResponse
    {
        $channel = $this->findChannel($platform, $channelCode);
        if ($channel === null || ! $this->drivers->supports($platform)) {
            $this->logWebhookDiagnostic('receive_404', $request, $platform, $channelCode, $channel, true);

            return BaseResponse::error('Kênh webhook không tồn tại hoặc chưa hỗ trợ.', 404);
        }

        $driver = $this->drivers->driver($platform);
        if ($driver instanceof ZaloOaDriver && ! $driver->hasWebhookSecret($channel)) {
            $this->logWebhookDiagnostic('receive_pending_secret_200', $request, $platform, $channelCode, $channel, false);

            return response()->json([
                'status'    => 'PENDING_OA_SECRET',
                'received'  => 0,
                'persisted' => 0,
            ], 200);
        }

        if (! $driver->verifyWebhook($channel, $request)) {
            $this->logWebhookDiagnostic('receive_403', $request, $platform, $channelCode, $channel, true);

            return BaseResponse::error('Chữ ký Webhook không hợp lệ.', 403);
        }

        $inboundItems = $driver->parseWebhook($channel, $request);
        $savedCount = 0;

        foreach ($inboundItems as $dto) {
            $saved = $this->ingest->ingest($channel, $dto);
            if ($saved !== null) {
                $savedCount++;
            }
        }

        if ($platform === 'zalo_oa') {
            $this->logWebhookDiagnostic('receive_ok', $request, $platform, $channelCode, $channel, false, [
                'received'  => count($inboundItems),
                'persisted' => $savedCount,
            ]);
        }

        return response()->json([
            'status'      => 'EVENT_RECEIVED',
            'received'    => count($inboundItems),
            'persisted'   => $savedCount,
        ], 200);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Endpoint test kết nối Zalo OA (ép luôn trả HTTP 200 cho GET/POST).
     * =====================================================================
     *
     * Dùng tạm khi thiết lập Webhook trên Zalo Developers (Zalo yêu cầu URL
     * trả 200 OK trước khi hoàn tất lưu/hiển thị OA Secret Key). Chỉ ghi log
     * chẩn đoán, KHÔNG bỏ qua xác thực của webhook chính và KHÔNG lưu tin vào DB.
     *
     * INPUT: Request $request, string $channelCode.
     * OUTPUT: Response|JsonResponse (HTTP 200).
     * =====================================================================
     */
    public function zaloTestPing(Request $request, string $channelCode): Response|JsonResponse
    {
        $channel = $this->findChannel('zalo_oa', $channelCode);
        $this->logWebhookDiagnostic('zalo_test_ping_200', $request, 'zalo_oa', $channelCode, $channel, false);

        if ($request->isMethod('GET')) {
            $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? 'OK');

            return response($challenge, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response()->json([
            'status' => 'EVENT_RECEIVED',
            'mode'   => 'test_ping',
        ], 200);
    }

    /**
     * CHỨC NĂNG: Tìm bản ghi `InboxChannel` khớp đồng thời `platform` và `code`.
     * INPUT: string $platform, string $channelCode. OUTPUT: ?InboxChannel.
     */
    private function findChannel(string $platform, string $channelCode): ?InboxChannel
    {
        return InboxChannel::query()
            ->where('platform', $platform)
            ->where('code', $channelCode)
            ->first();
    }

    /**
     * CHỨC NĂNG: Ghi log chẩn đoán webhook không chứa bí mật để kiểm tra header/payload thực tế từ nền tảng gửi về.
     * INPUT: string $stage, Request $request, string $platform, string $channelCode, ?InboxChannel $channel, bool $warning, array $extra. OUTPUT: void.
     */
    private function logWebhookDiagnostic(
        string $stage,
        Request $request,
        string $platform,
        string $channelCode,
        ?InboxChannel $channel,
        bool $warning,
        array $extra = []
    ): void {
        $rawBody = (string) $request->getContent();
        $decoded = json_decode($rawBody, true);
        $decodedArray = is_array($decoded) ? $decoded : [];

        $query = $request->query();
        foreach (['verify_token', 'hub_verify_token', 'hub.verify_token', 'access_token', 'token'] as $sensitiveKey) {
            if (array_key_exists($sensitiveKey, $query)) {
                $query[$sensitiveKey] = '[REDACTED]';
            }
        }

        $context = array_merge([
            'stage'                   => $stage,
            'method'                  => $request->method(),
            'platform'                => $platform,
            'channel_code'            => $channelCode,
            'channel_found'           => $channel !== null,
            'channel_ext_id'          => $channel?->ext_id,
            'user_agent'              => (string) $request->userAgent(),
            'content_type'            => (string) $request->header('Content-Type', ''),
            'query'                   => $query,
            'x_zevent_signature'      => $request->header('X-ZEvent-Signature'),
            'x_hub_signature_present' => $request->hasHeader('X-Hub-Signature-256') || $request->hasHeader('X-Hub-Signature'),
            'body_len'                => strlen($rawBody),
            'raw_body_preview'        => Str::limit($rawBody, 1500),
            'decoded_keys'            => array_keys($decodedArray),
            'event_name'              => $decodedArray['event_name'] ?? null,
            'app_id'                  => $decodedArray['app_id'] ?? null,
            'timestamp'               => $decodedArray['timestamp'] ?? null,
        ], $extra);

        if ($warning) {
            Log::warning('OmniInbox webhook diagnostic', $context);
        } else {
            Log::info('OmniInbox webhook diagnostic', $context);
        }
    }
}
