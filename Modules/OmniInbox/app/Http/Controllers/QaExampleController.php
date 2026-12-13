<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Ai\Learning\ApprovedQaRepository;
use Modules\OmniInbox\Ai\Learning\ConversationLearningService;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Http\Resources\InboxQaExampleResource;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý kho mẫu Q&A AI Tự Học của OmniInbox
 * (`QaExampleController`) — đọc/ghi trực tiếp bảng `ai_agent_knowledge_items`
 * qua `ApprovedQaRepository` nhưng giữ nguyên JSON response cho tab **AI Học**.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - indexByConversation(): danh sách tri thức rút trích từ hội thoại kèm counts.
 * - distillConversation(): đẩy Job lọc bài học vào hàng đợi TaskCenter.
 * - storeForConversation(): lưu thủ công 1 mẫu Q&A (ẩn danh PII & lưu Kho Tri thức chung).
 * - update(): chỉnh sửa câu hỏi, câu trả lời, category, tags trên Studio & bản sao dự phòng.
 * - approve() / unapprove(): duyệt hoặc bỏ duyệt 1 chạm.
 * - destroy(): xóa / bỏ qua mục tri thức khỏi kho.
 * =====================================================================
 */
class QaExampleController extends Controller
{
    public function __construct(
        protected readonly ApprovedQaRepository $repository,
        protected readonly ConversationLearningService $learningService,
    ) {}

    /**
     * CHỨC NĂNG: Trả danh sách mẫu Q&A từ `ai_agent_knowledge_items` của hội thoại kèm counts.
     */
    public function indexByConversation(Request $request, InboxConversation $conversation): JsonResponse
    {
        $items = $this->repository->forConversationKnowledge((int) $conversation->id);
        $approvedCount = $items->where('is_approved', true)->count();
        $pendingCount = $items->where('is_approved', false)->count();

        return BaseResponse::success([
            'items'                   => InboxQaExampleResource::collection($items)->resolve($request),
            'counts'                  => [
                'all'      => $items->count(),
                'pending'  => $pendingCount,
                'approved' => $approvedCount,
            ],
            'last_learned_message_id' => $conversation->last_learned_message_id
                ? (int) $conversation->last_learned_message_id
                : null,
        ]);
    }

    /**
     * CHỨC NĂNG: Kích hoạt nút "Lọc bài học ngay" cho hội thoại đang mở (đẩy vào hàng đợi TaskCenter).
     */
    public function distillConversation(Request $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validate([
            'only_new' => ['sometimes', 'boolean'],
        ]);

        $forceFullWindow = ! ((bool) ($validated['only_new'] ?? false));

        $taskRun = $this->learningService->enqueue(
            conversation: $conversation,
            sourceType: QaExampleSourceType::Manual->value,
            sourceMessageId: null,
            initiatedBy: $request->user()?->id ? (int) $request->user()->id : null,
            delaySeconds: null,
            debounceToken: null,
            forceFullWindow: $forceFullWindow,
        );

        if ($taskRun === null) {
            return BaseResponse::error('Hội thoại này chưa có tin nhắn phù hợp để AI lọc bài học.', 422);
        }

        return BaseResponse::accepted([
            'task_run_id'     => $taskRun->id,
            'status'          => $taskRun->status,
            'title'           => $taskRun->title,
            'conversation_id' => (int) $conversation->id,
        ], 'Đã đưa hội thoại vào hàng đợi AI Tự Học');
    }

    /**
     * CHỨC NĂNG: Lưu thủ công 1 mẫu Q&A từ hội thoại đang mở vào Kho Tri thức chung (ẩn danh PII).
     */
    public function storeForConversation(Request $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validate([
            'customer_question' => ['required', 'string', 'max:2000'],
            'staff_answer'      => ['required', 'string', 'max:4000'],
            'category'          => ['nullable', 'string', 'max:80'],
            'tags'              => ['nullable', 'array', 'max:10'],
            'tags.*'            => ['string', 'max:60'],
            'source_message_id' => ['nullable', 'integer', 'min:1'],
            'is_approved'       => ['sometimes', 'boolean'],
        ]);

        $conversation->loadMissing('contact');
        $isApproved = array_key_exists('is_approved', $validated)
            ? (bool) $validated['is_approved']
            : true;

        $created = $this->repository->createKnowledgeForConversation([
            'inbox_channel_id'       => $conversation->inbox_channel_id,
            'source_conversation_id' => $conversation->id,
            'source_message_id'      => $validated['source_message_id'] ?? null,
            'source_type'            => QaExampleSourceType::Manual->value,
            'category'               => $validated['category'] ?? null,
            'customer_question'      => $validated['customer_question'],
            'staff_answer'           => $validated['staff_answer'],
            'tags_json'              => $validated['tags'] ?? [],
            'is_approved'            => $isApproved,
            'approved_by'            => $isApproved ? $request->user()?->id : null,
            'approved_at'            => $isApproved ? now() : null,
        ], $conversation->contact, anonymize: true);

        return BaseResponse::created(
            (new InboxQaExampleResource($created))->resolve($request),
            'Đã lưu mẫu Q&A cho AI',
        );
    }

    /**
     * CHỨC NĂNG: Chỉnh sửa nhanh nội dung câu hỏi, câu trả lời, chủ đề hoặc tags của mục tri thức.
     */
    public function update(Request $request, int $qaExample): JsonResponse
    {
        $target = $this->repository->findKnowledgeOrExample($qaExample);
        if ($target === null) {
            return BaseResponse::error('Không tìm thấy mẫu Q&A.', 404);
        }

        $validated = $request->validate([
            'customer_question' => ['sometimes', 'required', 'string', 'max:2000'],
            'staff_answer'      => ['sometimes', 'required', 'string', 'max:4000'],
            'category'          => ['nullable', 'string', 'max:80'],
            'tags'              => ['nullable', 'array', 'max:10'],
            'tags.*'            => ['string', 'max:60'],
            'is_approved'       => ['sometimes', 'boolean'],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $updated = $this->repository->updateKnowledgeTarget($target, $validated, $userId);

        return BaseResponse::success(
            (new InboxQaExampleResource($updated))->resolve($request),
            'Đã cập nhật mẫu Q&A',
        );
    }

    /**
     * CHỨC NĂNG: Duyệt mẫu Q&A 1 chạm để AI Agent bắt đầu sử dụng khi tư vấn.
     */
    public function approve(Request $request, int $qaExample): JsonResponse
    {
        $target = $this->repository->findKnowledgeOrExample($qaExample);
        if ($target === null) {
            return BaseResponse::error('Không tìm thấy mẫu Q&A.', 404);
        }

        $updated = $this->repository->approve($target, $request->user()?->id ? (int) $request->user()->id : null);

        return BaseResponse::success(
            (new InboxQaExampleResource($updated))->resolve($request),
            'Đã duyệt mẫu Q&A cho AI',
        );
    }

    /**
     * CHỨC NĂNG: Bỏ duyệt mẫu Q&A (đưa lại về trạng thái chờ duyệt).
     */
    public function unapprove(Request $request, int $qaExample): JsonResponse
    {
        $target = $this->repository->findKnowledgeOrExample($qaExample);
        if ($target === null) {
            return BaseResponse::error('Không tìm thấy mẫu Q&A.', 404);
        }

        $updated = $this->repository->unapprove($target);

        return BaseResponse::success(
            (new InboxQaExampleResource($updated))->resolve($request),
            'Đã chuyển mẫu Q&A về trạng thái chờ duyệt',
        );
    }

    /**
     * CHỨC NĂNG: Xóa / bỏ qua 1 mẫu Q&A khỏi Kho Tri thức.
     */
    public function destroy(int $qaExample): JsonResponse
    {
        $target = $this->repository->findKnowledgeOrExample($qaExample);
        if ($target === null) {
            return BaseResponse::error('Không tìm thấy mẫu Q&A.', 404);
        }

        $id = $this->repository->deleteKnowledgeTarget($target);

        return BaseResponse::success(['id' => $id], 'Đã xóa mẫu Q&A');
    }
}
