<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract nhắn tin nội bộ cho chủ shop vào phòng Điều hành,
 * đặt tại `Core` để module tầng dưới (vd `Order`) không phụ thuộc `OmniInbox`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - describeRoom(): phòng sẽ nhận tin, `null` nếu shop chưa có phòng phù hợp.
 * - send(): gửi một tin chữ vào phòng đó.
 * =====================================================================
 */
interface OwnerRoomMessengerContract
{
    /**
     * CHỨC NĂNG: Tìm phòng Điều hành đang dùng được để nhận tin nội bộ.
     *
     * @return array{id: int, label: string, channel_name: ?string}|null
     */
    public function describeRoom(): ?array;

    /**
     * CHỨC NĂNG: Gửi một tin chữ vào phòng Điều hành.
     * INPUT: nội dung tin.
     * OUTPUT: `ok=false` kèm `reason` (mã) và `message` (tiếng Việt) khi không gửi được.
     * SIDE EFFECT: Ghi `inbox_messages`, dispatch job gửi sau khi transaction commit.
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    public function send(string $text): array;
}
