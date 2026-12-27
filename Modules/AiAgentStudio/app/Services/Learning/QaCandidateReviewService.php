<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Enums\CandidateStatus;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;
use Modules\AiAgentStudio\Models\AiKnowledgeEvidence;
use Modules\AiAgentStudio\Models\AiKnowledgeVariant;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ phê duyệt Phòng chờ Q&A & Quét rà soát kho cũ
 * (`QaCandidateReviewService`).
 * =====================================================================
 *
 * Hỗ trợ 6 hành động duyệt rõ ràng:
 * - `approve_new`     : tạo mới 1 dòng sạch vào `ai_agent_knowledge_items` (`is_approved = true`).
 * - `merge_variant`   : gắn câu hỏi làm biến thể (`ai_knowledge_variants`) của Q&A chuẩn đã có.
 * - `update_existing` : bổ sung/cập nhật câu trả lời của Q&A chuẩn đã có.
 * - `replace_existing`: thay thế bản cũ bằng bản mới (xử lý mâu thuẫn `CONFLICT`).
 * - `keep_existing`   : giữ nguyên bản cũ, đóng ứng viên (`merged`) + chuyển bằng chứng.
 * - `reject`          : từ chối ứng viên, không đưa vào Kho Tri thức chung.
 * =====================================================================
 */
class QaCandidateReviewService
{
    public function __construct(
        private readonly StudioKnowledgeRepositoryContract $knowledgeRepo,
        private readonly KnowledgeVectorSyncService $vectorSync,
        private readonly QaCandidateAnalyzerService $analyzer,
        private readonly ?LearningEngineClient $learningEngine = null,
    ) {}

    /**
     * CHỨC NĂNG: Thực thi quyết định duyệt của nhân viên trên 1 ứng viên Phòng chờ.
     *
     * @param  array<string, mixed>  $data
     * @return array{candidate: AiKnowledgeCandidate, knowledge_item: ?AiAgentKnowledgeItem}
     */
    public function review(AiKnowledgeCandidate $candidate, string $action, array $data = [], ?int $reviewerId = null): array
    {
        if ($candidate->status !== CandidateStatus::Pending) {
            throw new InvalidArgumentException('Ứng viên này đã được xử lý trước đó.');
        }

        $question = trim((string) ($data['question'] ?? $candidate->question));
        $answer = trim((string) ($data['answer'] ?? $candidate->answer));
        $category = array_key_exists('category', $data) ? $data['category'] : $candidate->category;
        $reviewNote = isset($data['review_note']) ? trim((string) $data['review_note']) ?: null : null;
        $targetKnowledgeId = isset($data['target_knowledge_id']) && is_numeric($data['target_knowledge_id'])
            ? (int) $data['target_knowledge_id']
            : ($candidate->matched_knowledge_id !== null ? (int) $candidate->matched_knowledge_id : null);

        $result = DB::transaction(function () use (
            $candidate, $action, $question, $answer, $category, $reviewNote, $targetKnowledgeId, $reviewerId
        ): array {
            $publishedItem = null;

            if ($action === 'reject') {
                $candidate->update([
                    'status'      => CandidateStatus::Rejected->value,
                    'reviewed_by' => $reviewerId,
                    'reviewed_at' => now(),
                    'review_note' => $reviewNote,
                ]);

                return ['candidate' => $candidate->fresh(['matchedKnowledge']), 'knowledge_item' => null];
            }

            if ($action === 'approve_new') {
                $publishedItem = $this->knowledgeRepo->upsertKnowledge([
                    'knowledge_domain'  => $candidate->knowledge_domain,
                    'knowledge_type'    => $candidate->knowledge_type ?: 'qa',
                    'source_type'       => $candidate->source_type,
                    'category'          => $category,
                    'title_or_question' => $question,
                    'condition_text'    => $candidate->condition_text,
                    'content_or_answer' => $answer,
                    'tags_json'         => $candidate->tags_json ?? [],
                    'source_module'     => $candidate->source_module,
                    'source_ref_type'   => $candidate->source_conversation_id ? 'inbox_conversation' : null,
                    'source_ref_id'     => $candidate->source_conversation_id,
                    'channel_scope_id'  => $candidate->channel_scope_id,
                    'is_approved'       => true,
                    'approved_by'       => $reviewerId,
                    'approved_at'       => now(),
                    'created_by'        => $candidate->created_by ?? $reviewerId,
                ], [], true);

                $this->transferEvidencesToKnowledge((int) $candidate->id, (int) $publishedItem->id);
                $candidate->update([
                    'question'               => $question,
                    'answer'                 => $answer,
                    'status'                 => CandidateStatus::Approved->value,
                    'published_knowledge_id' => (int) $publishedItem->id,
                    'reviewed_by'            => $reviewerId,
                    'reviewed_at'            => now(),
                    'review_note'            => $reviewNote,
                ]);

                return ['candidate' => $candidate->fresh(['matchedKnowledge', 'publishedKnowledge']), 'knowledge_item' => $publishedItem];
            }

            // Các hành động gộp/cập nhật/giữ bản cũ đều cần mục đích `targetKnowledgeId`
            $target = $targetKnowledgeId !== null ? AiAgentKnowledgeItem::query()->find($targetKnowledgeId) : null;
            if ($target === null) {
                throw new InvalidArgumentException('Không tìm thấy Q&A chuẩn trong kho để gộp hoặc cập nhật.');
            }

            if ($action === 'merge_variant') {
                $normQ = $this->analyzer->phpNormalize($question);
                $variant = AiKnowledgeVariant::query()->firstOrCreate(
                    [
                        'knowledge_item_id'   => (int) $target->id,
                        'normalized_question' => $normQ,
                    ],
                    [
                        'question_variant'    => $question,
                        'source_candidate_id' => (int) $candidate->id,
                        'created_by'          => $reviewerId,
                    ],
                );
                $this->vectorSync->syncVariant($variant, $target);
            } elseif (in_array($action, ['update_existing', 'replace_existing'], true)) {
                $target = $this->knowledgeRepo->updateById((int) $target->id, [
                    'title_or_question' => $action === 'replace_existing' ? $question : $target->title_or_question,
                    'content_or_answer' => $answer,
                    'category'          => $category ?: $target->category,
                    'is_approved'       => true,
                    'approved_by'       => $reviewerId,
                    'approved_at'       => now(),
                ], [], true) ?? $target;
            } elseif ($action !== 'keep_existing') {
                throw new InvalidArgumentException("Hành động duyệt [{$action}] không hợp lệ.");
            }

            $this->transferEvidencesToKnowledge((int) $candidate->id, (int) $target->id);
            $candidate->update([
                'status'                 => CandidateStatus::Merged->value,
                'published_knowledge_id' => (int) $target->id,
                'reviewed_by'            => $reviewerId,
                'reviewed_at'            => now(),
                'review_note'            => $reviewNote,
            ]);

            return ['candidate' => $candidate->fresh(['matchedKnowledge', 'publishedKnowledge']), 'knowledge_item' => $target->fresh()];
        });

        // Dọn vector pending của ứng viên đã xử lý và cập nhật vector cho bản chuẩn
        $this->vectorSync->deleteCandidateVectors((int) $candidate->id);
        if ($result['knowledge_item'] instanceof AiAgentKnowledgeItem) {
            $this->vectorSync->syncKnowledgeItem($result['knowledge_item']);
        }

        return $result;
    }

    /**
     * CHỨC NĂNG: Quét rà soát kho Q&A cũ (CHỈ ĐỌC) tìm các cặp trùng & mục chứa giá động.
     *
     * @return array{total_scanned: int, duplicate_pairs: list<array<string, mixed>>, price_risk_items: list<array<string, mixed>>, elapsed_ms: float}
     */
    public function auditLegacyKnowledge(?string $domain = null, float $minSimilarity = 0.84): array
    {
        $query = AiAgentKnowledgeItem::query()
            ->whereIn('knowledge_type', ['qa', 'guideline'])
            ->orderByDesc('is_approved')
            ->orderByDesc('id')
            ->limit(1000);

        if ($domain !== null && trim($domain) !== '') {
            $query->where('knowledge_domain', trim($domain));
        }

        $items = $query->get();
        if ($items->isEmpty()) {
            return ['total_scanned' => 0, 'duplicate_pairs' => [], 'price_risk_items' => [], 'elapsed_ms' => 0.0];
        }

        $itemsById = $items->keyBy('id');
        $vectorsById = AiLearningVector::query()
            ->where('entity_type', AiLearningVector::TYPE_KNOWLEDGE_Q)
            ->whereIn('entity_id', $items->pluck('id')->all())
            ->get()
            ->keyBy('entity_id');

        $payload = [];
        foreach ($items as $item) {
            $vecRow = $vectorsById->get($item->id);
            $payload[] = [
                'id'       => (int) $item->id,
                'question' => (string) $item->title_or_question,
                'answer'   => (string) $item->content_or_answer,
                'vector'   => $vecRow ? $vecRow->unpackVector() : null,
            ];
        }

        $rawAudit = null;
        if ($this->learningEngine !== null) {
            try {
                $rawAudit = $this->learningEngine->pairwiseAudit($payload, $minSimilarity, 150);
            } catch (Throwable) {
                $rawAudit = null;
            }
        }

        if ($rawAudit === null) {
            $rawAudit = $this->phpFallbackAudit($items->all());
        }

        $enrichedPairs = [];
        foreach ($rawAudit['duplicate_pairs'] as $pair) {
            $left = $itemsById->get((int) $pair['left_id']);
            $right = $itemsById->get((int) $pair['right_id']);
            if ($left === null || $right === null) {
                continue;
            }
            $enrichedPairs[] = [
                'similarity'             => (float) ($pair['similarity'] ?? 1.0),
                'exact_normalized_match' => (bool) ($pair['exact_normalized_match'] ?? false),
                'left'                   => $this->briefItem($left),
                'right'                  => $this->briefItem($right),
            ];
        }

        $enrichedPriceRisks = [];
        foreach ($rawAudit['price_risk_items'] as $risk) {
            $item = $itemsById->get((int) $risk['id']);
            if ($item === null) {
                continue;
            }
            $enrichedPriceRisks[] = [
                'item'    => $this->briefItem($item),
                'reasons' => is_array($risk['reasons'] ?? null) ? array_values($risk['reasons']) : [],
            ];
        }

        return [
            'total_scanned'    => (int) ($rawAudit['total_scanned'] ?? count($payload)),
            'duplicate_pairs'  => $enrichedPairs,
            'price_risk_items' => $enrichedPriceRisks,
            'elapsed_ms'       => (float) ($rawAudit['elapsed_ms'] ?? 0.0),
        ];
    }

    /**
     * CHỨC NĂNG: Gỡ duyệt hàng loạt các Q&A cũ chứa giá động hoặc trùng lặp sau khi admin xác nhận.
     *
     * @param  list<int>  $ids
     */
    public function bulkUnapprove(array $ids): int
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($clean === []) {
            return 0;
        }

        $count = AiAgentKnowledgeItem::query()
            ->whereIn('id', $clean)
            ->update(['is_approved' => false]);

        foreach ($clean as $id) {
            $this->vectorSync->deleteKnowledgeItemVectors($id);
        }

        return $count;
    }

    private function transferEvidencesToKnowledge(int $candidateId, int $knowledgeId): void
    {
        $evidences = AiKnowledgeEvidence::query()
            ->where('subject_type', 'candidate')
            ->where('subject_id', $candidateId)
            ->get();

        foreach ($evidences as $ev) {
            $this->analyzer->attachEvidence(
                subjectType: 'knowledge',
                subjectId: $knowledgeId,
                sourceModule: (string) $ev->source_module,
                conversationId: $ev->conversation_id,
                messageIds: is_array($ev->message_ids_json) ? $ev->message_ids_json : [],
                actorType: (string) $ev->actor_type,
            );
        }
    }

    /**
     * @param  list<AiAgentKnowledgeItem>  $items
     * @return array{total_scanned: int, duplicate_pairs: list<array<string, mixed>>, price_risk_items: list<array<string, mixed>>, elapsed_ms: float}
     */
    private function phpFallbackAudit(array $items): array
    {
        $byNorm = [];
        $priceRisks = [];
        foreach ($items as $item) {
            $inspect = $this->analyzer->normalizeAndInspect((string) $item->title_or_question, (string) $item->content_or_answer);
            if ($inspect['dynamic_price_risk']) {
                $priceRisks[] = ['id' => (int) $item->id, 'reasons' => $inspect['price_risk_reasons']];
            }
            $norm = $inspect['normalized_question'];
            if (mb_strlen($norm, 'UTF-8') >= 4) {
                $byNorm[$norm][] = (int) $item->id;
            }
        }

        $pairs = [];
        foreach ($byNorm as $ids) {
            $n = count($ids);
            if ($n < 2) {
                continue;
            }
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $pairs[] = [
                        'left_id'                => min($ids[$i], $ids[$j]),
                        'right_id'               => max($ids[$i], $ids[$j]),
                        'similarity'             => 1.0,
                        'exact_normalized_match' => true,
                    ];
                }
            }
        }

        return [
            'total_scanned'    => count($items),
            'duplicate_pairs'  => array_slice($pairs, 0, 150),
            'price_risk_items' => $priceRisks,
            'elapsed_ms'       => 0.0,
        ];
    }

    /** @return array<string, mixed> */
    private function briefItem(AiAgentKnowledgeItem $item): array
    {
        return [
            'id'                => (int) $item->id,
            'knowledge_domain'  => (string) $item->knowledge_domain,
            'knowledge_type'    => (string) $item->knowledge_type,
            'category'          => $item->category,
            'title_or_question' => (string) $item->title_or_question,
            'content_or_answer' => (string) $item->content_or_answer,
            'is_approved'       => (bool) $item->is_approved,
            'usage_count'       => (int) $item->usage_count,
            'updated_at'        => $item->updated_at?->toIso8601String(),
        ];
    }
}
