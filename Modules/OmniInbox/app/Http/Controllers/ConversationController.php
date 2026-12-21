<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Http\Requests\MarkConversationSeenRequest;
use Modules\OmniInbox\Http\Requests\SendInboxMessageRequest;
use Modules\OmniInbox\Http\Requests\UpdateConversationRequest;
use Modules\OmniInbox\Http\Resources\InboxConversationResource;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationGroupingService;
use Modules\OmniInbox\Services\ConversationMediaService;
use Modules\OmniInbox\Services\ConversationNoteService;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;
use Modules\OmniInbox\Services\InboxCustomerLinkService;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối trang Live Chat nhân viên trực tuyến.
 * =====================================================================
 *
 * Cung cấp API liệt kê/lọc hội thoại, xem chi tiết & đánh dấu đã đọc, cập nhật
 * trạng thái/AI Mode/CRM/Tags, gửi tin nhắn thủ công (kèm tạm dừng AI tự động)
 * và gửi lại các tin nhắn bị lỗi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index(Request $request): liệt kê hội thoại phân trang kèm tổng unread/attention.
 * - show(Request $request, InboxConversation $conversation): xem chi tiết & cập nhật dấu kẹp khi `mark_seen=1`.
 * - markSeen(Request $request, InboxConversation $conversation): đánh dấu nhân viên đã xem tới tin mới nhất.
 * - update(UpdateConversationRequest $request, InboxConversation $conversation): cập nhật metadata/CRM/tags.
 * - sendMessage(SendInboxMessageRequest $request, InboxConversation $conversation): tạo tin outbound & đẩy queue.
 * - retryMessage(Request $request, InboxConversation $conversation, InboxMessage $message): gửi lại tin lỗi.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Query lọc hội thoại, `UpdateConversationRequest`, `SendInboxMessageRequest`.
 * - OUTPUT: JSON chuẩn `BaseResponse`; side effect: cập nhật DB, sync tags, dispatch `SendOutboundMessageJob`.
 * =====================================================================
 */
class ConversationController extends Controller
{
    /**
     * CHỨC NĂNG: Inject service gộp hội thoại đa nền tảng, dấu kẹp đã xem và cấu hình OmniInbox.
     * INPUT: ConversationGroupingService $grouping, ConversationSeenWatermarkService $seenWatermark, OmniInboxConfigService $config.
     * OUTPUT: instance controller.
     */
    public function __construct(
        protected readonly ConversationGroupingService $grouping,
        protected readonly ConversationSeenWatermarkService $seenWatermark,
        protected readonly OmniInboxConfigService $config,
        protected readonly InboxCustomerLinkService $customerLinks,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách hội thoại phân trang kèm bộ lọc và thống kê nhanh.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request hỗ trợ query `channel_id`, `platform`, `status`, `ai_mode`,
     *   `unread_only`, `attention_only`, `search`, `per_page` (10..50).
     *
     * OUTPUT:
     * - JsonResponse: `items` (eager load `channel`, `contact`, `tags`), `meta` phân trang,
     *   và `stats` (`unread_total`, `attention_total`), sắp xếp theo `last_message_at DESC`.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $channelId = $request->query('channel_id') ? (int) $request->query('channel_id') : null;
        $perPage = min(50, max(10, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));

        $grouped = $this->grouping->paginateGrouped([
            'channel_id'     => $channelId,
            'platform'       => $request->query('platform', ''),
            'status'         => $request->query('status', ''),
            'ai_mode'        => $request->query('ai_mode', ''),
            'unread_only'    => $request->boolean('unread_only'),
            'attention_only' => $request->boolean('attention_only'),
            'search'         => $request->query('search', ''),
            'room_scope'     => $request->query('room_scope', ''),
        ], $perPage, $page);

        $this->seenWatermark->attachUnseenCounts($grouped['items']);

        return BaseResponse::success([
            'items' => InboxConversationResource::collection($grouped['items'])->resolve($request),
            'meta'  => $grouped['meta'],
            'stats' => $this->grouping->computeRoomStats($channelId),
        ], 'Lấy danh sách hội thoại thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xem chi tiết cuộc hội thoại cùng N tin nhắn gần nhất theo cấu hình
     * `chat_messages_page_size` (mặc định 100) kèm cờ `has_more_messages`.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request (hỗ trợ query `mark_seen`: mặc định `1`; polling ngầm truyền `0` để giữ nguyên dấu kẹp).
     * - $conversation: InboxConversation cần xem.
     *
     * OUTPUT:
     * - JsonResponse: `InboxConversationResource` (eager load `channel`, `contact`, `tags`, `messages.senderUser`).
     *
     * SIDE EFFECT:
     * - Nếu `mark_seen=1`: tiến `staff_last_seen_message_id` lên tin mới nhất và đặt `unread_count = 0`.
     * =====================================================================
     */
    public function show(Request $request, InboxConversation $conversation): JsonResponse
    {
        $shouldMarkSeen = $request->has('mark_seen') ? $request->boolean('mark_seen') : true;

        if ($shouldMarkSeen) {
            $this->seenWatermark->advanceToLatest($conversation, clearUnread: true);
        }

        $conversation->load(['channel', 'contact.customer', 'tags']);
        $conversation->contact?->setAttribute('include_customer_order_summary', true);
        $this->loadRecentMessages($conversation);

        $this->grouping->attachGroupMetadata($conversation);

        return BaseResponse::success(
            (new InboxConversationResource($conversation))->resolve($request),
            'Lấy chi tiết hội thoại thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác nhận nhân viên đã xem hội thoại tới tin nhắn mới nhất
     * (hoặc tới `up_to_message_id`), tiến dấu kẹp `staff_last_seen_message_id`.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request (`up_to_message_id` nullable integer).
     * - $conversation: InboxConversation cần chốt mốc đã xem.
     *
     * OUTPUT:
     * - JsonResponse: `InboxConversationResource` sau khi cập nhật dấu kẹp.
     *
     * SIDE EFFECT:
     * - UPDATE `staff_last_seen_message_id`, `staff_last_seen_at`, `unread_count = 0` và phát `ConversationUpdated`.
     * =====================================================================
     */
    public function markSeen(MarkConversationSeenRequest $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validated();

        $upToMessageId = isset($validated['up_to_message_id']) ? (int) $validated['up_to_message_id'] : null;

        $this->seenWatermark->advanceToLatest(
            conversation: $conversation,
            upToMessageId: $upToMessageId,
            clearUnread: true,
            touchTimestamp: true,
        );

        $conversation->load(['channel', 'contact.customer', 'tags']);
        $conversation->contact?->setAttribute('include_customer_order_summary', true);
        $this->loadRecentMessages($conversation);

        $this->grouping->attachGroupMetadata($conversation);

        ConversationUpdated::dispatch($conversation, null, 'staff_marked_seen');

        return BaseResponse::success(
            (new InboxConversationResource($conversation))->resolve($request),
            'Đã đánh dấu nhân viên đã xem hội thoại',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật trạng thái, AI Mode, hồ sơ CRM khách và nhãn hội thoại.
     * =====================================================================
     *
     * INPUT:
     * - $request: UpdateConversationRequest đã validate các trường cập nhật, `resume_ai`, `mark_read`, `contact`, `tag_ids`, `new_tags`.
     * - $conversation: InboxConversation cần cập nhật.
     *
     * OUTPUT:
     * - JsonResponse: `InboxConversationResource` sau khi refresh đầy đủ quan hệ.
     *
     * SIDE EFFECT / TRANSACTION:
     * - Thực hiện trong `DB::transaction()`: UPDATE `inbox_conversations`, `inbox_contacts` và gọi `syncTaxonomyWithNew()`.
     * =====================================================================
     */
    public function update(UpdateConversationRequest $request, InboxConversation $conversation): JsonResponse
    {
        $data = $request->validated();

        $updated = DB::transaction(function () use ($conversation, $data): InboxConversation {
            $updates = [];

            foreach ([
                'status',
                'ai_mode',
                'outcome',
                'assigned_user_id',
                'needs_human_attention',
                'writing_profile_id',
                'visual_style_id',
                'is_training',
                'is_executive_room',
            ] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }

            if (array_key_exists('is_training', $data) && (bool) $data['is_training'] === true) {
                $updates['is_executive_room'] = false;
                $updates['unread_count'] = 0;
                $updates['needs_human_attention'] = false;
                $updates['ai_paused_until'] = null;
            }

            if (array_key_exists('is_executive_room', $data) && (bool) $data['is_executive_room'] === true) {
                $updates['is_training'] = false;
                $updates['unread_count'] = 0;
                $updates['needs_human_attention'] = false;
                $updates['ai_paused_until'] = null;

                $contextJson = is_array($conversation->context_json) ? $conversation->context_json : [];
                if (auth()->id() !== null) {
                    $contextJson['executive_admin_user_id'] = (int) auth()->id();
                }
                $updates['context_json'] = $contextJson;
            }

            if (array_key_exists('executive_require_mention', $data)) {
                $contextJson = is_array($updates['context_json'] ?? $conversation->context_json)
                    ? ($updates['context_json'] ?? $conversation->context_json)
                    : [];
                $contextJson['executive_require_mention'] = (bool) $data['executive_require_mention'];
                $updates['context_json'] = $contextJson;
            }

            if (array_key_exists('auto_approve_owner_training', $data)) {
                $contextJson = is_array($updates['context_json'] ?? $conversation->context_json)
                    ? ($updates['context_json'] ?? $conversation->context_json)
                    : [];
                $contextJson['auto_approve_owner_training'] = (bool) $data['auto_approve_owner_training'];
                $updates['context_json'] = $contextJson;
            }

            if (! empty($data['resume_ai'])) {
                $updates['ai_paused_until'] = null;
                $updates['needs_human_attention'] = false;
            }

            if ($updates !== []) {
                $conversation->forceFill($updates)->save();
            }

            if (! empty($data['mark_read'])) {
                $this->seenWatermark->advanceToLatest($conversation, clearUnread: true, touchTimestamp: true);
            }

            if (! empty($data['contact']) && is_array($data['contact']) && $conversation->contact !== null) {
                $contactData = $data['contact'];
                $hasBrandName = array_key_exists('brand_name', $contactData);
                $brandNameValue = $hasBrandName ? $contactData['brand_name'] : null;
                unset($contactData['brand_name']);

                $previousNormalizedPhone = $conversation->contact->phone_normalized;
                if ($contactData !== []) {
                    $conversation->contact->fill($contactData)->save();
                }

                $phoneChanged = $conversation->contact->phone_normalized !== $previousNormalizedPhone;
                if ($conversation->contact->customer_id === null && ($phoneChanged || $conversation->contact->phone_normalized !== null)) {
                    $this->customerLinks->autoLinkIfUnique($conversation->contact, $conversation);
                }

                if ($hasBrandName) {
                    $conversation->contact->loadMissing('customer');
                    if ($conversation->contact->customer !== null) {
                        $trimmedBrand = is_string($brandNameValue) ? trim($brandNameValue) : '';
                        $conversation->contact->customer->update([
                            'brand_name' => $trimmedBrand === '' ? null : $trimmedBrand,
                        ]);
                    }
                }
            }

            $taxonomyPayload = [];
            if (array_key_exists('tag_ids', $data)) {
                $taxonomyPayload['tags'] = $data['tag_ids'] ?? [];
            }
            if (array_key_exists('new_tags', $data)) {
                $taxonomyPayload['new_tags'] = $data['new_tags'] ?? [];
            }
            if ($taxonomyPayload !== []) {
                $conversation->syncTaxonomyWithNew($taxonomyPayload);
            }

            $fresh = $conversation->fresh(['channel', 'contact.customer', 'tags']) ?? $conversation;
            $fresh->contact?->setAttribute('include_customer_order_summary', true);
            $this->loadRecentMessages($fresh);

            return $fresh;
        });

        $this->grouping->attachGroupMetadata($updated);

        ConversationUpdated::dispatch($updated, null, 'staff_updated');

        return BaseResponse::success(
            (new InboxConversationResource($updated))->resolve($request),
            'Cập nhật hội thoại thành công',
        );
    }

    /**
     * CHỨC NĂNG: Nạp N tin nhắn mới nhất của hội thoại theo `chat_messages_page_size` (100/150/200),
     * giữ đúng thứ tự thời gian (tăng dần theo `id`) và gắn cờ `has_more_messages` / `messages_page_size`.
     * INPUT: InboxConversation $conversation. OUTPUT: void.
     */
    protected function loadRecentMessages(InboxConversation $conversation): void
    {
        $pageSize = $this->config->chatMessagesPageSize();

        $fetched = $conversation->messages()
            ->reorder()
            ->with(['senderUser', 'replyToMessage'])
            ->orderByDesc('id')
            ->limit($pageSize + 1)
            ->get();

        $hasMore = $fetched->count() > $pageSize;
        $recent = ($hasMore ? $fetched->take($pageSize) : $fetched)
            ->reverse()
            ->values();

        $conversation->setRelation('messages', $recent);
        $conversation->setAttribute('has_more_messages', $hasMore);
        $conversation->setAttribute('messages_page_size', $pageSize);
    }
}
