<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Contracts\QrSessionCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Http\Resources\InboxChannelResource;
use Modules\OmniInbox\Models\InboxChannel;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối 4 endpoint quản lý phiên QR
 * (`start`, `status`, `restore`, `disconnect`) cho kênh Zalo Cá nhân.
 * =====================================================================
 *
 * Tách riêng khỏi `InboxChannelController` theo chuẩn Controller mỏng
 * (`BACKEND_FOLDER_NAMING_STANDARD.md`), ủy quyền toàn bộ nghiệp vụ sang
 * driver `QrSessionCapableDriverContract` qua `InboxDriverManager`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - start(Request $request, InboxChannel $channel): khởi tạo mã QR đăng nhập mới.
 * - status(Request $request, InboxChannel $channel): poll trạng thái QR & đồng bộ credentials.
 * - restore(Request $request, InboxChannel $channel): khôi phục phiên từ Vault sang Bridge.
 * - disconnect(Request $request, InboxChannel $channel): ngắt phiên đang chạy và chuyển `disconnected`.
 * - resolveQrDriver(InboxChannel $channel): kiểm tra nền tảng hỗ trợ `QrSessionCapableDriverContract`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests có `auth:sanctum` kèm `InboxChannel`.
 * - OUTPUT: JSON chuẩn `BaseResponse` gồm trạng thái QR và `InboxChannelResource`.
 * =====================================================================
 */
class ChannelQrSessionController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo controller với `InboxDriverManager`.
     * INPUT: InboxDriverManager $drivers. OUTPUT: instance controller.
     */
    public function __construct(
        protected readonly InboxDriverManager $drivers,
    ) {}

    /**
     * CHỨC NĂNG: Yêu cầu `zca-bridge` sinh mã QR đăng nhập mới cho kênh.
     * INPUT: Request $request, InboxChannel $channel. OUTPUT: JsonResponse.
     */
    public function start(Request $request, InboxChannel $channel): JsonResponse
    {
        $driver = $this->resolveQrDriver($channel);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        try {
            $result = $driver->startQrLogin($channel);
        } catch (Throwable $e) {
            return BaseResponse::error('Không tạo được mã QR: ' . $e->getMessage(), 422);
        }

        $fresh = $channel->fresh()?->loadCount('conversations') ?? $channel;

        return BaseResponse::success([
            'qr'      => $result,
            'channel' => (new InboxChannelResource($fresh))->resolve($request),
        ], 'Đã tạo mã QR đăng nhập Zalo Cá nhân');
    }

    /**
     * CHỨC NĂNG: Kiểm tra trạng thái quét QR; nếu vừa kết nối xong thì lưu credentials & trả kênh mới.
     * INPUT: Request $request, InboxChannel $channel. OUTPUT: JsonResponse.
     */
    public function status(Request $request, InboxChannel $channel): JsonResponse
    {
        $driver = $this->resolveQrDriver($channel);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        try {
            $status = $driver->pollQrStatus($channel);
        } catch (Throwable $e) {
            return BaseResponse::error('Không kiểm tra được trạng thái phiên QR: ' . $e->getMessage(), 422);
        }

        $fresh = $channel->fresh()?->loadCount('conversations') ?? $channel;

        return BaseResponse::success([
            'session' => $status,
            'channel' => (new InboxChannelResource($fresh))->resolve($request),
        ], 'Lấy trạng thái phiên QR thành công');
    }

    /**
     * CHỨC NĂNG: Khôi phục phiên WebSocket trên `zca-bridge` từ credentials đã mã hóa lưu DB.
     * INPUT: Request $request, InboxChannel $channel. OUTPUT: JsonResponse.
     */
    public function restore(Request $request, InboxChannel $channel): JsonResponse
    {
        $driver = $this->resolveQrDriver($channel);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        try {
            $result = $driver->restoreSession($channel);
        } catch (Throwable $e) {
            return BaseResponse::error('Khôi phục phiên Zalo Cá nhân thất bại: ' . $e->getMessage(), 422);
        }

        $fresh = $channel->fresh()?->loadCount('conversations') ?? $channel;

        return BaseResponse::success([
            'session' => $result,
            'channel' => (new InboxChannelResource($fresh))->resolve($request),
        ], 'Đã khôi phục phiên Zalo Cá nhân thành công');
    }

    /**
     * CHỨC NĂNG: Ngắt phiên WebSocket đang chạy trên `zca-bridge` và đánh dấu `disconnected`.
     * INPUT: Request $request, InboxChannel $channel. OUTPUT: JsonResponse.
     */
    public function disconnect(Request $request, InboxChannel $channel): JsonResponse
    {
        $driver = $this->resolveQrDriver($channel);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        try {
            $result = $driver->disconnectSession($channel);
        } catch (Throwable $e) {
            return BaseResponse::error('Ngắt phiên Zalo Cá nhân thất bại: ' . $e->getMessage(), 422);
        }

        $channel->forceFill([
            'status' => ChannelStatus::Disconnected->value,
        ])->save();

        $fresh = $channel->fresh()?->loadCount('conversations') ?? $channel;

        return BaseResponse::success([
            'session' => $result,
            'channel' => (new InboxChannelResource($fresh))->resolve($request),
        ], 'Đã ngắt kết nối phiên Zalo Cá nhân');
    }

    /**
     * CHỨC NĂNG: Kiểm tra kênh hỗ trợ `QrSessionCapableDriverContract`, trả lỗi 422 nếu không hỗ trợ.
     * INPUT: InboxChannel $channel. OUTPUT: QrSessionCapableDriverContract|JsonResponse.
     */
    protected function resolveQrDriver(InboxChannel $channel): QrSessionCapableDriverContract|JsonResponse
    {
        if (! $this->drivers->supports((string) $channel->platform)) {
            return BaseResponse::error("Nền tảng [{$channel->platform}] chưa được đăng ký driver.", 422);
        }

        $driver = $this->drivers->driver((string) $channel->platform);
        if (! $driver instanceof QrSessionCapableDriverContract) {
            return BaseResponse::error("Kênh [{$channel->name}] không hỗ trợ đăng nhập qua mã QR.", 422);
        }

        return $driver;
    }
}
