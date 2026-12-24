<?php

namespace Modules\Customer\Contracts;

use Illuminate\Database\Eloquent\Builder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract kiểm tra liên kết hội thoại OmniInbox của khách hàng.
 * =====================================================================
 *
 * Đặt tại tầng dưới (`Modules/Customer` — Tầng 1) để không phụ thuộc ngược
 * sang `OmniInbox` (Tầng 3). `OmniInboxServiceProvider` chịu trách nhiệm bind
 * triển khai cụ thể vào container.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - applyListMetrics(Builder $query): gắn subquery `linked_chats_count` lên query `Customer`.
 * - linkedChatsCount(int $customerId): đếm số liên hệ/hội thoại chat đang gắn với khách hàng.
 * - hasLinkedChats(int $customerId): kiểm tra khách hàng có đang liên kết box chat nào không.
 * =====================================================================
 */
interface CustomerInboxLinkContract
{
    /**
     * Gắn subquery đếm `linked_chats_count` lên query danh sách `Customer`.
     */
    public function applyListMetrics(Builder $query): void;

    /**
     * Đếm số liên hệ box chat đang liên kết với khách hàng.
     */
    public function linkedChatsCount(int $customerId): int;

    /**
     * Kiểm tra khách hàng có đang liên kết với bất kỳ box chat nào hay không.
     */
    public function hasLinkedChats(int $customerId): bool;
}
