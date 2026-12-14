<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Http\Requests\StoreInternalNoteRequest;
use Modules\OmniInbox\Http\Requests\StoreWorkTaskRequest;
use Modules\OmniInbox\Http\Requests\UpdateWorkStageRequest;
use Modules\OmniInbox\Http\Resources\InboxConversationResource;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ConversationGroupingService;
use Modules\OmniInbox\Services\ConversationNoteService;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý Bộ sườn Công việc 3 chặng, công việc
 * phát sinh và Ghi chú nội bộ (`ConversationChecklistController`).
 * =====================================================================
 */
class ConversationChecklistController extends Controller
{
    public function __construct(
        protected readonly ConversationGroupingService $grouping,
        protected readonly ConversationSeenWatermarkService $seenWatermark,
    ) {}

    /**
     * CHỨC NĂNG: Đánh dấu hoàn thành / chưa hoàn thành 1 chặng trong Bộ sườn Công việc 3 chặng.
     */
    public function updateWorkStage(
        UpdateWorkStageRequest $request,
        InboxConversation $conversation,
        string $stageKey,
        ConversationWorkChecklistService $checklistService,
    ): JsonResponse {
        if (! in_array($stageKey, ConversationWorkChecklistService::stageKeys(), true)) {
            return BaseResponse::error('Chặng công việc không hợp lệ.', 422);
        }

        $validated = $request->validated();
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
     * CHỨC NĂNG: Thêm một công việc phát sinh vào hội thoại.
     */
    public function addWorkTask(
        StoreWorkTaskRequest $request,
        InboxConversation $conversation,
        ConversationWorkChecklistService $checklistService,
    ): JsonResponse {
        $validated = $request->validated();
        $checklistService->addExtraTask($conversation, (string) $validated['title']);

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'work_checklist_updated'),
            'Đã thêm công việc mới',
        );
    }

    /**
     * CHỨC NĂNG: Đảo trạng thái hoàn thành một công việc phát sinh theo ID.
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
     * CHỨC NĂNG: Xóa một công việc phát sinh khỏi hội thoại.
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
     * CHỨC NĂNG: Thêm một Ghi chú nội bộ vào hội thoại (chỉ team thấy).
     */
    public function addInternalNote(
        StoreInternalNoteRequest $request,
        InboxConversation $conversation,
        ConversationNoteService $noteService,
    ): JsonResponse {
        $validated = $request->validated();
        $noteService->addNote($conversation, (string) $validated['content'], $request->user());

        return BaseResponse::success(
            $this->serializeUpdatedConversation($request, $conversation, 'internal_note_updated'),
            'Đã lưu ghi chú nội bộ',
        );
    }

    /**
     * CHỨC NĂNG: Xóa một Ghi chú nội bộ theo ID.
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
     * @return array<string, mixed>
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
