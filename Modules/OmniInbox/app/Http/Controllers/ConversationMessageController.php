<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Http\Requests\SendInboxMessageRequest;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationMediaService;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller xử lý gửi tin nhắn chiều đi của nhân viên
 * và gửi lại tin nhắn lỗi (`ConversationMessageController`).
 * =====================================================================
 */
class ConversationMessageController extends Controller
{
    public function __construct(
        protected readonly ConversationSeenWatermarkService $seenWatermark,
    ) {}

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
}
