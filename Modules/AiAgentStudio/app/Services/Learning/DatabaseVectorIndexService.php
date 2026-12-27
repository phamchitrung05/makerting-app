<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver lưu & tìm kiếm vector trên DB hiện tại kết hợp
 * Python NumPy (`/api/learning/similarity`), tự fallback dot-product PHP
 * nếu Python Engine tạm tắt.
 * =====================================================================
 */
class DatabaseVectorIndexService implements VectorIndexContract
{
    public function __construct(
        private readonly ?LearningEngineClient $learningEngine = null,
    ) {}

    /**
     * @param  list<float>  $vector
     */
    public function upsert(
        string $entityType,
        int $entityId,
        array $vector,
        string $contentHash,
        ?string $knowledgeDomain = null,
        ?int $channelScopeId = null,
        string $profileKey = 'default',
    ): void {
        if ($vector === [] || ! Schema::hasTable('ai_learning_vectors')) {
            return;
        }

        AiLearningVector::query()->updateOrCreate(
            [
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'profile_key' => $profileKey,
            ],
            [
                'knowledge_domain' => $knowledgeDomain,
                'channel_scope_id' => $channelScopeId,
                'dimensions'       => count($vector),
                'content_hash'     => $contentHash,
                'vector_blob'      => AiLearningVector::packVector($vector),
            ],
        );
    }

    /**
     * @param  list<string>  $entityTypes
     */
    public function deleteForEntity(array $entityTypes, int $entityId): void
    {
        if ($entityTypes === [] || ! Schema::hasTable('ai_learning_vectors')) {
            return;
        }

        AiLearningVector::query()
            ->whereIn('entity_type', $entityTypes)
            ->where('entity_id', $entityId)
            ->delete();
    }

    /**
     * @param  list<float>  $queryVector
     * @param  list<string>  $entityTypes
     * @param  list<string>|null  $domains
     * @return list<array{entity_type: string, entity_id: int, score: float, knowledge_domain: ?string, channel_scope_id: ?int}>
     */
    public function searchTopK(
        array $queryVector,
        array $entityTypes,
        ?array $domains = null,
        ?int $channelScopeId = null,
        int $topK = 10,
        float $minScore = 0.0,
        ?string $profileKey = null,
    ): array {
        if ($queryVector === [] || $entityTypes === [] || ! Schema::hasTable('ai_learning_vectors')) {
            return [];
        }

        $dim = count($queryVector);
        $query = AiLearningVector::query()
            ->whereIn('entity_type', $entityTypes)
            ->where('dimensions', $dim);

        if ($profileKey !== null && $profileKey !== '') {
            $query->where('profile_key', $profileKey);
        }
        if ($domains !== null && $domains !== []) {
            $query->whereIn('knowledge_domain', $domains);
        }
        if ($channelScopeId !== null) {
            $query->where(static function ($q) use ($channelScopeId): void {
                $q->whereNull('channel_scope_id')->orWhere('channel_scope_id', $channelScopeId);
            });
        }

        $rows = $query->limit(5000)->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $candidates = [];
        $metaByKey = [];
        foreach ($rows as $row) {
            $vec = $row->unpackVector();
            if (count($vec) !== $dim) {
                continue;
            }
            $compositeId = "{$row->entity_type}:{$row->entity_id}";
            $candidates[] = [
                'id'     => $compositeId,
                'vector' => $vec,
            ];
            $metaByKey[$compositeId] = [
                'entity_type'      => (string) $row->entity_type,
                'entity_id'        => (int) $row->entity_id,
                'knowledge_domain' => $row->knowledge_domain,
                'channel_scope_id' => $row->channel_scope_id !== null ? (int) $row->channel_scope_id : null,
            ];
        }

        if ($candidates === []) {
            return [];
        }

        // Ưu tiên tính ma trận cosine siêu tốc bằng Python NumPy; fallback về PHP nếu Engine tạm tắt
        if ($this->learningEngine !== null) {
            try {
                $res = $this->learningEngine->searchSimilarity($queryVector, $candidates, $topK, $minScore);
                $out = [];
                foreach ($res['matches'] as $match) {
                    $key = (string) ($match['id'] ?? '');
                    if (! isset($metaByKey[$key])) {
                        continue;
                    }
                    $out[] = array_merge($metaByKey[$key], ['score' => (float) ($match['score'] ?? 0.0)]);
                }

                return $out;
            } catch (Throwable) {
                // Fallback an toàn về tính toán PHP thuần
            }
        }

        return $this->searchInPhpFallback($queryVector, $candidates, $metaByKey, $topK, $minScore);
    }

    /**
     * @param  list<float>  $queryVector
     * @param  list<array{id: string, vector: list<float>}>  $candidates
     * @param  array<string, array{entity_type: string, entity_id: int, knowledge_domain: ?string, channel_scope_id: ?int}>  $metaByKey
     * @return list<array{entity_type: string, entity_id: int, score: float, knowledge_domain: ?string, channel_scope_id: ?int}>
     */
    private function searchInPhpFallback(
        array $queryVector,
        array $candidates,
        array $metaByKey,
        int $topK,
        float $minScore,
    ): array {
        $qNorm = $this->vectorNorm($queryVector);
        if ($qNorm <= 1e-12) {
            return [];
        }

        $scored = [];
        foreach ($candidates as $cand) {
            $vec = $cand['vector'];
            $vNorm = $this->vectorNorm($vec);
            if ($vNorm <= 1e-12) {
                continue;
            }
            $dot = 0.0;
            foreach ($queryVector as $i => $qv) {
                $dot += $qv * $vec[$i];
            }
            $score = $dot / ($qNorm * $vNorm);
            if ($score >= $minScore) {
                $key = $cand['id'];
                $scored[] = array_merge($metaByKey[$key], ['score' => round($score, 6)]);
            }
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, max(1, $topK));
    }

    /** @param list<float> $vec */
    private function vectorNorm(array $vec): float
    {
        $sum = 0.0;
        foreach ($vec as $v) {
            $sum += $v * $v;
        }

        return sqrt($sum);
    }
}
