<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\AiAgentStudio\Enums\CandidateRelationType;
use Modules\AiAgentStudio\Enums\CandidateStatus;
use Modules\AiAgentStudio\Http\Requests\ReviewKnowledgeCandidateRequest;
use Modules\AiAgentStudio\Http\Resources\AiKnowledgeCandidateResource;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;
use Modules\AiAgentStudio\Services\Learning\QaCandidateAnalyzerService;
use Modules\AiAgentStudio\Services\Learning\QaCandidateReviewService;
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị Phòng chờ duyệt Q&A & Quét dọn kho
 * cũ (`AiKnowledgeCandidateController`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index(): phân trang danh sách ứng viên Phòng chờ kèm thống kê 6 quan hệ & giá động.
 * - review(): duyệt / gom biến thể / bổ sung / xử lý mâu thuẫn / từ chối 1 ứng viên.
 * - auditLegacy(): quét chỉ đọc kho `ai_agent_knowledge_items` tìm cặp trùng & giá động.
 * - bulkUnapproveLegacy(): gỡ duyệt hàng loạt Q&A cũ chứa giá động hoặc bị trùng.
 * =====================================================================
 */
class AiKnowledgeCandidateController extends Controller
{
    public function __construct(
        private readonly QaCandidateReviewService $reviewService,
        private readonly QaCandidateAnalyzerService $analyzerService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 15)));
        $status = trim((string) $request->query('status', CandidateStatus::Pending->value));

        $query = AiKnowledgeCandidate::query()
            ->with(['matchedKnowledge'])
            ->orderByDesc('dynamic_price_risk')
            ->orderByDesc('id');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }
        if ($request->filled('relation_type')) {
            $query->where('relation_type', (string) $request->query('relation_type'));
        }
        if ($request->filled('knowledge_domain')) {
            $query->where('knowledge_domain', (string) $request->query('knowledge_domain'));
        }
        if ($request->boolean('only_price_risk')) {
            $query->where('dynamic_price_risk', true);
        }
        if ($request->filled('search')) {
            $kw = '%' . trim((string) $request->query('search')) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->where('question', 'like', $kw)->orWhere('answer', 'like', $kw);
            });
        }

        $paginator = $query->paginate($perPage);

        // Thống kê nhanh cho các thẻ lọc ở Phòng chờ
        $pendingBase = AiKnowledgeCandidate::query()->where('status', CandidateStatus::Pending->value);
        $byRelation = (clone $pendingBase)
            ->selectRaw('relation_type, COUNT(*) as total')
            ->groupBy('relation_type')
            ->pluck('total', 'relation_type')
            ->all();

        $summary = [
            'pending_total' => (clone $pendingBase)->count(),
            'price_risk'    => (clone $pendingBase)->where('dynamic_price_risk', true)->count(),
            'conflict'      => (int) ($byRelation[CandidateRelationType::Conflict->value] ?? 0),
            'paraphrase'    => (int) ($byRelation[CandidateRelationType::Paraphrase->value] ?? 0),
            'complementary' => (int) ($byRelation[CandidateRelationType::Complementary->value] ?? 0),
            'new'           => (int) ($byRelation[CandidateRelationType::New->value] ?? 0),
            'related'       => (int) ($byRelation[CandidateRelationType::Related->value] ?? 0),
        ];

        return BaseResponse::success([
            'items'      => AiKnowledgeCandidateResource::collection($paginator->items())->resolve($request),
            'summary'    => $summary,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function ingest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question'         => ['required', 'string', 'max:2000'],
            'answer'           => ['required', 'string', 'max:8000'],
            'knowledge_domain' => ['nullable', 'string', 'max:64'],
            'category'         => ['nullable', 'string', 'max:80'],
            'tags'             => ['nullable', 'array'],
            'answer_actor'     => ['nullable', 'string', 'max:32'],
        ]);

        $res = $this->analyzerService->ingestCandidate(array_merge($validated, [
            'source_module' => 'ai_agent_studio',
            'source_type'   => 'manual',
            'created_by'    => $request->user()?->id,
        ]));

        return BaseResponse::success([
            'action'               => $res['action'],
            'relation_type'        => $res['relation_type'],
            'dynamic_price_risk'   => $res['dynamic_price_risk'],
            'matched_knowledge_id' => $res['matched_knowledge_id'],
            'candidate'            => $res['candidate']
                ? (new AiKnowledgeCandidateResource($res['candidate']->load('matchedKnowledge')))->resolve($request)
                : null,
        ], 'Đã phân tích ứng viên Q&A vào phòng chờ.');
    }

    public function review(ReviewKnowledgeCandidateRequest $request, AiKnowledgeCandidate $candidate): JsonResponse
    {
        $validated = $request->validated();

        try {
            $result = $this->reviewService->review(
                candidate: $candidate,
                action: (string) $validated['action'],
                data: $validated,
                reviewerId: $request->user()?->id,
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'candidate'              => (new AiKnowledgeCandidateResource($result['candidate']))->resolve($request),
            'published_knowledge_id' => $result['knowledge_item']?->id,
        ], 'Đã xử lý ứng viên Q&A thành công.');
    }

    public function auditLegacy(Request $request): JsonResponse
    {
        $domain = $request->filled('knowledge_domain') ? (string) $request->query('knowledge_domain') : null;
        $minSim = is_numeric($request->query('min_similarity'))
            ? max(0.5, min(0.99, (float) $request->query('min_similarity')))
            : 0.84;

        $report = $this->reviewService->auditLegacyKnowledge($domain, $minSim);

        return BaseResponse::success($report, 'Đã hoàn tất quét rà soát kho Q&A hiện có (chỉ đọc).');
    }

    public function bulkUnapproveLegacy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids'   => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $count = $this->reviewService->bulkUnapprove($validated['ids']);

        return BaseResponse::success(['unapproved_count' => $count], "Đã gỡ duyệt {$count} mục tri thức khỏi kho phục vụ AI.");
    }
}
