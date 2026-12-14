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
     * CHỨC NĂNG: Inject service gộp hội thoại đa nền tảng và service dấu kẹp đã xem của nhân viên.
     * INPUT: ConversationGroupingService $grouping, ConversationSeenWatermarkService $seenWatermark.
     * OUTPUT: instance controller.
     */
    public function __construct(
        protected readonly ConversationGroupingService $grouping,
        protected readonly ConversationSeenWatermarkService $seenWatermark,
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
        ], $perPage, $page);

        $this->seenWatermark->attachUnseenCounts($grouped['items']);

        $statsBase = InboxConversation::query()->nonTraining();
        if ($channelId !== null && $channelId > 0) {
            $statsBase->where('inbox_channel_id', $channelId);
        }
        $unreadTotal = (int) (clone $statsBase)->sum('unread_count');
        $attentionTotal = (int) (clone $statsBase)->where('needs_human_attention', true)->count();

        return BaseResponse::success([
            'items' => InboxConversationResource::collection($grouped['items'])->resolve($request),
            'meta'  => $grouped['meta'],
            'stats' => [
                'unread_total'    => $unreadTotal,
                'attention_total' => $attentionTotal,
            ],
        ], 'Lấy danh sách hội thoại thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xem chi tiết cuộc hội thoại cùng tối đa 200 tin nhắn theo thứ tự.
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

        $conversation->load([
            'channel',
            'contact',
            'tags',
            'messages' => static fn ($q) => $q->with(['senderUser', 'replyToMessage'])->orderBy('id')->limit(200),
        ]);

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
    public function markSeen(Request $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validate([
            'up_to_message_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $upToMessageId = isset($validated['up_to_message_id']) ? (int) $validated['up_to_message_id'] : null;

        $this->seenWatermark->advanceToLatest(
            conversation: $conversation,
            upToMessageId: $upToMessageId,
            clearUnread: true,
            touchTimestamp: true,
        );

        $conversation->load([
            'channel',
            'contact',
            'tags',
            'messages' => static fn ($q) => $q->with(['senderUser', 'replyToMessage'])->orderBy('id')->limit(200),
        ]);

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
                $contextJson = is_array($conversation->context_json) ? $conversation->context_json : [];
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
                $conversation->contact->fill($data['contact'])->save();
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

            return $conversation->fresh([
                'channel',
                'contact',
                'tags',
                'messages' => static fn ($q) => $q->with(['senderUser', 'replyToMessage'])->orderBy('id')->limit(200),
            ]);
        });

        $this->grouping->attachGroupMetadata($updated);

        ConversationUpdated::dispatch($updated, null, 'staff_updated');

        return BaseResponse::success(
            (new InboxConversationResource($updated))->resolve($request),
            'Cập nhật hội thoại thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên gửi tin nhắn text/ảnh thủ công tới khách hàng.
     * =====================================================================
     *
     * INPUT:
     * - $request: SendInboxMessageRequest (`content`, `media_asset_id`, `image_url`, `tag`).
     * - $conversation: InboxConversation đang nhắn.
     *
     * OUTPUT:
     * - JsonResponse: `BaseResponse::accepted` (202) trả `InboxMessageResource`.
     *
     * SIDE EFFECT / TRANSACTION:
     * - Trong `DB::transaction()`: tạo `InboxMessage` (`sender_type = staff`, `pending`),
     *   đặt `ai_paused_until` nếu kênh đang bật `ai_auto` để AI nhường nhân viên, và dispatch `SendOutboundMessageJob`.
     * =====================================================================
     */
    public function sendMessage(SendInboxMessageRequest $request, InboxConversation $conversation): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $attachments = [];
        if (! empty($data['media_asset_id'])) {
            /** @var MediaAsset $asset */
            $asset = MediaAsset::query()->findOrFail((int) $data['media_asset_id']);
            $dto = MediaItemDto::fromModel($asset);
            $attachments[] = [
                'type'           => $dto->kind === MediaAsset::KIND_IMAGE ? 'image' : 'file',
                'media_asset_id' => $dto->id,
                'url'            => $dto->url,
                'name'           => $dto->title,
                'mime'           => $dto->mime,
            ];
        } elseif (! empty($data['image_url'])) {
            $attachments[] = [
                'type' => 'image',
                'url'  => trim((string) $data['image_url']),
            ];
        }

        $text = isset($data['content']) ? trim((string) $data['content']) : null;
        $messageType = $attachments !== [] && ($text === null || $text === '')
            ? MessageType::Image->value
            : MessageType::Text->value;

        $message = DB::transaction(function () use ($conversation, $userId, $text, $messageType, $attachments, $data): InboxMessage {
            $now = now();

            /** @var InboxMessage $msg */
            $msg = InboxMessage::query()->create([
                'conversation_id'  => $conversation->id,
                'direction'        => MessageDirection::Outbound->value,
                'sender_type'      => MessageSenderType::Staff->value,
                'sender_user_id'   => $userId,
                'message_type'     => $messageType,
                'content'          => $text !== '' ? $text : null,
                'attachments_json' => $attachments !== [] ? $attachments : null,
                'delivery_status'  => MessageDeliveryStatus::Pending->value,
                'sent_at'          => $now,
            ]);

            $preview = $text !== null && $text !== '' ? Str::limit($text, 280) : '[Đã gửi hình ảnh]';
            $channel = $conversation->channel;
            $convUpdates = array_merge([
                'unread_count'          => 0,
                'needs_human_attention' => false,
                'last_message_preview'  => $preview,
                'last_message_at'       => $now,
            ], $this->seenWatermark->staffMessageAttributes($conversation, $msg, $now));

            // Khi nhân viên nhắn thủ công trên hội thoại AI tự động -> tự tạm dừng AI nhường người thật (bỏ qua nếu là Phòng Train).
            if (! $conversation->isTrainingRoom() && $conversation->ai_mode === ConversationAiMode::AiAuto->value && $channel !== null) {
                $convUpdates['ai_paused_until'] = $now->copy()->addMinutes($channel->humanPauseMinutes());
            }

            $conversation->forceFill($convUpdates)->save();

            $platformOptions = [];
            if (! empty($data['tag'])) {
                $platformOptions['tag'] = trim((string) $data['tag']);
            }

            SendOutboundMessageJob::dispatch($msg->id, [], $platformOptions);

            if (! empty($data['media_asset_id'])) {
                app(ConversationMediaService::class)->attachAsset($conversation, (int) $data['media_asset_id'], 'sent');
            }

            return $msg->load('senderUser');
        });

        ConversationUpdated::dispatch($conversation, $message, 'staff_sent');

        return BaseResponse::accepted(
            (new InboxMessageResource($message))->resolve($request),
            'Đã đưa tin nhắn vào hàng đợi gửi đi',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đưa lại vào hàng đợi gửi một tin nhắn chiều đi bị lỗi trước đó.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $conversation: InboxConversation sở hữu tin nhắn.
     * - $message: InboxMessage cần gửi lại.
     *
     * OUTPUT:
     * - JsonResponse: `BaseResponse::accepted` (202) hoặc lỗi 404/422 nếu sai hội thoại/sai chiều.
     *
     * SIDE EFFECT:
     * - Reset `delivery_status = pending`, xóa `error_code`/`error_message` và dispatch `SendOutboundMessageJob`.
     * =====================================================================
     */
    public function retryMessage(Request $request, InboxConversation $conversation, InboxMessage $message): JsonResponse
    {
        if ((int) $message->conversation_id !== (int) $conversation->id) {
            return BaseResponse::error('Tin nhắn không thuộc cuộc hội thoại này.', 404);
        }

        if ($message->direction !== MessageDirection::Outbound->value) {
            return BaseResponse::error('Chỉ có thể gửi lại tin nhắn chiều đi.', 422);
        }

        $message->forceFill([
            'delivery_status' => MessageDeliveryStatus::Pending->value,
            'error_code'      => null,
            'error_message'   => null,
        ])->save();

        SendOutboundMessageJob::dispatch($message->id);
        ConversationUpdated::dispatch($conversation, $message, 'staff_retried');

        return BaseResponse::accepted(
            (new InboxMessageResource($message->fresh('senderUser')))->resolve($request),
            'Đã đưa tin nhắn vào hàng đợi gửi lại',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách toàn bộ ảnh & media thuộc hội thoại (AI, nhân viên, khách hàng).
     * =====================================================================
     *
     * INPUT: InboxConversation $conversation, ConversationMediaService $mediaService.
     * OUTPUT: JsonResponse `{ items: [...], counts: { all, ai, staff, customer } }`.
     */
    public function mediaIndex(
        InboxConversation $conversation,
        ConversationMediaService $mediaService,
    ): JsonResponse {
        return BaseResponse::success(
            $mediaService->listForConversation($conversation),
            'Lấy danh sách media hội thoại thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gắn thủ công một MediaAsset vào hội thoại theo slot (`ai_design` | `sent` | `customer`).
     * =====================================================================
     */
    public function attachMedia(
        Request $request,
        InboxConversation $conversation,
        ConversationMediaService $mediaService,
    ): JsonResponse {
        $validated = $request->validate([
            'media_asset_id' => ['required', 'integer', 'exists:media_assets,id'],
            'slot'           => ['nullable', 'string', 'in:ai_design,sent,customer'],
        ]);

        $slot = (string) ($validated['slot'] ?? 'sent');
        $attached = $mediaService->attachAsset($conversation, (int) $validated['media_asset_id'], $slot);
        if (! $attached) {
            return BaseResponse::error('Không thể gắn tài nguyên media này vào hội thoại.', 422);
        }

        return BaseResponse::success(
            $mediaService->listForConversation($conversation),
            'Đã gắn media vào hội thoại',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lưu ảnh khách hàng gửi qua nền tảng ngoài về thư viện `media_assets`
     * và gắn đa hình vào hội thoại.
     * =====================================================================
     */
    public function saveInboundMedia(
        Request $request,
        InboxConversation $conversation,
        ConversationMediaService $mediaService,
    ): JsonResponse {
        $validated = $request->validate([
            'message_id' => ['required', 'integer'],
            'url'        => ['required', 'url', 'max:2000'],
        ]);

        try {
            $item = $mediaService->saveInboundAttachment(
                conversation: $conversation,
                messageId: (int) $validated['message_id'],
                url: (string) $validated['url'],
                userId: $request->user()?->id,
            );
        } catch (\Throwable $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $listing = $mediaService->listForConversation($conversation);

        return BaseResponse::success([
            'item'   => $item,
            'items'  => $listing['items'],
            'counts' => $listing['counts'],
        ], 'Đã lưu ảnh khách gửi vào thư viện Media');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên đánh dấu hoàn thành / chưa hoàn thành 1 chặng
     * trong Bộ sườn Công việc 3 chặng (gắn `manual_override = true`).
     * =====================================================================
     */
    public function updateWorkStage(
        Request $request,
        InboxConversation $conversation,
        string $stageKey,
        ConversationWorkChecklistService $checklistService,
    ): JsonResponse {
        if (! in_array($stageKey, ConversationWorkChecklistService::stageKeys(), true)) {
            return BaseResponse::error('Chặng công việc không hợp lệ.', 422);
        }

        $validated = $request->validate([
            'done' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $checklistService->toggleStage(
            conversation: $conversation,
            stageKey: $stageKey,
            done: (bool) $validated['done'],
            note: array_key_exists('note', $validated) ? $validated['note'] : null,
        );

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'work_checklist_updated'),
            'Đã cập nhật tiến độ chặng công việc',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thêm một công việc phát sinh vào hội thoại.
     * =====================================================================
     */
    public function addWorkTask(
        Request $request,
        InboxConversation $conversation,
        ConversationWorkChecklistService $checklistService,
    ): JsonResponse {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:240'],
        ]);

        $checklistService->addExtraTask($conversation, (string) $validated['title']);

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'work_checklist_updated'),
            'Đã thêm công việc mới',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đảo trạng thái hoàn thành một công việc phát sinh theo ID.
     * =====================================================================
     */
    public function toggleWorkTask(
        Request $request,
        InboxConversation $conversation,
        string $taskId,
        ConversationWorkChecklistService $checklistService,
    ): JsonResponse {
        $checklistService->toggleExtraTask($conversation, $taskId);

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'work_checklist_updated'),
            'Đã cập nhật trạng thái công việc',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa một công việc phát sinh khỏi hội thoại.
     * =====================================================================
     */
    public function deleteWorkTask(
        Request $request,
        InboxConversation $conversation,
        string $taskId,
        ConversationWorkChecklistService $checklistService,
    ): JsonResponse {
        $checklistService->deleteExtraTask($conversation, $taskId);

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'work_checklist_updated'),
            'Đã xóa công việc',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thêm một Ghi chú nội bộ vào hội thoại (chỉ team thấy).
     * =====================================================================
     */
    public function addInternalNote(
        Request $request,
        InboxConversation $conversation,
        ConversationNoteService $noteService,
    ): JsonResponse {
        $validated = $request->validate([
            'content' => ['required', 'string', 'max:2000'],
        ]);

        $noteService->addNote($conversation, (string) $validated['content'], $request->user());

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'internal_note_updated'),
            'Đã lưu ghi chú nội bộ',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa một Ghi chú nội bộ theo ID.
     * =====================================================================
     */
    public function deleteInternalNote(
        Request $request,
        InboxConversation $conversation,
        string $noteId,
        ConversationNoteService $noteService,
    ): JsonResponse {
        $noteService->deleteNote($conversation, $noteId);

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'internal_note_updated'),
            'Đã xóa ghi chú nội bộ',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đầy đủ thành viên của cuộc hội thoại Nhóm (Group Chat).
     * =====================================================================
     */
    public function members(
        InboxConversation $conversation,
        InboxDriverManager $drivers,
    ): JsonResponse {
        $conversation->loadMissing(['channel', 'contact']);
        if ($conversation->thread_type !== 'group' || $conversation->channel === null) {
            return BaseResponse::success([
                'group'   => null,
                'members' => [],
                'total'   => 0,
                'source'  => 'not_group',
            ], 'Hội thoại hiện tại không phải nhóm chat');
        }

        $channel = $conversation->channel;
        if ($drivers->supports((string) $channel->platform)) {
            $driver = $drivers->forChannel($channel);
            if (method_exists($driver, 'fetchGroupMembers')) {
                $bundle = $driver->fetchGroupMembers($channel, $conversation);

                return BaseResponse::success([
                    'group'   => $bundle['group'] ?? null,
                    'members' => $bundle['members'] ?? [],
                    'total'   => count($bundle['members'] ?? []),
                    'source'  => $bundle['source'] ?? 'live',
                ], 'Tải danh sách thành viên nhóm thành công');
            }
        }

        return BaseResponse::success([
            'group'   => [
                'id'           => $conversation->contact?->external_user_id,
                'name'         => $conversation->contact?->display_name,
                'avatar_url'   => $conversation->contact?->avatar_url,
                'total_member' => 0,
            ],
            'members' => [],
            'total'   => 0,
            'source'  => 'unsupported',
        ], 'Kênh chưa hỗ trợ lấy danh sách thành viên nhóm');
    }

    /**
     * CHỨC NĂNG: Nạp lại quan hệ, gắn metadata nhóm + dấu kẹp, phát realtime và tuần tự hóa hội thoại.
     * INPUT: Request $request, InboxConversation $conversation, string $reason.
     * OUTPUT: array<string, mixed>.
     */
    protected function serializeUpdatedConversation(
        Request $request,
        InboxConversation $conversation,
        string $reason,
    ): array {
        $fresh = $conversation->fresh([
            'channel',
            'contact',
            'tags',
            'messages' => static fn ($q) => $q->with(['senderUser', 'replyToMessage'])->orderBy('id')->limit(200),
        ]);

        $this->grouping->attachGroupMetadata($fresh);
        $this->seenWatermark->attachUnseenCounts([$fresh]);

        ConversationUpdated::dispatch($fresh, null, $reason);

        return (new InboxConversationResource($fresh))->resolve($request);
    }
}
