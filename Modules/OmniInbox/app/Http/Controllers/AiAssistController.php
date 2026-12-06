<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Http\Resources\InboxConversationResource;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối gợi ý / duyệt Bản nháp AI cho Live Chat.
 * =====================================================================
 */
class AiAssistController extends Controller
{
    public function __construct(
        protected readonly ConversationAiOrchestrator $orchestrator,
    ) {}

    public function generateDraft(Request $request, InboxConversation $conversation): JsonResponse
    {
        try {
            $result = $this->orchestrator->handleConversation(
                conversationId: $conversation->id,
                expectedDebounceToken: null,
                forceDraftOnly: true,
                initiatorUserId: $request->user()?->id,
            );
        } catch (AiGatewayException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        if (($result['status'] ?? '') === 'skipped') {
            return BaseResponse::error(
                'Không thể tạo bản nháp AI (' . ($result['reason'] ?? 'skipped') . ').',
                422,
            );
        }

        $fresh = $conversation->fresh([
            'channel',
            'contact',
            'tags',
            'messages' => static fn ($q) => $q->with('senderUser')->orderBy('id')->limit(200),
        ]);

        return BaseResponse::success([
            'conversation' => (new InboxConversationResource($fresh))->resolve($request),
            'draft'        => $result,
        ], 'Đã tạo bản nháp phản hồi AI');
    }

    public function approveDraft(Request $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validate([
            'content' => ['nullable', 'string', 'max:4000'],
        ]);

        $originalDraft = trim((string) ($conversation->pending_ai_draft_text ?? ''));
        $draftMeta = is_array($conversation->pending_ai_draft_meta_json)
            ? $conversation->pending_ai_draft_meta_json
            : [];
        $attachments = is_array($draftMeta['attachments'] ?? null) ? $draftMeta['attachments'] : [];

        $finalText = array_key_exists('content', $validated) && $validated['content'] !== null
            ? trim((string) $validated['content'])
            : $originalDraft;

        if ($finalText === '' && $attachments === []) {
            return BaseResponse::error('Hiện không có nội dung bản nháp AI để duyệt gửi.', 422);
        }

        $wasEdited = $originalDraft !== '' && $finalText !== $originalDraft;
        $userId = $request->user()?->id;

        $payload = DB::transaction(function () use (
            $conversation,
            $userId,
            $originalDraft,
            $finalText,
            $wasEdited,
            $attachments,
            $draftMeta,
        ): array {
            $now = now();
            $messageType = $attachments !== [] && $finalText === ''
                ? MessageType::Image->value
                : MessageType::Text->value;

            /** @var InboxMessage $msg */
            $msg = InboxMessage::query()->create([
                'conversation_id'      => $conversation->id,
                'direction'            => MessageDirection::Outbound->value,
                'sender_type'          => MessageSenderType::Staff->value,
                'sender_user_id'       => $userId,
                'message_type'         => $messageType,
                'content'              => $finalText !== '' ? $finalText : null,
                'attachments_json'     => $attachments !== [] ? $attachments : null,
                'delivery_status'      => MessageDeliveryStatus::Pending->value,
                'ai_run_id'            => $draftMeta['ai_run_id'] ?? null,
                'ai_suggested_content' => $originalDraft !== '' ? $originalDraft : null,
                'was_ai_edited'        => $wasEdited,
                'sent_at'              => $now,
            ]);

            $preview = $finalText !== '' ? Str::limit($finalText, 280) : '[Đã gửi hình ảnh từ AI]';
            $conversation->forceFill([
                'pending_ai_draft_text'      => null,
                'pending_ai_draft_meta_json' => null,
                'unread_count'               => 0,
                'needs_human_attention'      => false,
                'last_message_preview'       => $preview,
                'last_message_at'            => $now,
            ])->save();

            SendOutboundMessageJob::dispatch($msg->id);

            return [
                'message'      => $msg->load('senderUser'),
                'conversation' => $conversation->fresh([
                    'channel',
                    'contact',
                    'tags',
                    'messages' => static fn ($q) => $q->with('senderUser')->orderBy('id')->limit(200),
                ]),
            ];
        });

        return BaseResponse::accepted([
            'message'      => (new InboxMessageResource($payload['message']))->resolve($request),
            'conversation' => (new InboxConversationResource($payload['conversation']))->resolve($request),
        ], 'Đã duyệt bản nháp AI và đưa vào hàng đợi gửi đi');
    }

    public function discardDraft(Request $request, InboxConversation $conversation): JsonResponse
    {
        $conversation->forceFill([
            'pending_ai_draft_text'      => null,
            'pending_ai_draft_meta_json' => null,
        ])->save();

        $fresh = $conversation->fresh([
            'channel',
            'contact',
            'tags',
            'messages' => static fn ($q) => $q->with('senderUser')->orderBy('id')->limit(200),
        ]);

        return BaseResponse::success(
            (new InboxConversationResource($fresh))->resolve($request),
            'Đã hủy bản nháp AI',
        );
    }
}
