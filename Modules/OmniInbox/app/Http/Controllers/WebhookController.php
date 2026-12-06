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
 */
class WebhookController extends Controller
{
    public function __construct(
        protected readonly InboxDriverManager $drivers,
        protected readonly InboundMessageIngestService $ingest,
    ) {}

    /**
     * GET /api/v1/webhooks/omni-inbox/{platform}/{channelCode}
     * Xác minh Webhook challenge (Meta `hub.challenge`).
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
     * POST /api/v1/webhooks/omni-inbox/{platform}/{channelCode}
     * Xác thực chữ ký nền tảng, chuẩn hóa tin nhắn vào DB và trả 200 OK ngay.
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

    private function findChannel(string $platform, string $channelCode): ?InboxChannel
    {
        return InboxChannel::query()
            ->where('platform', $platform)
            ->where('code', $channelCode)
            ->first();
    }
}
