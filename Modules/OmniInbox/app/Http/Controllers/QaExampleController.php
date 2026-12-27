<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Modules\AiAgentStudio\Enums\CandidateStatus;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Services\Learning\KnowledgeVectorSyncService;
use Modules\AiAgentStudio\Services\Learning\QaCandidateReviewService;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Ai\Learning\ApprovedQaRepository;
use Modules\OmniInbox\Ai\Learning\ConversationLearningService;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Http\Requests\DistillQaConversationRequest;
use Modules\OmniInbox\Http\Requests\StoreQaExampleRequest;
use Modules\OmniInbox\Http\Requests\UpdateQaExampleRequest;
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
     * CHỨC NĂNG: Trả danh sách đồng bộ cho Tab "AI Học" trong ô chat:
     * - `items`      : các mục Q&A đã nằm trong Kho Tri thức (`ai_agent_knowledge_items`).
     * - `candidates` : các ứng viên Q&A đang chờ duyệt trong Phòng chờ (`ai_knowledge_candidates`).
     * - `episodes`   : các mảnh tình huống (`ai_learning_episodes`) AI vừa ghi nhận từ hội thoại này.
     */
    public function indexByConversation(Request $request, InboxConversation $conversation): JsonResponse
    {
        $items = $this->repository->forConversationKnowledge((int) $conversation->id);
        $approvedCount = $items->where('is_approved', true)->count();
        $legacyPendingCount = $items->where('is_approved', false)->count();

        $candidates = [];
        if (Schema::hasTable('ai_knowledge_candidates')) {
            $candidates = AiKnowledgeCandidate::query()
                ->with('matchedKnowledge:id,title_or_question,content_or_answer')
                ->where('source_conversation_id', (int) $conversation->id)
                ->where('status', CandidateStatus::Pending->value)
                ->orderByDesc('dynamic_price_risk')
                ->orderByDesc('id')
                ->limit(30)
                ->get()
                ->map(static fn (AiKnowledgeCandidate $c): array => [
                    'id'                   => (int) $c->id,
                    'record_kind'          => 'candidate',
                    'source_type'          => (string) ($c->source_type ?: 'manual'),
                    'knowledge_domain'     => (string) $c->knowledge_domain,
                    'knowledge_type'       => (string) ($c->knowledge_type ?: 'qa'),
                    'category'             => $c->category,
                    'customer_question'    => (string) $c->question,
                    'staff_answer'         => (string) $c->answer,
                    'tags'                 => is_array($c->tags_json) ? array_values($c->tags_json) : [],
                    'relation_type'        => $c->relation_type?->value ?? 'new',
                    'relation_label'       => $c->relation_type?->label() ?? 'Mới',
                    'relation_color'       => $c->relation_type?->color() ?? 'primary',
                    'similarity_score'     => $c->similarity_score !== null ? round((float) $c->similarity_score, 3) : null,
                    'matched_knowledge_id' => $c->matched_knowledge_id ? (int) $c->matched_knowledge_id : null,
                    'matched_knowledge'    => $c->matchedKnowledge ? [
                        'id'                => (int) $c->matchedKnowledge->id,
                        'title_or_question' => (string) $c->matchedKnowledge->title_or_question,
                        'content_or_answer' => (string) $c->matchedKnowledge->content_or_answer,
                    ] : null,
                    'dynamic_price_risk'   => (bool) $c->dynamic_price_risk,
                    'price_risk_reasons'   => is_array($c->price_risk_reasons_json) ? array_values($c->price_risk_reasons_json) : [],
                    'evidence_count'       => (int) $c->evidence_count,
                    'distinct_box_count'   => (int) $c->distinct_box_count,
                    'is_approved'          => false,
                    'created_at'           => $c->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $episodes = [];
        if (Schema::hasTable('ai_learning_episodes')) {
            $episodes = AiLearningEpisode::query()
                ->with('scenario:id,code,title,status')
                ->where('conversation_id', (int) $conversation->id)
                ->latest('id')
                ->limit(15)
                ->get()
                ->map(static fn (AiLearningEpisode $ep): array => [
                    'id'                     => (int) $ep->id,
                    'context_before'         => (string) $ep->context_before,
                    'signals'                => is_array($ep->signals_json) ? array_values($ep->signals_json) : [],
                    'observed_action'        => $ep->observed_action,
                    'staff_response_excerpt' => $ep->staff_response_excerpt,
                    'outcome'                => (string) ($ep->outcome ?: 'unknown'),
                    'was_staff_corrected'    => (bool) $ep->was_staff_corrected,
                    'status'                 => $ep->status?->value ?? 'unassigned',
                    'status_label'           => $ep->status?->label() ?? 'Chờ gom cụm',
                    'assigned_scenario'      => $ep->scenario ? [
                        'id'    => (int) $ep->scenario->id,
                        'code'  => (string) $ep->scenario->code,
                        'title' => (string) $ep->scenario->title,
                    ] : null,
                    'created_at'             => $ep->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $candidatesCount = count($candidates);
        $episodesCount = count($episodes);

        return BaseResponse::success([
            'items'                   => InboxQaExampleResource::collection($items)->resolve($request),
            'candidates'              => $candidates,
            'episodes'                => $episodes,
            'counts'                  => [
                'all'        => $items->count() + $candidatesCount,
                'pending'    => $legacyPendingCount + $candidatesCount,
                'approved'   => $approvedCount,
                'candidates' => $candidatesCount,
                'episodes'   => $episodesCount,
            ],
            'last_learned_message_id' => $conversation->last_learned_message_id
                ? (int) $conversation->last_learned_message_id
                : null,
        ]);
    }

    /**
     * CHỨC NĂNG: Duyệt / Gộp biến thể / Cập nhật bản chuẩn / Từ chối ứng viên Q&A
     * ngay tại Tab "AI Học" trong ô chat (ủy quyền qua `QaCandidateReviewService`).
     */
    public function reviewCandidate(Request $request, AiKnowledgeCandidate $candidate): JsonResponse
    {
        if (! app()->bound(QaCandidateReviewService::class)) {
            return BaseResponse::error('Dịch vụ duyệt Phòng chờ Q&A chưa sẵn sàng.', 503);
        }

        $validated = $request->validate([
            'action'              => ['required', 'string', 'in:approve_new,merge_variant,update_existing,replace_existing,keep_existing,reject'],
            'question'            => ['nullable', 'string', 'max:2000'],
            'answer'              => ['nullable', 'string', 'max:8000'],
            'target_knowledge_id' => ['nullable', 'integer'],
            'review_note'         => ['nullable', 'string', 'max:500'],
        ]);

        try {
            /** @var QaCandidateReviewService $reviewer */
            $reviewer = app(QaCandidateReviewService::class);
            $res = $reviewer->review(
                candidate: $candidate,
                action: (string) $validated['action'],
                data: $validated,
                reviewerId: $request->user()?->id ? (int) $request->user()->id : null,
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        return BaseResponse::success([
            'action'         => (string) $validated['action'],
            'candidate_id'   => (int) $candidate->id,
            'knowledge_item' => $res['knowledge_item'] ? (new InboxQaExampleResource($res['knowledge_item']))->resolve($request) : null,
        ], 'Đã xử lý ứng viên Q&A từ phòng chờ');
    }

    /**
     * CHỨC NĂNG: Kích hoạt nút "Lọc bài học ngay" cho hội thoại đang mở (đẩy vào hàng đợi TaskCenter).
     */
    public function distillConversation(DistillQaConversationRequest $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validated();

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
    public function storeForConversation(StoreQaExampleRequest $request, InboxConversation $conversation): JsonResponse
    {
        $validated = $request->validated();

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

        if ($isApproved && app()->bound(KnowledgeVectorSyncService::class)) {
            app(KnowledgeVectorSyncService::class)->syncKnowledgeItem($created);
        }

        return BaseResponse::created(
            (new InboxQaExampleResource($created))->resolve($request),
            'Đã lưu mẫu Q&A cho AI',
        );
    }

    /**
     * CHỨC NĂNG: Chỉnh sửa nhanh nội dung câu hỏi, câu trả lời, chủ đề hoặc tags của mục tri thức.
     */
    public function update(UpdateQaExampleRequest $request, int $qaExample): JsonResponse
    {
        $target = $this->repository->findKnowledgeOrExample($qaExample);
        if ($target === null) {
            return BaseResponse::error('Không tìm thấy mẫu Q&A.', 404);
        }

        $validated = $request->validated();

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
