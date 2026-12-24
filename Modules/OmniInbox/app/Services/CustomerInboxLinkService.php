<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Modules\Customer\Contracts\CustomerInboxLinkContract;
use Modules\OmniInbox\Models\InboxContact;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `CustomerInboxLinkContract` từ module OmniInbox.
 * =====================================================================
 *
 * Cho phép module `Customer` (Tầng 1) biết khách hàng có đang liên kết với
 * box chat nào hay không mà không phụ thuộc ngược vào `OmniInbox` (Tầng 3).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - applyListMetrics(Builder $query): gắn subquery `linked_chats_count`.
 * - linkedChatsCount(int $customerId): đếm liên hệ `inbox_contacts` đang gắn `customer_id`.
 * - hasLinkedChats(int $customerId): kiểm tra tồn tại liên kết box chat.
 * =====================================================================
 */
class CustomerInboxLinkService implements CustomerInboxLinkContract
{
    public function applyListMetrics(Builder $query): void
    {
        if (! Schema::hasTable('inbox_contacts')) {
            return;
        }

        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->qualifyColumn('*'));
        }

        $query->addSelect([
            'linked_chats_count' => InboxContact::query()
                ->selectRaw('COUNT(*)')
                ->whereColumn('inbox_contacts.customer_id', 'customers.id'),
        ]);
    }

    public function linkedChatsCount(int $customerId): int
    {
        if ($customerId <= 0 || ! Schema::hasTable('inbox_contacts')) {
            return 0;
        }

        return (int) InboxContact::query()
            ->where('customer_id', $customerId)
            ->count();
    }

    public function hasLinkedChats(int $customerId): bool
    {
        if ($customerId <= 0 || ! Schema::hasTable('inbox_contacts')) {
            return false;
        }

        return InboxContact::query()
            ->where('customer_id', $customerId)
            ->exists();
    }
}
