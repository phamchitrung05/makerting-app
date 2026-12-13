<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Http\Requests\StoreKnowledgeItemRequest;
use Modules\AiAgentStudio\Http\Requests\UpdateKnowledgeItemRequest;
use Modules\AiAgentStudio\Http\Resources\AiAgentKnowledgeItemResource;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị Kho Tri thức chung `AiAgentStudio`
 * (`AiAgentKnowledgeController`) — CRUD, lọc đa chiều, options & duyệt 1 chạm.
 * =====================================================================
 *
 * Cung cấp bộ API chuẩn `BaseResponse` cho màn hình Kho Tri thức & Sandbox Lab:
 * - `index()`    : phân trang `VDataTableServer` lọc theo `knowledge_domain`,
 *                  `knowledge_type`, `source_type`, `is_approved`, `channel_scope_id`, `search`.
 * - `options()`  : trả danh sách domains, types, source_types & thống kê nhanh.
 * - `show()`     : chi tiết 1 mục tri thức.
 * - `store()`    : tạo mới tri thức (hỗ trợ ẩn danh PII tự động & Sandbox lưu nhanh).
 * - `update()`   : chỉnh sửa tri thức (partial update).
 * - `approve()` / `unapprove()`: bật/tắt trạng thái duyệt 1 chạm.
 * - `destroy()`  : xóa cứng hoặc tắt mềm (`?soft=1`) mục tri thức.
 * =====================================================================
 */
class AiAgentKnowledgeController extends Controller
{
    public function __construct(
        protected readonly StudioKnowledgeRepositoryContract $repository,
    ) {}

    /**
     * GET /api/v1/admin/ai-agent-studio/knowledge
     * INPUT: Request (?search, ?knowledge_domain, ?knowledge_type, ?source_type, ?is_approved, ?channel_scope_id, ?itemsPerPage).
     * OUTPUT: BaseResponse::dataTable items=AiAgentKnowledgeItemResource.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('itemsPerPage', $request->integer('per_page', 15))));
        $search = trim((string) $request->query('search', ''));
        $domain = trim((string) $request->query('knowledge_domain', ''));
        $type = trim((string) $request->query('knowledge_type', ''));
        $sourceType = trim((string) $request->query('source_type', ''));
        $isApproved = $request->query('is_approved');
        $channelScopeId = $request->query('channel_scope_id');

        $allowedSorts = ['id', 'knowledge_domain', 'knowledge_type', 'source_type', 'is_approved', 'usage_count', 'created_at', 'updated_at'];
        $sortBy = (string) $request->query('sortBy', 'updated_at');
        if (! in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'updated_at';
        }
        $orderBy = strtolower((string) $request->query('orderBy', 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = AiAgentKnowledgeItem::query()
            ->when($domain !== '', fn ($q) => $q->where('knowledge_domain', $domain))
            ->when($type !== '', fn ($q) => $q->where('knowledge_type', $type))
            ->when($sourceType !== '', fn ($q) => $q->where('source_type', $sourceType))
            ->when($isApproved !== null && $isApproved !== '', fn ($q) => $q->where('is_approved', filter_var($isApproved, FILTER_VALIDATE_BOOLEAN)))
            ->when($channelScopeId !== null && $channelScopeId !== '', fn ($q) => $q->where('channel_scope_id', (int) $channelScopeId))
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search): void {
                $like = "%{$search}%";
                $w->where('title_or_question', 'like', $like)
                    ->orWhere('condition_text', 'like', $like)
                    ->orWhere('content_or_answer', 'like', $like)
                    ->orWhere('category', 'like', $like)
                    ->orWhere('tags_json', 'like', $like);
            }))
            ->orderBy($sortBy, $orderBy)
            ->orderByDesc('id');

        $paginator = $query->paginate($perPage)->appends($request->query());

        return BaseResponse::dataTable(
            $paginator->setCollection(
                AiAgentKnowledgeItemResource::collection($paginator->getCollection())->collection
            )
        );
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/knowledge/options
     * INPUT: không. OUTPUT: BaseResponse::success {domains, types, source_types, summary}.
     */
    public function options(): JsonResponse
    {
        $types = array_map(static fn (KnowledgeType $t): array => [
            'value' => $t->value,
            'label' => $t->label(),
        ], KnowledgeType::cases());

        $sourceTypes = array_map(static fn (KnowledgeSourceType $s): array => [
            'value' => $s->value,
            'label' => $s->label(),
        ], KnowledgeSourceType::cases());

        $total = AiAgentKnowledgeItem::query()->count();
        $approved = AiAgentKnowledgeItem::query()->where('is_approved', true)->count();

        return BaseResponse::success([
            'domains'      => KnowledgeDomain::options(),
            'types'        => $types,
            'source_types' => $sourceTypes,
            'summary'      => [
                'total'    => $total,
                'approved' => $approved,
                'pending'  => max(0, $total - $approved),
                'by_type'  => [
                    KnowledgeType::Qa->value        => AiAgentKnowledgeItem::query()->where('knowledge_type', KnowledgeType::Qa->value)->count(),
                    KnowledgeType::Guideline->value => AiAgentKnowledgeItem::query()->where('knowledge_type', KnowledgeType::Guideline->value)->count(),
                    KnowledgeType::Rule->value      => AiAgentKnowledgeItem::query()->where('knowledge_type', KnowledgeType::Rule->value)->count(),
                ],
            ],
        ]);
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/knowledge/{knowledge}
     * INPUT: AiAgentKnowledgeItem. OUTPUT: BaseResponse::success AiAgentKnowledgeItemResource.
     */
    public function show(AiAgentKnowledgeItem $knowledge): JsonResponse
    {
        return BaseResponse::success(new AiAgentKnowledgeItemResource($knowledge));
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/knowledge
     * INPUT: StoreKnowledgeItemRequest. OUTPUT: BaseResponse::created AiAgentKnowledgeItemResource.
     */
    public function store(StoreKnowledgeItemRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = auth()->id() !== null ? (int) auth()->id() : null;
        $isApproved = array_key_exists('is_approved', $data) ? (bool) $data['is_approved'] : true;
        $anonymize = array_key_exists('anonymize', $data) ? (bool) $data['anonymize'] : true;

        $item = $this->repository->upsertKnowledge([
            'knowledge_domain'  => $data['knowledge_domain'],
            'knowledge_type'    => $data['knowledge_type'],
            'source_type'       => $data['source_type'] ?? KnowledgeSourceType::Manual->value,
            'category'          => $data['category'] ?? null,
            'title_or_question' => $data['title_or_question'],
            'condition_text'    => $data['condition_text'] ?? null,
            'original_answer'   => $data['original_answer'] ?? null,
            'content_or_answer' => $data['content_or_answer'],
            'tags_json'         => $data['tags_json'] ?? [],
            'source_module'     => $data['source_module'] ?? 'ai_agent_studio',
            'source_ref_type'   => $data['source_ref_type'] ?? null,
            'source_ref_id'     => $data['source_ref_id'] ?? null,
            'channel_scope_id'  => $data['channel_scope_id'] ?? null,
            'is_approved'       => $isApproved,
            'approved_by'       => $isApproved ? $userId : null,
            'created_by'        => $userId,
        ], anonymize: $anonymize);

        return BaseResponse::created(
            new AiAgentKnowledgeItemResource($item),
            'Đã lưu mục tri thức thành công'
        );
    }

    /**
     * PUT/PATCH /api/v1/admin/ai-agent-studio/knowledge/{knowledge}
     * INPUT: UpdateKnowledgeItemRequest, AiAgentKnowledgeItem. OUTPUT: BaseResponse::success AiAgentKnowledgeItemResource.
     */
    public function update(UpdateKnowledgeItemRequest $request, AiAgentKnowledgeItem $knowledge): JsonResponse
    {
        $data = $request->validated();
        $anonymize = array_key_exists('anonymize', $data) ? (bool) $data['anonymize'] : false;
        unset($data['anonymize']);

        if (array_key_exists('is_approved', $data)) {
            $approved = (bool) $data['is_approved'];
            $data['approved_by'] = $approved && auth()->id() !== null ? (int) auth()->id() : null;
        }

        $updated = $this->repository->updateById((int) $knowledge->id, $data, anonymize: $anonymize) ?? $knowledge;

        return BaseResponse::success(
            new AiAgentKnowledgeItemResource($updated),
            'Cập nhật mục tri thức thành công'
        );
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/knowledge/{knowledge}/approve
     * INPUT: AiAgentKnowledgeItem. OUTPUT: BaseResponse::success AiAgentKnowledgeItemResource.
     */
    public function approve(AiAgentKnowledgeItem $knowledge): JsonResponse
    {
        $userId = auth()->id() !== null ? (int) auth()->id() : null;
        $updated = $this->repository->approve((int) $knowledge->id, $userId) ?? $knowledge;

        return BaseResponse::success(
            new AiAgentKnowledgeItemResource($updated),
            'Đã duyệt mục tri thức'
        );
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/knowledge/{knowledge}/unapprove
     * INPUT: AiAgentKnowledgeItem. OUTPUT: BaseResponse::success AiAgentKnowledgeItemResource.
     */
    public function unapprove(AiAgentKnowledgeItem $knowledge): JsonResponse
    {
        $updated = $this->repository->unapprove((int) $knowledge->id) ?? $knowledge;

        return BaseResponse::success(
            new AiAgentKnowledgeItemResource($updated),
            'Đã chuyển mục tri thức về trạng thái chờ duyệt'
        );
    }

    /**
     * DELETE /api/v1/admin/ai-agent-studio/knowledge/{knowledge}
     * INPUT: Request (?soft=1), AiAgentKnowledgeItem. OUTPUT: BaseResponse::success.
     */
    public function destroy(Request $request, AiAgentKnowledgeItem $knowledge): JsonResponse
    {
        $id = (int) $knowledge->id;
        $hardDelete = ! $request->boolean('soft', false);
        $this->repository->deleteOrDisableById($id, hardDelete: $hardDelete);

        return BaseResponse::success(
            ['id' => $id, 'hard_deleted' => $hardDelete],
            $hardDelete ? 'Đã xóa mục tri thức thành công' : 'Đã tắt duyệt mục tri thức thành công'
        );
    }
}
