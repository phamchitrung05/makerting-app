<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Ai\Learning\ApprovedQaRepository;
use Modules\OmniInbox\Ai\Learning\ConversationLearningService;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Http\Resources\InboxQaExampleResource;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxQaExample;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý kho mẫu Q&A AI Tự Học của OmniInbox
 * (`QaExampleController`) — phục vụ tab **AI Học** cạnh tab Media.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - indexByConversation(): danh sách mẫu Q&A rút trích từ 1 hội thoại kèm counts.
 * - distillConversation(): bấm nút "Lọc bài học ngay" đẩy Job vào hàng đợi AI Tự Học.
 * - storeForConversation(): lưu thủ công 1 mẫu Q&A (ẩn danh PII tự động).
 * - update(): chỉnh sửa nhanh câu hỏi, câu trả lời, category, tags.
 * - approve() / unapprove(): duyệt hoặc bỏ duyệt mẫu Q&A 1 chạm.
 * - destroy(): xóa / bỏ qua mẫu không cần học.
 * =====================================================================
 */
class QaExampleController extends Controller
{
    public function __construct(
        protected readonly ApprovedQaRepository $repository,
        protected readonly ConversationLearningService $learningService,
    ) {}

    /**
     * CHỨC NĂNG: Trả danh sách mẫu Q&A đã lọc từ hội thoại kèm thống kê chờ duyệt / đã duyệt.
     */
    public function indexByConversation(Request $request, InboxConversation $conversation): JsonResponse
    {
        $items = $this->repository->forConversation((int) $conversation->id);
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
     * CHỨC NĂNG: Lưu thủ công 1 mẫu Q&A từ hội thoại đang mở (tự ẩn danh PII).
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

        $created = $this->repository->createExample([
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
     * CHỨC NĂNG: Chỉnh sửa nhanh nội dung câu hỏi, câu trả lời, chủ đề hoặc tags của mẫu Q&A.
     */
    public function update(Request $request, InboxQaExample $qaExample): JsonResponse
    {
        $validated = $request->validate([
            'customer_question' => ['sometimes', 'required', 'string', 'max:2000'],
            'staff_answer'      => ['sometimes', 'required', 'string', 'max:4000'],
            'category'          => ['nullable', 'string', 'max:80'],
            'tags'              => ['nullable', 'array', 'max:10'],
            'tags.*'            => ['string', 'max:60'],
            'is_approved'       => ['sometimes', 'boolean'],
        ]);

        $updates = [];
        if (array_key_exists('customer_question', $validated)) {
            $updates['customer_question'] = trim((string) $validated['customer_question']);
        }
        if (array_key_exists('staff_answer', $validated)) {
            $updates['staff_answer'] = trim((string) $validated['staff_answer']);
        }
        if (array_key_exists('category', $validated)) {
            $cat = trim((string) ($validated['category'] ?? ''));
            $updates['category'] = $cat !== '' ? Str::limit($cat, 80, '') : null;
        }
        if (array_key_exists('tags', $validated)) {
            $tags = is_array($validated['tags'])
                ? array_values(array_unique(array_filter(array_map(static fn ($t): string => trim((string) $t), $validated['tags']))))
                : [];
            $updates['tags_json'] = $tags !== [] ? $tags : null;
        }
        if (array_key_exists('is_approved', $validated)) {
            $approved = (bool) $validated['is_approved'];
            $updates['is_approved'] = $approved;
            $updates['approved_by'] = $approved ? $request->user()?->id : null;
            $updates['approved_at'] = $approved ? now() : null;
        }

        if ($updates !== []) {
            $qaExample->forceFill($updates)->save();
        }

        return BaseResponse::success(
            (new InboxQaExampleResource($qaExample->refresh()))->resolve($request),
            'Đã cập nhật mẫu Q&A',
        );
    }

    /**
     * CHỨC NĂNG: Duyệt mẫu Q&A 1 chạm để AI Agent bắt đầu sử dụng khi tư vấn.
     */
    public function approve(Request $request, InboxQaExample $qaExample): JsonResponse
    {
        $updated = $this->repository->approve($qaExample, $request->user()?->id ? (int) $request->user()->id : null);

        return BaseResponse::success(
            (new InboxQaExampleResource($updated))->resolve($request),
            'Đã duyệt mẫu Q&A cho AI',
        );
    }

    /**
     * CHỨC NĂNG: Bỏ duyệt mẫu Q&A (đưa lại về trạng thái chờ duyệt).
     */
    public function unapprove(Request $request, InboxQaExample $qaExample): JsonResponse
    {
        $updated = $this->repository->unapprove($qaExample);

        return BaseResponse::success(
            (new InboxQaExampleResource($updated))->resolve($request),
            'Đã chuyển mẫu Q&A về trạng thái chờ duyệt',
        );
    }

    /**
     * CHỨC NĂNG: Xóa / bỏ qua 1 mẫu Q&A khỏi danh sách học.
     */
    public function destroy(InboxQaExample $qaExample): JsonResponse
    {
        $id = (int) $qaExample->id;
        $qaExample->delete();

        return BaseResponse::success(['id' => $id], 'Đã xóa mẫu Q&A');
    }
}
