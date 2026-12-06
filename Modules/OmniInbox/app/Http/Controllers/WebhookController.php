<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Drivers\InboxDriverManager;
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
            return BaseResponse::error('Kênh webhook không tồn tại hoặc chưa hỗ trợ.', 404);
        }

        $driver = $this->drivers->driver($platform);
        if (! $driver->verifyWebhook($channel, $request)) {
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
            return BaseResponse::error('Kênh webhook không tồn tại hoặc chưa hỗ trợ.', 404);
        }

        $driver = $this->drivers->driver($platform);
        if (! $driver->verifyWebhook($channel, $request)) {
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

        return response()->json([
            'status'      => 'EVENT_RECEIVED',
            'received'    => count($inboundItems),
            'persisted'   => $savedCount,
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
}
