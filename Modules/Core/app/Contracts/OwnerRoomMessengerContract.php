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
 * - listRooms(): mọi phòng Điều hành hợp lệ để chủ shop chọn nơi nhận tin.
 * - sendToRoom(): gửi một tin chữ vào đúng phòng được chọn.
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

    /**
     * CHỨC NĂNG: Liệt kê các phòng Điều hành hợp lệ (cùng điều kiện với `describeRoom()`), mới nhất trước.
     * OUTPUT: `admin_user_id` là tài khoản đại diện quyền của phòng, `null` nếu chưa gắn.
     *
     * @return list<array{id: int, label: string, channel_name: ?string, admin_user_id: ?int}>
     */
    public function listRooms(): array;

    /**
     * CHỨC NĂNG: Gửi một tin chữ vào đúng phòng `$roomId`; không tự chuyển sang phòng khác.
     * INPUT: ID phòng, nội dung tin.
     * OUTPUT: như `send()`; `reason=owner_room_missing` khi phòng không còn hợp lệ.
     * SIDE EFFECT: như `send()`.
     *
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    public function sendToRoom(int $roomId, string $text): array;
}
