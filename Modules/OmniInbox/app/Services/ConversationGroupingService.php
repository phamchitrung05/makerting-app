<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service gộp hội thoại đa nền tảng theo số điện thoại
 * đã chuẩn hóa (`inbox_contacts.phone_normalized`) và nạp metadata liên kết.
 * =====================================================================
 *
 * Quy tắc gộp:
 * - Các hội thoại có cùng `phone_normalized` (khác rỗng) được gộp thành 1 nhóm
 *   đại diện theo hội thoại có `last_message_at` mới nhất.
 * - Các hội thoại chưa có SĐT (`phone_normalized` null/rỗng) luôn đứng tách riêng.
 * - Khi lọc theo 1 kênh (`channel_id`), đại diện của nhóm là hội thoại thuộc kênh
 *   đang lọc, nhưng `linked_threads` vẫn trả đủ các kênh cùng SĐT để hỗ trợ chuyển nền tảng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - paginateGrouped(array $filters, int $perPage, int $page): phân trang danh sách hội thoại đã gộp.
 * - attachGroupMetadata(InboxConversation $conversation): nạp `linked_threads` cho 1 hội thoại đơn lẻ.
 * - buildFilteredQuery(array $filters): dựng query lọc chuẩn theo tham số API.
 * - applyGroupMetadata(InboxConversation $conversation, Collection $groupThreads): gắn metadata gộp lên model.
 * - formatThreadSummary(InboxConversation $thread): chuẩn hóa tóm tắt từng kênh con trong `linked_threads`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng bộ lọc API hoặc model `InboxConversation`.
 * - OUTPUT: Danh sách đại diện đã phân trang + metadata gộp (`merged_group_key`, `merged_unread_count`,
 *   `merged_needs_human_attention`, `linked_threads`) không gây N+1 query.
 * =====================================================================
 */
class ConversationGroupingService
{
    /**
     * CHỨC NĂNG: Lọc, gộp các hội thoại cùng `phone_normalized` và phân trang theo nhóm.
     * INPUT: array<string, mixed> $filters, int $perPage, int $page.
     * OUTPUT: array{items: Collection<int, InboxConversation>, meta: array<string, int>}.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: Collection<int, InboxConversation>, meta: array<string, int>}
     */
    public function paginateGrouped(array $filters, int $perPage, int $page = 1): array
    {
        $perPage = min(50, max(10, $perPage));
        $page = max(1, $page);

        $rows = $this->buildFilteredQuery($filters)
            ->leftJoin('inbox_contacts as ic_group', 'ic_group.id', '=', 'inbox_conversations.inbox_contact_id')
            ->select([
                'inbox_conversations.id',
                'ic_group.phone_normalized',
            ])
            ->orderByDesc('inbox_conversations.last_message_at')
            ->orderByDesc('inbox_conversations.id')
            ->get();

        // Lấy hội thoại mới nhất đại diện cho từng nhóm (phone_normalized hoặc conv:<id>)
        $representativeIds = [];
        $seenGroups = [];

        foreach ($rows as $row) {
            $phone = is_string($row->phone_normalized) ? trim($row->phone_normalized) : '';
            $groupKey = $phone !== '' ? 'phone:' . $phone : 'conv:' . $row->id;

            if (isset($seenGroups[$groupKey])) {
                continue;
            }

            $seenGroups[$groupKey] = true;
            $representativeIds[] = (int) $row->id;
        }

        $total = count($representativeIds);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $safePage = min($page, $lastPage);
        $offset = ($safePage - 1) * $perPage;
        $pageIds = array_slice($representativeIds, $offset, $perPage);

        if ($pageIds === []) {
            return [
                'items' => collect(),
                'meta'  => [
                    'current_page' => $safePage,
                    'last_page'    => $lastPage,
                    'per_page'     => $perPage,
                    'total'        => $total,
                ],
            ];
        }

        $conversationsById = InboxConversation::query()
            ->with(['channel', 'contact.customer', 'tags'])
            ->whereIn('id', $pageIds)
            ->get()
            ->keyBy('id');

        $orderedConversations = collect($pageIds)
            ->map(static fn (int $id): ?InboxConversation => $conversationsById->get($id))
            ->filter()
            ->values();

        $phones = $orderedConversations
            ->map(static fn (InboxConversation $conv): string => trim((string) ($conv->contact?->phone_normalized ?? '')))
            ->filter(static fn (string $phone): bool => $phone !== '')
            ->unique()
            ->values()
            ->all();

        $linkedByPhone = collect();
        if ($phones !== []) {
            $linkedByPhone = InboxConversation::query()
                ->with(['channel', 'contact:id,phone,phone_normalized,display_name'])
                ->whereHas('contact', static fn (Builder $q) => $q->whereIn('phone_normalized', $phones))
                ->orderByDesc('last_message_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy(static fn (InboxConversation $conv): string => (string) ($conv->contact?->phone_normalized ?? ''));
        }

        $orderedConversations->each(function (InboxConversation $conv) use ($linkedByPhone): void {
            $phone = trim((string) ($conv->contact?->phone_normalized ?? ''));
            $groupThreads = ($phone !== '' && $linkedByPhone->has($phone))
                ? $linkedByPhone->get($phone)
                : collect([$conv]);

            $this->applyGroupMetadata($conv, $groupThreads);
        });

        return [
            'items' => $orderedConversations,
            'meta'  => [
                'current_page' => $safePage,
                'last_page'    => $lastPage,
                'per_page'     => $perPage,
                'total'        => $total,
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Nạp metadata nhóm (`linked_threads`, `merged_unread_count`...) cho 1 hội thoại đơn lẻ.
     * INPUT: InboxConversation $conversation. OUTPUT: InboxConversation.
     */
    public function attachGroupMetadata(InboxConversation $conversation): InboxConversation
    {
        $conversation->loadMissing(['channel', 'contact']);

        $phone = trim((string) ($conversation->contact?->phone_normalized ?? ''));
        if ($phone === '') {
            return $this->applyGroupMetadata($conversation, collect([$conversation]));
        }

        $groupThreads = InboxConversation::query()
            ->with(['channel', 'contact:id,phone,phone_normalized,display_name'])
            ->whereHas('contact', static fn (Builder $q) => $q->where('phone_normalized', $phone))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get();

        if ($groupThreads->isEmpty()) {
            $groupThreads = collect([$conversation]);
        }

        return $this->applyGroupMetadata($conversation, $groupThreads);
    }

    /**
     * CHỨC NĂNG: Xây dựng Eloquent Builder áp dụng toàn bộ bộ lọc hội thoại chuẩn.
     * INPUT: array<string, mixed> $filters. OUTPUT: Builder.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function buildFilteredQuery(array $filters): Builder
    {
        $query = InboxConversation::query();

        $channelId = ! empty($filters['channel_id']) ? (int) $filters['channel_id'] : null;
        if ($channelId !== null && $channelId > 0) {
            $query->where('inbox_conversations.inbox_channel_id', $channelId);
        }

        $platform = trim((string) ($filters['platform'] ?? ''));
        if ($platform !== '') {
            $query->whereHas('channel', static fn (Builder $q) => $q->where('platform', $platform));
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('inbox_conversations.status', $status);
        }

        $aiMode = trim((string) ($filters['ai_mode'] ?? ''));
        if ($aiMode !== '') {
            $query->where('inbox_conversations.ai_mode', $aiMode);
        }

        if (! empty($filters['unread_only'])) {
            $query->where('inbox_conversations.unread_count', '>', 0);
        }

        if (! empty($filters['attention_only'])) {
            $query->where('inbox_conversations.needs_human_attention', true);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->search($search);
        }

        $roomScope = strtolower(trim((string) ($filters['room_scope'] ?? '')));
        if (in_array($roomScope, ['customer', 'special'], true)) {
            $this->applyRoomScopeFilter($query, $roomScope, $this->executiveChannelIds());
        }

        return $query;
    }

    /**
     * CHỨC NĂNG: Thống kê tổng số hội thoại khách hàng, chưa đọc, cần hỗ trợ,
     * đã gán và số phòng chat đặc biệt (Phòng Train AI + Phòng Điều hành).
     *
     * @return array{customer_total: int, unread_total: int, attention_total: int, assigned_total: int, special_total: int}
     */
    public function computeRoomStats(?int $channelId = null): array
    {
        $execChannelIds = $this->executiveChannelIds();

        $customerBase = InboxConversation::query();
        $this->applyRoomScopeFilter($customerBase, 'customer', $execChannelIds);
        if ($channelId !== null && $channelId > 0) {
            $customerBase->where('inbox_conversations.inbox_channel_id', $channelId);
        }

        $specialBase = InboxConversation::query();
        $this->applyRoomScopeFilter($specialBase, 'special', $execChannelIds);
        if ($channelId !== null && $channelId > 0) {
            $specialBase->where('inbox_conversations.inbox_channel_id', $channelId);
        }

        return [
            'customer_total'  => (int) (clone $customerBase)->count(),
            'unread_total'    => (int) (clone $customerBase)->sum('unread_count'),
            'attention_total' => (int) (clone $customerBase)->where('needs_human_attention', true)->count(),
            'assigned_total'  => (int) (clone $customerBase)->whereNotNull('assigned_user_id')->count(),
            'special_total'   => (int) $specialBase->count(),
        ];
    }

    /**
     * CHỨC NĂNG: Lọc tập hội thoại theo nhóm khách hàng thường (`customer`) hoặc
     * phòng đặc biệt (`special` = Phòng Train AI + Phòng Điều hành Center Agent).
     *
     * @param  list<int>  $executiveChannelIds
     */
    protected function applyRoomScopeFilter(Builder $query, string $scope, array $executiveChannelIds): void
    {
        if ($scope === 'special') {
            $query->where(static function (Builder $sub) use ($executiveChannelIds): void {
                $sub->where('inbox_conversations.is_training', true)
                    ->orWhere('inbox_conversations.is_executive_room', true);
                if ($executiveChannelIds !== []) {
                    $sub->orWhereIn('inbox_conversations.inbox_channel_id', $executiveChannelIds);
                }
            });

            return;
        }

        $query->where('inbox_conversations.is_training', false)
            ->where('inbox_conversations.is_executive_room', false);

        if ($executiveChannelIds !== []) {
            $query->whereNotIn('inbox_conversations.inbox_channel_id', $executiveChannelIds);
        }
    }

    /**
     * CHỨC NĂNG: Lấy danh sách ID các kênh cấu hình làm Kênh Điều hành (`is_executive_channel = true`).
     *
     * @return list<int>
     */
    protected function executiveChannelIds(): array
    {
        return InboxChannel::query()
            ->get(['id', 'settings_json'])
            ->filter(static fn (InboxChannel $channel): bool => (bool) $channel->setting('is_executive_channel', false))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Tính toán và gắn các thuộc tính nhóm gộp lên model `InboxConversation`.
     * INPUT: InboxConversation $conversation, Collection<int, InboxConversation> $groupThreads.
     * OUTPUT: InboxConversation.
     *
     * @param  Collection<int, InboxConversation>  $groupThreads
     */
    protected function applyGroupMetadata(InboxConversation $conversation, Collection $groupThreads): InboxConversation
    {
        $phone = trim((string) ($conversation->contact?->phone_normalized ?? ''));
        $groupKey = $phone !== '' ? 'phone:' . $phone : 'conv:' . $conversation->id;

        $linkedThreads = $groupThreads
            ->map(fn (InboxConversation $thread): array => $this->formatThreadSummary($thread))
            ->values()
            ->all();

        $mergedUnread = $groupThreads->sum(static fn (InboxConversation $thread): int => (int) $thread->unread_count);
        $mergedAttention = $groupThreads->contains(static fn (InboxConversation $thread): bool => (bool) $thread->needs_human_attention);

        $conversation->setAttribute('merged_group_key', $groupKey);
        $conversation->setAttribute('merged_unread_count', (int) $mergedUnread);
        $conversation->setAttribute('merged_needs_human_attention', (bool) $mergedAttention);
        $conversation->setAttribute('linked_threads', $linkedThreads);

        return $conversation;
    }

    /**
     * CHỨC NĂNG: Chuyển đổi 1 hội thoại con trong nhóm thành mảng tóm tắt nhẹ cho Frontend.
     * INPUT: InboxConversation $thread. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function formatThreadSummary(InboxConversation $thread): array
    {
        $platformKey = (string) ($thread->channel?->platform ?? '');
        $platformEnum = InboxPlatform::tryFrom($platformKey);

        return [
            'id'                    => (int) $thread->id,
            'inbox_channel_id'      => (int) $thread->inbox_channel_id,
            'thread_type'           => (string) ($thread->thread_type ?: 'user'),
            'channel_name'          => (string) ($thread->channel?->name ?? 'Kênh mặc định'),
            'platform'              => $platformKey,
            'platform_label'        => $platformEnum?->label() ?? $platformKey,
            'platform_icon'         => $platformEnum?->icon() ?? 'tabler-message',
            'platform_color'        => $platformEnum?->color() ?? 'primary',
            'unread_count'          => (int) $thread->unread_count,
            'needs_human_attention' => (bool) $thread->needs_human_attention,
            'status'                => (string) $thread->status,
            'ai_mode'               => (string) $thread->ai_mode,
            'last_message_preview'  => $thread->last_message_preview,
            'last_message_at'       => $thread->last_message_at?->toIso8601String(),
        ];
    }
}
