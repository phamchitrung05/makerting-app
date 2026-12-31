<?php

namespace Modules\OmniInbox\Services\Executive;

use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Core\Contracts\WorkflowChannelResponderContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phản hồi kênh phòng Điều hành (`executive_room`) cho
 * `AiWorkflow`, gửi báo cáo/kết quả workflow hẹn lịch vào đúng hội thoại
 * phòng Điều hành được chọn thông qua `OwnerRoomMessengerContract`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận `OwnerRoomMessengerContract`.
 * - channelType(): trả mã kênh `'executive_room'`.
 * - sendReply(): gửi nội dung chữ vào phòng Điều hành theo `$correlationId`.
 * - saveDraftForApproval(): bỏ qua vì phòng nội bộ không dùng luồng duyệt nháp.
 * - escalate(): không làm gì vì phòng Điều hành chính là kênh của chủ shop.
 * - isPausedForHuman(): luôn trả `false`.
 * =====================================================================
 */
class ExecutiveRoomWorkflowResponder implements WorkflowChannelResponderContract
{
    public const CHANNEL_TYPE = 'executive_room';

    /**
     * CHỨC NĂNG: Khởi tạo responder với dịch vụ gửi tin vào phòng Điều hành.
     * INPUT : OwnerRoomMessengerContract $rooms.
     * OUTPUT: instance `ExecutiveRoomWorkflowResponder`.
     */
    public function __construct(
        protected readonly OwnerRoomMessengerContract $rooms,
    ) {}

    /**
     * CHỨC NĂNG: Trả mã loại kênh tương quan của phòng Điều hành.
     * INPUT : Không có.
     * OUTPUT: string (`'executive_room'`).
     */
    public function channelType(): string
    {
        return self::CHANNEL_TYPE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gửi nội dung báo cáo chữ của workflow vào đúng phòng Điều hành
     * có ID là `$correlationId`.
     * =====================================================================
     * INPUT : int $correlationId (ID hội thoại phòng Điều hành), string $text,
     *         list<array<string, mixed>> $attachments (bỏ qua: báo cáo theo lịch chỉ gửi chữ),
     *         array<string, mixed> $meta.
     * OUTPUT: array{ok: bool, status: string, message_id?: ?int, reason?: string}.
     * SIDE EFFECT: Ủy quyền `OwnerRoomMessengerContract::sendToRoom()` ghi tin và dispatch job.
     * =====================================================================
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
    {
        // Báo cáo theo lịch gửi vào phòng Điều hành chỉ gửi chữ; bỏ qua `$attachments`.
        $result = $this->rooms->sendToRoom($correlationId, $text);

        if ($result['ok']) {
            return [
                'ok'         => true,
                'status'     => 'auto_sent',
                'message_id' => $result['message_id'],
            ];
        }

        return [
            'ok'     => false,
            'status' => 'skipped',
            'reason' => $result['reason'] ?? 'send_failed',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Từ chối lưu bản nháp vì phòng Điều hành nội bộ không dùng
     * quy trình chờ duyệt trước khi gửi.
     * =====================================================================
     * INPUT : int $correlationId, string $text, array $attachments, array $meta.
     * OUTPUT: array{ok: false, status: 'skipped', reason: 'draft_not_supported'}.
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
    {
        return [
            'ok'     => false,
            'status' => 'skipped',
            'reason' => 'draft_not_supported',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Không thực hiện chuyển giao cho nhân viên hỗ trợ vì phòng
     * Điều hành chính là kênh nhận tin trực tiếp của chủ shop.
     * =====================================================================
     * INPUT : int $correlationId, string $reason, array $meta.
     * OUTPUT: void.
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $meta
     */
    public function escalate(int $correlationId, string $reason, array $meta = []): void
    {
        // Phòng Điều hành chính là chủ shop nên không cần cơ chế chuyển giao (escalate).
    }

    /**
     * CHỨC NĂNG: Phòng Điều hành nội bộ không tạm dừng workflow theo chế độ nhân viên chat tay.
     * INPUT : int $correlationId.
     * OUTPUT: bool (luôn `false`).
     */
    public function isPausedForHuman(int $correlationId): bool
    {
        return false;
    }
}
