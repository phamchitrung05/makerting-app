<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Enums\CandidateRelationType;
use Modules\AiAgentStudio\Enums\CandidateStatus;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;
use Modules\AiAgentStudio\Models\AiKnowledgeEvidence;
use Modules\AiAgentStudio\Models\AiKnowledgeVariant;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgeScorer;
use Modules\AiAgentStudio\Services\StudioPiiAnonymizer;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân tích & phân loại ứng viên Q&A vào Phòng chờ
 * (`QaCandidateAnalyzerService`) — đứng chặn trước Kho Tri thức chung.
 * =====================================================================
 *
 * Quy trình xử lý mỗi Q&A mới rút từ Zalo / nguồn ngoài:
 * 1. Chặn tự xác minh từ `ai_auto`: phản hồi AI không tự trở thành Q&A chuẩn.
 * 2. Ẩn danh PII qua `StudioPiiAnonymizer`.
 * 3. Gọi Python `/api/learning/normalize` (fallback PHP) để chuẩn hóa đơn vị
 *    in ấn (`5 cm` -> `50 mm`) & phát hiện rủi ro giá động (`DYNAMIC_PRICE_RISK`).
 * 4. Tìm ứng viên trùng/gần giống trên cả Kho Tri thức đã duyệt, Biến thể câu hỏi
 *    và Phòng chờ đang pending (khớp chuẩn hóa + vector Top-K + token overlap).
 * 5. Phân loại 6 quan hệ (`new`, `duplicate`, `paraphrase`, `complementary`,
 *    `conflict`, `related`):
 *    - `duplicate` chắc chắn -> cộng bằng chứng vào mục có sẵn, KHÔNG tạo dòng rác!
 *    - Còn lại -> ghi vào `ai_knowledge_candidates` chờ người dùng duyệt.
 * =====================================================================
 */
class QaCandidateAnalyzerService
{
    public function __construct(
        private readonly StudioPiiAnonymizer $anonymizer,
        private readonly StudioKnowledgeScorer $scorer,
        private readonly VectorIndexContract $vectorIndex,
        private readonly KnowledgeVectorSyncService $vectorSync,
        private readonly ?LearningEngineClient $learningEngine = null,
    ) {}

    /**
     * CHỨC NĂNG: Tiếp nhận 1 cặp Q&A thô, phân tích trùng/mâu thuẫn/giá động và ghi Phòng chờ.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $piiContext
     * @return array{action: string, relation_type: string, candidate: ?AiKnowledgeCandidate, matched_knowledge_id: ?int, dynamic_price_risk: bool}
     */
    public function ingestCandidate(array $payload, array $piiContext = []): array
    {
        $actor = strtolower(trim((string) ($payload['answer_actor'] ?? 'staff')));
        if ($actor === 'ai_auto') {
            return [
                'action'               => 'skipped_ai_self_answer',
                'relation_type'        => CandidateRelationType::New->value,
                'candidate'            => null,
                'matched_knowledge_id' => null,
                'dynamic_price_risk'   => false,
            ];
        }

        $question = $this->anonymizer->anonymize(trim((string) ($payload['question'] ?? '')), $piiContext);
        $answer = $this->anonymizer->anonymize(trim((string) ($payload['answer'] ?? '')), $piiContext);
        if ($question === '' || $answer === '') {
            return [
                'action'               => 'skipped_empty',
                'relation_type'        => CandidateRelationType::New->value,
                'candidate'            => null,
                'matched_knowledge_id' => null,
                'dynamic_price_risk'   => false,
            ];
        }

        $domain = trim((string) ($payload['knowledge_domain'] ?? 'chuyen_mon_tu_van')) ?: 'chuyen_mon_tu_van';
        $channelScopeId = isset($payload['channel_scope_id']) && is_numeric($payload['channel_scope_id'])
            ? (int) $payload['channel_scope_id']
            : null;
        $conversationId = isset($payload['source_conversation_id']) && is_numeric($payload['source_conversation_id'])
            ? (int) $payload['source_conversation_id']
            : null;
        $messageIds = $this->normalizeMessageIds($payload['source_message_ids'] ?? []);

        $norm = $this->normalizeAndInspect($question, $answer);
        $normQ = $norm['normalized_question'];
        $normA = $norm['normalized_answer'];
        $priceRisk = $norm['dynamic_price_risk'];
        $priceReasons = $norm['price_risk_reasons'];

        $embeddedQ = $this->vectorSync->embedText($normQ !== '' ? $normQ : $question, 'RETRIEVAL_QUERY');
        $match = $this->findBestMatch(
            question: $question,
            normQ: $normQ,
            domain: $domain,
            channelScopeId: $channelScopeId,
            queryVector: $embeddedQ['vector'] ?? null,
            profileKey: $embeddedQ['profile_key'] ?? null,
        );

        $classification = $this->classifyRelation($normQ, $normA, $answer, $match);
        $relationType = $classification['relation_type'];
        $reason = $classification['reason'];

        // Nếu trùng 100% với Q&A đã duyệt hoặc ứng viên đang chờ -> chỉ cộng bằng chứng, KHÔNG nhân bản dòng!
        if ($relationType === CandidateRelationType::Duplicate->value && $match !== null) {
            if ($match['target_type'] === 'knowledge') {
                $this->attachEvidence(
                    subjectType: 'knowledge',
                    subjectId: $match['target_id'],
                    sourceModule: (string) ($payload['source_module'] ?? 'omni_inbox'),
                    conversationId: $conversationId,
                    messageIds: $messageIds,
                    actorType: $actor,
                );

                return [
                    'action'               => 'merged_duplicate_evidence',
                    'relation_type'        => CandidateRelationType::Duplicate->value,
                    'candidate'            => null,
                    'matched_knowledge_id' => $match['target_id'],
                    'dynamic_price_risk'   => $priceRisk,
                ];
            }

            if ($match['target_type'] === 'candidate') {
                $existingCand = AiKnowledgeCandidate::query()->find($match['target_id']);
                if ($existingCand !== null) {
                    $added = $this->attachEvidence(
                        subjectType: 'candidate',
                        subjectId: (int) $existingCand->id,
                        sourceModule: (string) ($payload['source_module'] ?? 'omni_inbox'),
                        conversationId: $conversationId,
                        messageIds: $messageIds,
                        actorType: $actor,
                    );
                    if ($added) {
                        $existingCand->increment('evidence_count');
                    }

                    return [
                        'action'               => 'merged_pending_candidate',
                        'relation_type'        => CandidateRelationType::Duplicate->value,
                        'candidate'            => $existingCand->fresh(),
                        'matched_knowledge_id' => $existingCand->matched_knowledge_id,
                        'dynamic_price_risk'   => (bool) $existingCand->dynamic_price_risk,
                    ];
                }
            }
        }

        $candidate = DB::transaction(function () use (
            $payload, $domain, $channelScopeId, $conversationId, $messageIds, $actor,
            $question, $normQ, $answer, $relationType, $reason, $match, $priceRisk, $priceReasons
        ): AiKnowledgeCandidate {
            $cand = AiKnowledgeCandidate::query()->create([
                'knowledge_domain'        => $domain,
                'knowledge_type'          => (string) ($payload['knowledge_type'] ?? 'qa'),
                'source_type'             => (string) ($payload['source_type'] ?? 'owner_shadow'),
                'category'                => isset($payload['category']) ? trim((string) $payload['category']) ?: null : null,
                'question'                => $question,
                'normalized_question'     => $normQ,
                'condition_text'          => isset($payload['condition_text']) ? trim((string) $payload['condition_text']) ?: null : null,
                'answer'                  => $answer,
                'tags_json'               => $this->scorer->normalizeTags($payload['tags'] ?? []),
                'conditions_json'         => is_array($payload['conditions'] ?? null) ? $payload['conditions'] : null,
                'relation_type'           => $relationType,
                'matched_knowledge_id'    => $match && $match['target_type'] === 'knowledge' ? $match['target_id'] : null,
                'matched_candidate_id'    => $match && $match['target_type'] === 'candidate' ? $match['target_id'] : null,
                'similarity_score'        => $match ? round((float) $match['score'], 4) : 0.0,
                'relation_reason'         => $reason,
                'dynamic_price_risk'      => $priceRisk,
                'price_risk_reasons_json' => $priceReasons,
                'source_module'           => (string) ($payload['source_module'] ?? 'omni_inbox'),
                'source_conversation_id'  => $conversationId,
                'source_message_ids_json' => $messageIds,
                'answer_actor'            => $actor,
                'channel_scope_id'        => $channelScopeId,
                'evidence_count'          => 1,
                'status'                  => CandidateStatus::Pending->value,
                'created_by'              => isset($payload['created_by']) && is_numeric($payload['created_by']) ? (int) $payload['created_by'] : null,
            ]);

            $this->attachEvidence(
                subjectType: 'candidate',
                subjectId: (int) $cand->id,
                sourceModule: (string) ($payload['source_module'] ?? 'omni_inbox'),
                conversationId: $conversationId,
                messageIds: $messageIds,
                actorType: $actor,
            );

            return $cand;
        });

        // Lưu vector của ứng viên mới vào chỉ mục để các hộp thoại sau không đẻ trùng trong Phòng chờ
        if ($embeddedQ !== null) {
            $this->vectorIndex->upsert(
                entityType: AiLearningVector::TYPE_CANDIDATE_Q,
                entityId: (int) $candidate->id,
                vector: $embeddedQ['vector'],
                contentHash: hash('sha256', $normQ !== '' ? $normQ : $question),
                knowledgeDomain: $domain,
                channelScopeId: $channelScopeId,
                profileKey: $embeddedQ['profile_key'],
            );
        }

        return [
            'action'               => 'created_candidate',
            'relation_type'        => $relationType,
            'candidate'            => $candidate,
            'matched_knowledge_id' => $candidate->matched_knowledge_id,
            'dynamic_price_risk'   => $priceRisk,
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa văn bản & phát hiện rủi ro giá động qua Python (fallback PHP thuần).
     *
     * @return array{normalized_question: string, normalized_answer: string, has_negation: bool, dynamic_price_risk: bool, price_risk_reasons: list<string>}
     */
    public function normalizeAndInspect(string $question, string $answer): array
    {
        if ($this->learningEngine !== null) {
            try {
                $res = $this->learningEngine->normalizeBatch([['id' => 1, 'question' => $question, 'answer' => $answer]]);
                if (isset($res[0]) && is_array($res[0])) {
                    return [
                        'normalized_question' => (string) ($res[0]['normalized_question'] ?? $this->phpNormalize($question)),
                        'normalized_answer'   => (string) ($res[0]['normalized_answer'] ?? $this->phpNormalize($answer)),
                        'has_negation'        => (bool) ($res[0]['has_negation'] ?? false),
                        'dynamic_price_risk'  => (bool) ($res[0]['dynamic_price_risk'] ?? false),
                        'price_risk_reasons'  => is_array($res[0]['price_risk_reasons'] ?? null)
                            ? array_values($res[0]['price_risk_reasons'])
                            : [],
                    ];
                }
            } catch (Throwable) {
                // Fallback an toàn bằng PHP khi Python Engine tạm tắt
            }
        }

        $reasons = $this->phpDetectPriceRisk($question, $answer);

        return [
            'normalized_question' => $this->phpNormalize($question),
            'normalized_answer'   => $this->phpNormalize($answer),
            'has_negation'        => $this->phpHasNegation($question) || $this->phpHasNegation($answer),
            'dynamic_price_risk'  => $reasons !== [],
            'price_risk_reasons'  => $reasons,
        ];
    }

    /**
     * @param  list<float>|null  $queryVector
     * @return array{target_type: string, target_id: int, score: float, question: string, answer: string, exact_match: bool}|null
     */
    private function findBestMatch(
        string $question,
        string $normQ,
        string $domain,
        ?int $channelScopeId,
        ?array $queryVector,
        ?string $profileKey,
    ): ?array {
        // 1. So khớp chuẩn hóa chính xác trên Biến thể & Ứng viên pending
        if ($normQ !== '') {
            $variantHit = AiKnowledgeVariant::query()
                ->with('knowledgeItem')
                ->where('normalized_question', $normQ)
                ->whereHas('knowledgeItem', static fn ($q) => $q->approved()->where('knowledge_domain', $domain))
                ->first();
            if ($variantHit?->knowledgeItem !== null) {
                return [
                    'target_type' => 'knowledge',
                    'target_id'   => (int) $variantHit->knowledgeItem->id,
                    'score'       => 1.0,
                    'question'    => (string) $variantHit->knowledgeItem->title_or_question,
                    'answer'      => (string) $variantHit->knowledgeItem->content_or_answer,
                    'exact_match' => true,
                ];
            }

            $pendingHit = AiKnowledgeCandidate::query()
                ->pending()
                ->where('knowledge_domain', $domain)
                ->where('normalized_question', $normQ)
                ->first();
            if ($pendingHit !== null) {
                return [
                    'target_type' => 'candidate',
                    'target_id'   => (int) $pendingHit->id,
                    'score'       => 1.0,
                    'question'    => (string) $pendingHit->question,
                    'answer'      => (string) $pendingHit->answer,
                    'exact_match' => true,
                ];
            }
        }

        // 2. Tìm theo Vector Cosine Top-K (ưu tiên độ chính xác ngữ nghĩa tiếng Việt)
        if ($queryVector !== null && $queryVector !== []) {
            $hits = $this->vectorIndex->searchTopK(
                queryVector: $queryVector,
                entityTypes: [
                    AiLearningVector::TYPE_KNOWLEDGE_Q,
                    AiLearningVector::TYPE_VARIANT,
                    AiLearningVector::TYPE_CANDIDATE_Q,
                ],
                domains: [$domain],
                channelScopeId: $channelScopeId,
                topK: 5,
                minScore: 0.72,
                profileKey: $profileKey,
            );

            foreach ($hits as $hit) {
                if ($hit['entity_type'] === AiLearningVector::TYPE_KNOWLEDGE_Q) {
                    $item = AiAgentKnowledgeItem::query()->approved()->find($hit['entity_id']);
                    if ($item !== null) {
                        return [
                            'target_type' => 'knowledge',
                            'target_id'   => (int) $item->id,
                            'score'       => (float) $hit['score'],
                            'question'    => (string) $item->title_or_question,
                            'answer'      => (string) $item->content_or_answer,
                            'exact_match' => false,
                        ];
                    }
                } elseif ($hit['entity_type'] === AiLearningVector::TYPE_VARIANT) {
                    $variant = AiKnowledgeVariant::query()->with('knowledgeItem')->find($hit['entity_id']);
                    if ($variant?->knowledgeItem?->is_approved) {
                        return [
                            'target_type' => 'knowledge',
                            'target_id'   => (int) $variant->knowledgeItem->id,
                            'score'       => (float) $hit['score'],
                            'question'    => (string) $variant->knowledgeItem->title_or_question,
                            'answer'      => (string) $variant->knowledgeItem->content_or_answer,
                            'exact_match' => false,
                        ];
                    }
                } elseif ($hit['entity_type'] === AiLearningVector::TYPE_CANDIDATE_Q) {
                    $cand = AiKnowledgeCandidate::query()->pending()->find($hit['entity_id']);
                    if ($cand !== null) {
                        return [
                            'target_type' => 'candidate',
                            'target_id'   => (int) $cand->id,
                            'score'       => (float) $hit['score'],
                            'question'    => (string) $cand->question,
                            'answer'      => (string) $cand->answer,
                            'exact_match' => false,
                        ];
                    }
                }
            }
        }

        // 3. Fallback so khớp từ vựng chuẩn hóa trên kho đã duyệt (khi chưa có embedding)
        return $this->findLexicalBestMatch($question, $normQ, $domain);
    }

    /**
     * @return array{target_type: string, target_id: int, score: float, question: string, answer: string, exact_match: bool}|null
     */
    private function findLexicalBestMatch(string $question, string $normQ, string $domain): ?array
    {
        $items = AiAgentKnowledgeItem::query()
            ->approved()
            ->where('knowledge_domain', $domain)
            ->whereIn('knowledge_type', ['qa', 'guideline'])
            ->latest('id')
            ->limit(300)
            ->get();

        $best = null;
        $qTokens = $this->scorer->tokenize($normQ !== '' ? $normQ : $question);

        foreach ($items as $item) {
            $itemNorm = $this->phpNormalize((string) $item->title_or_question);
            if ($normQ !== '' && $itemNorm === $normQ) {
                return [
                    'target_type' => 'knowledge',
                    'target_id'   => (int) $item->id,
                    'score'       => 1.0,
                    'question'    => (string) $item->title_or_question,
                    'answer'      => (string) $item->content_or_answer,
                    'exact_match' => true,
                ];
            }

            $sim = $this->jaccardTokenSimilarity($qTokens, $this->scorer->tokenize($itemNorm));
            if ($sim >= 0.65 && ($best === null || $sim > $best['score'])) {
                $best = [
                    'target_type' => 'knowledge',
                    'target_id'   => (int) $item->id,
                    'score'       => $sim,
                    'question'    => (string) $item->title_or_question,
                    'answer'      => (string) $item->content_or_answer,
                    'exact_match' => false,
                ];
            }
        }

        return $best;
    }

    /**
     * @param  array{target_type: string, target_id: int, score: float, question: string, answer: string, exact_match: bool}|null  $match
     * @return array{relation_type: string, reason: string}
     */
    private function classifyRelation(string $normQ, string $normA, string $rawAnswer, ?array $match): array
    {
        if ($match === null || $match['score'] < 0.72) {
            return [
                'relation_type' => CandidateRelationType::New->value,
                'reason'        => 'Chưa có câu hỏi tương đương trong kho tri thức hoặc phòng chờ.',
            ];
        }

        $score = (float) $match['score'];
        $existingNormA = $this->phpNormalize($match['answer']);
        $answerSim = $this->jaccardTokenSimilarity(
            $this->scorer->tokenize($normA),
            $this->scorer->tokenize($existingNormA),
        );

        $newNeg = $this->phpHasNegation($rawAnswer);
        $oldNeg = $this->phpHasNegation($match['answer']);

        // Phát hiện mâu thuẫn: câu hỏi rất giống nhau nhưng trái chiều phủ định hoặc đáp án khác xa
        if ($score >= 0.84 && (($newNeg !== $oldNeg && $answerSim < 0.65) || ($answerSim < 0.22 && mb_strlen($rawAnswer, 'UTF-8') >= 12))) {
            return [
                'relation_type' => CandidateRelationType::Conflict->value,
                'reason'        => sprintf(
                    'Câu hỏi trùng khớp cao (%.0f%%) nhưng câu trả lời có dấu hiệu trái chiều hoặc khác hẳn bản đang có — cần kiểm duyệt thủ công.',
                    $score * 100,
                ),
            ];
        }

        if (($match['exact_match'] || $score >= 0.94) && $answerSim >= 0.65) {
            return [
                'relation_type' => CandidateRelationType::Duplicate->value,
                'reason'        => sprintf('Trùng hoàn toàn với bản hiện có (%.0f%%).', $score * 100),
            ];
        }

        if ($score >= 0.84 && $answerSim >= 0.55) {
            return [
                'relation_type' => CandidateRelationType::Paraphrase->value,
                'reason'        => sprintf('Cùng ý nghĩa với bản hiện có (%.0f%%), nên gom làm biến thể câu hỏi.', $score * 100),
            ];
        }

        if ($score >= 0.82 && mb_strlen($rawAnswer, 'UTF-8') > mb_strlen($match['answer'], 'UTF-8') + 20) {
            return [
                'relation_type' => CandidateRelationType::Complementary->value,
                'reason'        => sprintf('Câu hỏi gần giống (%.0f%%) nhưng câu trả lời mới chi tiết hơn, có thể bổ sung vào bản cũ.', $score * 100),
            ];
        }

        return [
            'relation_type' => CandidateRelationType::Related->value,
            'reason'        => sprintf('Liên quan đến bản hiện có (%.0f%%), nên kiểm tra điều kiện áp dụng riêng.', $score * 100),
        ];
    }

    /**
     * CHỨC NĂNG: Ghi 1 dòng bằng chứng chống trùng (`evidence_hash`).
     *
     * @param  list<int>  $messageIds
     */
    public function attachEvidence(
        string $subjectType,
        int $subjectId,
        string $sourceModule,
        ?int $conversationId,
        array $messageIds,
        string $actorType,
    ): bool {
        sort($messageIds);
        $hashPayload = implode('|', [$sourceModule, (string) ($conversationId ?? 0), implode(',', $messageIds), $actorType]);
        $hash = hash('sha256', $hashPayload);

        $exists = AiKnowledgeEvidence::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('evidence_hash', $hash)
            ->exists();
        if ($exists) {
            return false;
        }

        AiKnowledgeEvidence::query()->create([
            'subject_type'     => $subjectType,
            'subject_id'       => $subjectId,
            'source_module'    => $sourceModule,
            'conversation_id'  => $conversationId,
            'message_ids_json' => $messageIds,
            'actor_type'       => $actorType,
            'evidence_hash'    => $hash,
            'is_revoked'       => false,
        ]);

        return true;
    }

    /** @return list<int> */
    private function normalizeMessageIds(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($id): int => is_numeric($id) ? (int) $id : 0, $raw),
            static fn (int $id): bool => $id > 0,
        )));
    }

    public function phpNormalize(string $raw): string
    {
        $text = trim($raw);
        if ($text === '') {
            return '';
        }

        $text = preg_replace_callback(
            '/(?<!\d)(\d+(?:[.,]\d+)?)\s*[x×\*]\s*(\d+(?:[.,]\d+)?)\s*cm\b/iu',
            static fn (array $m): string => (rtrim(rtrim(sprintf('%.2f', (float) str_replace(',', '.', $m[1]) * 10), '0'), '.'))
                . 'x' . (rtrim(rtrim(sprintf('%.2f', (float) str_replace(',', '.', $m[2]) * 10), '0'), '.')) . ' mm',
            $text,
        ) ?? $text;

        $text = preg_replace_callback(
            '/(?<!\d)(\d+(?:[.,]\d+)?)\s*cm\b/iu',
            static fn (array $m): string => rtrim(rtrim(sprintf('%.2f', (float) str_replace(',', '.', $m[1]) * 10), '0'), '.') . ' mm',
            $text,
        ) ?? $text;

        $text = preg_replace('/(?<!\d)(\d+(?:[.,]\d+)?)\s*mm\b/iu', '$1 mm', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return mb_strtolower(trim($text), 'UTF-8');
    }

    private function phpHasNegation(string $text): bool
    {
        return preg_match('/(?<!\p{L})(?:không|ko|k\b|khong|chưa|chua|đừng|dung|tránh|tranh|cấm|cam)(?!\p{L})/iu', $text) === 1;
    }

    /** @return list<string> */
    private function phpDetectPriceRisk(string $question, string $answer): array
    {
        $reasons = [];
        $combined = trim($question . ' ' . $answer);

        if (preg_match_all('/(?<!\d)(?:\d{1,3}(?:[.,]\d{3})+\s*(?:đ|d|vnđ|vnd)?|\d+(?:[.,]\d+)?\s*(?:k|nghìn|ngàn|tr|triệu|đ|vnđ|vnd))(?!\p{L})/iu', $answer, $matches)) {
            $filtered = array_values(array_filter($matches[0], static function (string $m) use ($answer): bool {
                return ! (str_ends_with(strtolower($m), 'k') && preg_match('/' . preg_quote($m, '/') . '\s*(?:tem|cái|con|tờ|hộp|túi|sp)\b/iu', $answer) === 1);
            }));
            if ($filtered !== []) {
                $reasons[] = 'Câu trả lời chứa mức giá cụ thể (' . implode(', ', array_slice($filtered, 0, 3)) . ')';
            }
        }

        if (preg_match('/(?:giảm|bớt|fix|ưu\s*đãi|chiết\s*khấu)\s+(?:còn|xuống|cho|riêng|thêm|\d+)/iu', $combined) === 1) {
            $reasons[] = 'Thỏa thuận giảm giá / chiết khấu riêng';
        }
        if (preg_match('/(?:miễn\s*phí|free)\s*(?:thiết\s*kế|tk|ship|giao\s*hàng|vận\s*chuyển)/iu', $combined) === 1) {
            $reasons[] = 'Cam kết miễn phí thiết kế / vận chuyển';
        }

        return $reasons;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function jaccardTokenSimilarity(array $a, array $b): float
    {
        $normA = array_values(array_unique(array_map(static fn (string $t): string => Str::ascii($t), $a)));
        $normB = array_values(array_unique(array_map(static fn (string $t): string => Str::ascii($t), $b)));
        if ($normA === [] || $normB === []) {
            return 0.0;
        }

        $inter = count(array_intersect($normA, $normB));
        $union = count(array_unique(array_merge($normA, $normB)));

        return $union > 0 ? round($inter / $union, 4) : 0.0;
    }
}
