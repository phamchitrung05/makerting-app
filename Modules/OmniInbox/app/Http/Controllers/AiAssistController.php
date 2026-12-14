<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\OmniInbox\Ai\Memory\ConversationRollingSummaryService;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Http\Requests\ApproveAiDraftRequest;
use Modules\OmniInbox\Http\Resources\InboxConversationResource;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\ConversationGroupingService;
use Modules\OmniInbox\Services\ConversationMediaService;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối gợi ý / duyệt Bản nháp AI cho Live Chat.
 * =====================================================================
 *
 * Cung cấp các endpoint quản trị để nhân viên yêu cầu AI soạn lại nháp,
 * duyệt gửi bản nháp (có hoặc không có chỉnh sửa) hoặc hủy bản nháp hiện có.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): inject bộ điều phối AI, grouping, watermark và rolling summary.
 * - generateDraft(Request $request, InboxConversation $conversation): ép sinh nháp AI mới.
 * - approveDraft(Request $request, InboxConversation $conversation): duyệt gửi nháp AI qua queue.
 * - discardDraft(Request $request, InboxConversation $conversation): xóa bản nháp AI chờ duyệt.
 * - refreshInsights(Request $request, InboxConversation $conversation): phân tích AI Assistant (không gửi tin khách).
 * - refreshRollingSummary(Request $request, InboxConversation $conversation): nén thủ công Tóm tắt cuốn chiếu dài hạn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation` và payload `content` (nếu nhân viên sửa lại nháp).
 * - OUTPUT: JSON `BaseResponse` trả chi tiết hội thoại/tin nhắn; side effect: lưu
 *           `InboxMessage`, cập nhật `pending_ai_draft_*` và dispatch `SendOutboundMessageJob`.
 * =====================================================================
 */
class AiAssistController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo controller với ConversationAiOrchestrator, ConversationGroupingService
     * và ConversationSeenWatermarkService.
     * INPUT: ConversationAiOrchestrator, ConversationGroupingService, ConversationSeenWatermarkService.
     * OUTPUT: instance controller.
     */
    public function __construct(
        protected readonly ConversationAiOrchestrator $orchestrator,
        protected readonly ConversationGroupingService $grouping,
        protected readonly ConversationSeenWatermarkService $seenWatermark,
        protected readonly ConversationRollingSummaryService $rollingSummary,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Yêu cầu AI Agent tạo ngay bản nháp trả lời cho hội thoại.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request (authenticated admin user qua `auth:sanctum`).
     * - $conversation: InboxConversation cần soạn nháp.
     *
     * OUTPUT:
     * - JsonResponse: `BaseResponse::success` chứa `conversation` (kèm messages) và `draft`,
     *   hoặc `BaseResponse::error` (422) nếu AI gateway lỗi / hội thoại bị skip.
     *
     * SIDE EFFECT:
     * - Chạy `ConversationAiOrchestrator` với `forceDraftOnly: true`, cập nhật
     *   `pending_ai_draft_text` và `pending_ai_draft_meta_json`.
     * =====================================================================
     */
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

        return BaseResponse::success([
            'conversation' => $this->serializeConversation($request, $conversation),
            'draft'        => $result,
        ], 'Đã tạo bản nháp phản hồi AI');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Duyệt gửi bản nháp AI (giữ nguyên hoặc kèm nội dung đã sửa).
     * =====================================================================
     *
     * INPUT:
     * - $request: Request (`content` nullable string max:4000).
     * - $conversation: InboxConversation đang có `pending_ai_draft_text` hoặc attachments nháp.
     *
     * OUTPUT:
     * - JsonResponse: `BaseResponse::accepted` (202) gồm `message` và `conversation`,
     *   hoặc `BaseResponse::error` (422) nếu không có nội dung/đính kèm nháp.
     *
     * SIDE EFFECT:
     * - Mở `DB::transaction()` tạo `InboxMessage` (`sender_type = staff`, đánh dấu `was_ai_edited`),
     *   xóa `pending_ai_draft_*`, reset `unread_count`/`needs_human_attention`, dispatch `SendOutboundMessageJob`.
     * =====================================================================
     */
    public function approveDraft(ApproveAiDraftRequest $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validated();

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

            $replyToMessageId = isset($draftMeta['reply_to_message_id']) && is_numeric($draftMeta['reply_to_message_id'])
                ? (int) $draftMeta['reply_to_message_id']
                : null;
            if ($replyToMessageId !== null) {
                $existsInConv = InboxMessage::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('id', $replyToMessageId)
                    ->exists();
                if (! $existsInConv) {
                    $replyToMessageId = null;
                }
            }

            /** @var InboxMessage $msg */
            $msg = InboxMessage::query()->create([
                'conversation_id'      => $conversation->id,
                'direction'            => MessageDirection::Outbound->value,
                'sender_type'          => MessageSenderType::Staff->value,
                'sender_user_id'       => $userId,
                'reply_to_message_id'  => $replyToMessageId,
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
            $conversation->forceFill(array_merge([
                'pending_ai_draft_text'      => null,
                'pending_ai_draft_meta_json' => null,
                'unread_count'               => 0,
                'needs_human_attention'      => false,
                'last_message_preview'       => $preview,
                'last_message_at'            => $now,
            ], $this->seenWatermark->staffMessageAttributes($conversation, $msg, $now)))->save();

            SendOutboundMessageJob::dispatch($msg->id);

            if ($attachments !== []) {
                $mediaService = app(ConversationMediaService::class);
                foreach ($attachments as $att) {
                    if (! empty($att['media_asset_id'])) {
                        $mediaService->attachAsset($conversation, (int) $att['media_asset_id'], 'ai_design');
                    }
                }
            }

            return [
                'message'      => $msg->load(['senderUser', 'replyToMessage']),
                'conversation' => $conversation,
            ];
        });

        return BaseResponse::accepted([
            'message'      => (new InboxMessageResource($payload['message']))->resolve($request),
            'conversation' => $this->serializeConversation($request, $payload['conversation']),
        ], 'Đã duyệt bản nháp AI và đưa vào hàng đợi gửi đi');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hủy bỏ bản nháp AI đang chờ duyệt trên cuộc hội thoại.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $conversation: InboxConversation cần xóa bản nháp.
     *
     * OUTPUT:
     * - JsonResponse: `BaseResponse::success` trả về chi tiết hội thoại mới nhất.
     *
     * SIDE EFFECT:
     * - Đặt `pending_ai_draft_text = null` và `pending_ai_draft_meta_json = null`.
     * =====================================================================
     */
    public function discardDraft(Request $request, InboxConversation $conversation): JsonResponse
    {
        $conversation->forceFill([
            'pending_ai_draft_text'      => null,
            'pending_ai_draft_meta_json' => null,
        ])->save();

        return BaseResponse::success(
            $this->serializeConversation($request, $conversation),
            'Đã hủy bản nháp AI',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên bấm "Phân tích lại" để AI Assistant tóm tắt đợt
     * hội thoại hiện tại, đánh giá Bộ sườn 3 chặng và sinh Đề xuất hành động
     * (không gửi tin khách, không ghi đè bản nháp đang chờ duyệt).
     * =====================================================================
     */
    public function refreshInsights(Request $request, InboxConversation $conversation): JsonResponse
    {
        try {
            $result = $this->orchestrator->handleConversation(
                conversationId: $conversation->id,
                expectedDebounceToken: null,
                forceDraftOnly: false,
                initiatorUserId: $request->user()?->id,
                analysisOnly: true,
            );
        } catch (AiGatewayException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        if (($result['status'] ?? '') === 'skipped') {
            return BaseResponse::error(
                'Không thể phân tích hội thoại (' . ($result['reason'] ?? 'skipped') . ').',
                422,
            );
        }

        return BaseResponse::success([
            'conversation' => $this->serializeConversation($request, $conversation),
            'insights'     => $result['insights'] ?? null,
        ], 'Đã cập nhật phân tích AI Assistant');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên bấm "Nén ngay" để cập nhật Tóm tắt cuốn chiếu
     * dài hạn (`rolling_summary_json`) ngay lập tức (không gửi tin khách).
     * =====================================================================
     *
     * INPUT:
     * - $request: Request (authenticated admin user).
     * - $conversation: InboxConversation cần nén tóm tắt cuốn chiếu.
     *
     * OUTPUT:
     * - JsonResponse: `BaseResponse::success` kèm `conversation`, `rolling_summary`, `result`,
     *   hoặc `BaseResponse::error` (422) nếu hội thoại chưa đủ tin / là phòng Train / lỗi AI.
     * =====================================================================
     */
    public function refreshRollingSummary(Request $request, InboxConversation $conversation): JsonResponse
    {
        try {
            $result = $this->rollingSummary->refresh((int) $conversation->id, force: true);
        } catch (AiGatewayException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $status = (string) ($result['status'] ?? '');
        if ($status !== 'updated') {
            $message = match ($status) {
                'skipped_training_room'         => 'Phòng Train AI không sử dụng tính năng Tóm tắt cuốn chiếu dài hạn.',
                'skipped_insufficient_messages',
                'skipped_nothing_to_compress',
                'skipped_empty_delta'           => 'Hội thoại chưa có đủ tin nhắn mới (cần tối thiểu 3 tin sau mốc nén trước) để nén cuốn chiếu.',
                'skipped_locked'                => 'Đang có tiến trình nén tóm tắt cuốn chiếu cho hội thoại này, vui lòng thử lại sau vài giây.',
                default                         => 'Không thể nén tóm tắt cuốn chiếu (' . ($status !== '' ? $status : 'unknown') . ').',
            };

            return BaseResponse::error($message, 422);
        }

        return BaseResponse::success([
            'conversation'    => $this->serializeConversation($request, $conversation),
            'rolling_summary' => $result['rolling_summary'] ?? null,
            'result'          => $result,
        ], 'Đã cập nhật Tóm tắt cuốn chiếu dài hạn');
    }

    /**
     * CHỨC NĂNG: Tải lại đầy đủ quan hệ + metadata nhóm kênh (`linked_threads`) và dấu kẹp
     * rồi tuần tự hóa `InboxConversationResource` để không làm mất switcher Zalo/Facebook trên UI.
     * INPUT: Request $request, InboxConversation $conversation. OUTPUT: array<string, mixed>.
     */
    protected function serializeConversation(Request $request, InboxConversation $conversation): array
    {
        $fresh = $conversation->fresh([
            'channel',
            'contact',
            'tags',
            'messages' => static fn ($q) => $q->with('senderUser')->orderBy('id')->limit(200),
        ]);

        $this->grouping->attachGroupMetadata($fresh);
        $this->seenWatermark->attachUnseenCounts([$fresh]);

        return (new InboxConversationResource($fresh))->resolve($request);
    }
}
