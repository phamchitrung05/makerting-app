<?php

namespace Modules\OmniInbox\Contracts;

use Modules\OmniInbox\Models\InboxChannel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Capability interface cho các nền tảng xác thực phiên
 * qua quét mã QR (như Zalo Cá nhân qua `zca-bridge`).
 * =====================================================================
 *
 * Tách riêng khỏi `InboxChannelDriverContract` và `OAuthCapableDriverContract`
 * để các kênh đăng nhập QR giữ được luồng `start -> poll -> restore -> disconnect`
 * chuẩn hóa mà không ảnh hưởng tới Facebook Messenger hay Zalo OA.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - startQrLogin(InboxChannel $channel): khởi tạo mã QR đăng nhập mới.
 * - pollQrStatus(InboxChannel $channel): kiểm tra trạng thái quét QR & lưu credentials.
 * - restoreSession(InboxChannel $channel): khôi phục phiên từ credentials đã lưu.
 * - disconnectSession(InboxChannel $channel): ngắt phiên listener hiện tại.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : `InboxChannel`.
 * - OUTPUT: Mảng trạng thái chuẩn `{ ok, state, qr_base64?, own_uid?, ... }`.
 * =====================================================================
 */
interface QrSessionCapableDriverContract
{
    /**
     * CHỨC NĂNG: Yêu cầu nền tảng tạo phiên QR mới để người dùng quét trên điện thoại.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function startQrLogin(InboxChannel $channel): array;

    /**
     * CHỨC NĂNG: Kiểm tra trạng thái quét QR; nếu vừa kết nối xong thì lưu mã hóa credentials.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function pollQrStatus(InboxChannel $channel): array;

    /**
     * CHỨC NĂNG: Khôi phục phiên đăng nhập từ cookie/IMEI đã lưu trong `CredentialVault`.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function restoreSession(InboxChannel $channel): array;

    /**
     * CHỨC NĂNG: Ngắt phiên WebSocket đang chạy cho kênh.
     * INPUT: InboxChannel $channel. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function disconnectSession(InboxChannel $channel): array;
}
