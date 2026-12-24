<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Http\Requests\AnalyzeMessageImageRequest;
use Modules\OmniInbox\Http\Requests\SendInboxMessageRequest;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationMediaService;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Modules\OmniInbox\Services\InboundImageVisionService;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller xử lý gửi tin nhắn chiều đi của nhân viên,
 * gửi lại tin nhắn lỗi và yêu cầu AI Vision đọc 1 ảnh đính kèm
 * (`ConversationMessageController`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index(): tải phân trang lịch sử tin nhắn cũ hơn theo con trỏ `before_id` & `limit`.
 * - sendMessage(): nhân viên gửi tin nhắn văn bản hoặc hình ảnh từ Live Chat.
 * - retryMessage(): xếp lại hàng đợi gửi tin nhắn chiều đi bị lỗi.
 * - analyzeImage(): gọi AI Vision đọc thủ công 1 ảnh trong tin nhắn và lưu `ai_vision_summary`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests trên `/conversations/{conversation}/messages*`.
 * - OUTPUT: JSON `BaseResponse` bọc `InboxMessageResource`.
 * =====================================================================
 */
class ConversationMessageController extends Controller
{
    public function __construct(
        protected readonly ConversationSeenWatermarkService $seenWatermark,
        protected readonly InboundImageVisionService $visionService,
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tải thêm lịch sử tin nhắn cũ hơn theo con trỏ `before_id`
     * (Cursor Pagination) phục vụ auto-load khi cuộn lên đỉnh ô chat.
     * =====================================================================
     *
     * INPUT:
     * - Request $request: `?before_id=<int>` (lấy các tin có `id < before_id`),
     *   `?limit=<int>` (tùy chọn 10..200; mặc định lấy theo `chat_messages_page_size`).
     * - InboxConversation $conversation.
     *
     * OUTPUT:
     * - JsonResponse `{ items, has_more, next_before_id, limit }` sắp xếp tăng dần theo `id`.
     * =====================================================================
     */
    public function index(Request $request, InboxConversation $conversation): JsonResponse
    {
        $beforeId = $request->filled('before_id') ? (int) $request->query('before_id') : null;
        $defaultLimit = $this->config->chatMessagesPageSize();
        $limit = $request->filled('limit')
            ? max(10, min(200, (int) $request->query('limit')))
            : $defaultLimit;

        $query = $conversation->messages()
            ->reorder()
            ->with(['senderUser', 'replyToMessage']);

        if ($beforeId !== null && $beforeId > 0) {
            $query->where('id', '<', $beforeId);
        }

        $fetched = $query
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $fetched->count() > $limit;
        $items = ($hasMore ? $fetched->take($limit) : $fetched)
            ->reverse()
            ->values();

        $nextBeforeId = $hasMore && $items->isNotEmpty()
            ? (int) $items->first()->id
            : null;

        return BaseResponse::success([
            'items'          => InboxMessageResource::collection($items)->resolve($request),
            'has_more'       => $hasMore,
            'next_before_id' => $nextBeforeId,
            'limit'          => $limit,
        ], 'Lấy lịch sử tin nhắn thành công');
    }

    /**
     * CHỨC NĂNG: Nhân viên gửi tin nhắn văn bản hoặc hình ảnh từ Live Chat.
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

            if (! $conversation->isTrainingRoom() && $conversation->ai_mode === ConversationAiMode::AiAuto->value && $channel !== null) {
                $convUpdates['ai_paused_until'] = $now->copy()->addMinutes($channel->humanPauseMinutes());
            }

            $conversation->forceFill($convUpdates)->save();

            if (! empty($convUpdates['ai_paused_until']) && app()->bound(WorkflowDispatcherContract::class)) {
                app(WorkflowDispatcherContract::class)->pauseTimeoutForCorrelation('inbox_conversation', (int) $conversation->id);
            }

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
     * CHỨC NĂNG: Đưa lại vào hàng đợi gửi một tin nhắn chiều đi bị lỗi trước đó.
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
     * CHỨC NĂNG: Yêu cầu AI Vision đọc thủ công (hoặc đọc lại) 1 ảnh đính kèm trong tin nhắn
     * và lưu mô tả `ai_vision_summary` trực tiếp vào `attachments_json`.
     * INPUT: AnalyzeMessageImageRequest $request, InboxConversation $conversation, InboxMessage $message.
     * OUTPUT: JsonResponse chứa `InboxMessageResource` đã cập nhật.
     */
    public function analyzeImage(
        AnalyzeMessageImageRequest $request,
        InboxConversation $conversation,
        InboxMessage $message,
    ): JsonResponse {
        if ((int) $message->conversation_id !== (int) $conversation->id) {
            return BaseResponse::error('Tin nhắn không thuộc cuộc hội thoại này.', 404);
        }

        $data = $request->validated();
        $result = $this->visionService->analyzeSingleAttachment(
            message: $message,
            attachmentIndex: (int) $data['attachment_index'],
            force: (bool) ($data['force'] ?? false),
        );

        if (! ($result['ok'] ?? false)) {
            return BaseResponse::error(
                (string) ($result['message'] ?? 'Không thể đọc ảnh bằng AI Vision.'),
                422,
                ['code' => $result['code'] ?? 'vision_failed'],
            );
        }

        /** @var InboxMessage $updatedMessage */
        $updatedMessage = $result['message_model'] ?? $message->fresh('senderUser');

        if (! ($result['already_analyzed'] ?? false)) {
            ConversationUpdated::dispatch($conversation, $updatedMessage, 'vision_analyzed');
        }

        return BaseResponse::success(
            (new InboxMessageResource($updatedMessage))->resolve($request),
            ($result['already_analyzed'] ?? false)
                ? 'Ảnh đã có mô tả AI Vision trước đó'
                : 'AI Vision đã đọc và ghi mô tả hình ảnh',
        );
    }
}
