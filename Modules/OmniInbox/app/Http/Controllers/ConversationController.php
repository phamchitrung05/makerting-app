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
use Modules\OmniInbox\Http\Requests\SendInboxMessageRequest;
use Modules\OmniInbox\Http\Requests\UpdateConversationRequest;
use Modules\OmniInbox\Http\Resources\InboxConversationResource;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối trang Live Chat nhân viên trực tuyến.
 * =====================================================================
 */
class ConversationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = InboxConversation::query()
            ->with(['channel', 'contact', 'tags']);

        if ($channelId = $request->query('channel_id')) {
            $query->where('inbox_channel_id', (int) $channelId);
        }
        if ($platform = trim((string) $request->query('platform', ''))) {
            $query->whereHas('channel', static fn ($q) => $q->where('platform', $platform));
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }
        if ($aiMode = trim((string) $request->query('ai_mode', ''))) {
            $query->where('ai_mode', $aiMode);
        }
        if ($request->boolean('unread_only')) {
            $query->where('unread_count', '>', 0);
        }
        if ($request->boolean('attention_only')) {
            $query->where('needs_human_attention', true);
        }
        if ($search = $request->query('search')) {
            $query->search((string) $search);
        }

        $perPage = min(50, max(10, (int) $request->query('per_page', 25)));
        $paginator = $query
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $unreadTotal = (int) InboxConversation::query()->sum('unread_count');
        $attentionTotal = (int) InboxConversation::query()->where('needs_human_attention', true)->count();

        return BaseResponse::success([
            'items' => InboxConversationResource::collection($paginator->getCollection())->resolve($request),
            'meta'  => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
            'stats' => [
                'unread_total'    => $unreadTotal,
                'attention_total' => $attentionTotal,
            ],
        ], 'Lấy danh sách hội thoại thành công');
    }

    public function show(Request $request, InboxConversation $conversation): JsonResponse
    {
        if ($conversation->unread_count > 0) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }

        $conversation->load([
            'channel',
            'contact',
            'tags',
            'messages' => static fn ($q) => $q->with('senderUser')->orderBy('id')->limit(200),
        ]);

        return BaseResponse::success(
            (new InboxConversationResource($conversation))->resolve($request),
            'Lấy chi tiết hội thoại thành công',
        );
    }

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
            ] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }

            if (! empty($data['resume_ai'])) {
                $updates['ai_paused_until'] = null;
                $updates['needs_human_attention'] = false;
            }

            if (! empty($data['mark_read'])) {
                $updates['unread_count'] = 0;
            }

            if ($updates !== []) {
                $conversation->forceFill($updates)->save();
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
                'messages' => static fn ($q) => $q->with('senderUser')->orderBy('id')->limit(200),
            ]);
        });

        return BaseResponse::success(
            (new InboxConversationResource($updated))->resolve($request),
            'Cập nhật hội thoại thành công',
        );
    }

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
            $convUpdates = [
                'unread_count'          => 0,
                'needs_human_attention' => false,
                'last_message_preview'  => $preview,
                'last_message_at'       => $now,
            ];

            // Khi nhân viên nhắn thủ công trên hội thoại AI tự động -> tự tạm dừng AI nhường người thật.
            if ($conversation->ai_mode === ConversationAiMode::AiAuto->value && $channel !== null) {
                $convUpdates['ai_paused_until'] = $now->copy()->addMinutes($channel->humanPauseMinutes());
            }

            $conversation->forceFill($convUpdates)->save();

            $platformOptions = [];
            if (! empty($data['tag'])) {
                $platformOptions['tag'] = trim((string) $data['tag']);
            }

            SendOutboundMessageJob::dispatch($msg->id, [], $platformOptions);

            return $msg->load('senderUser');
        });

        return BaseResponse::accepted(
            (new InboxMessageResource($message))->resolve($request),
            'Đã đưa tin nhắn vào hàng đợi gửi đi',
        );
    }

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

        return BaseResponse::accepted(
            (new InboxMessageResource($message->fresh('senderUser')))->resolve($request),
            'Đã đưa tin nhắn vào hàng đợi gửi lại',
        );
    }
}
