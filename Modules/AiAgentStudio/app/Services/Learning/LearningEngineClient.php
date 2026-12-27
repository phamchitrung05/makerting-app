<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Exceptions\PythonEngineException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade gọi sang Python Learning Engine (`/api/learning/*`)
 * thông qua `PythonEngineClientContract` dùng chung của `Modules/Core` (Tầng 0).
 * =====================================================================
 *
 * Tuân thủ chuẩn `PYTHON_ENGINE_GUIDE.md`: không tự lưu URL/Token hay HTTP
 * boilerplate riêng; tự fallback an toàn khi Python Engine tạm tắt.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - normalizeBatch(): gọi `POST /api/learning/normalize` (chuẩn hóa + phát hiện giá động).
 * - searchSimilarity(): gọi `POST /api/learning/similarity` (NumPy cosine Top-K).
 * - pairwiseAudit(): gọi `POST /api/learning/pairwise-audit` (rà soát kho Q&A cũ).
 * =====================================================================
 */
class LearningEngineClient
{
    public function __construct(
        private readonly PythonEngineClientContract $pythonEngine,
    ) {}

    /**
     * CHỨC NĂNG: Gửi lô văn bản Q&A sang Python chuẩn hóa đơn vị & kiểm tra rủi ro giá động.
     *
     * @param  list<array{id?: string|int|null, question: string, answer: string}>  $items
     * @return list<array<string, mixed>>
     *
     * @throws PythonEngineException
     */
    public function normalizeBatch(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $res = $this->pythonEngine->postJson('/api/learning/normalize', ['items' => $items], 15);

        return is_array($res['items'] ?? null) ? array_values($res['items']) : [];
    }

    /**
     * CHỨC NĂNG: Tìm Top-K vector tương đồng nhất qua Python NumPy.
     *
     * @param  list<float>  $queryVector
     * @param  list<array{id: int|string, vector: list<float>, meta?: array<string, mixed>|null}>  $candidates
     * @return array{matches: list<array<string, mixed>>, elapsed_ms: float}
     *
     * @throws PythonEngineException
     */
    public function searchSimilarity(
        array $queryVector,
        array $candidates,
        int $topK = 10,
        float $minScore = 0.0,
    ): array {
        if ($queryVector === [] || $candidates === []) {
            return ['matches' => [], 'elapsed_ms' => 0.0];
        }

        $res = $this->pythonEngine->postJson('/api/learning/similarity', [
            'query_vector' => $queryVector,
            'candidates'   => $candidates,
            'top_k'        => max(1, min(100, $topK)),
            'min_score'    => $minScore,
        ], 15);

        return [
            'matches'    => is_array($res['matches'] ?? null) ? array_values($res['matches']) : [],
            'elapsed_ms' => (float) ($res['elapsed_ms'] ?? 0.0),
        ];
    }

    /**
     * CHỨC NĂNG: Quét rà soát toàn bộ kho Q&A cũ (chỉ đọc) tìm cặp trùng & mục chứa giá động.
     *
     * @param  list<array{id: int, question: string, answer: string, vector?: list<float>|null}>  $items
     * @return array{duplicate_pairs: list<array<string, mixed>>, price_risk_items: list<array<string, mixed>>, total_scanned: int, elapsed_ms: float}
     *
     * @throws PythonEngineException
     */
    public function pairwiseAudit(
        array $items,
        float $minSimilarity = 0.82,
        int $maxPairs = 200,
    ): array {
        if ($items === []) {
            return ['duplicate_pairs' => [], 'price_risk_items' => [], 'total_scanned' => 0, 'elapsed_ms' => 0.0];
        }

        $res = $this->pythonEngine->postJson('/api/learning/pairwise-audit', [
            'items'          => $items,
            'min_similarity' => $minSimilarity,
            'max_pairs'      => $maxPairs,
        ], 30);

        return [
            'duplicate_pairs'  => is_array($res['duplicate_pairs'] ?? null) ? array_values($res['duplicate_pairs']) : [],
            'price_risk_items' => is_array($res['price_risk_items'] ?? null) ? array_values($res['price_risk_items']) : [],
            'total_scanned'    => (int) ($res['total_scanned'] ?? count($items)),
            'elapsed_ms'       => (float) ($res['elapsed_ms'] ?? 0.0),
        ];
    }

    /**
     * CHỨC NĂNG: Gửi lô Episode sang Python `/api/learning/cluster` chạy HDBSCAN gom cụm tình huống.
     *
     * @param  list<array{id: int, conversation_id?: ?int, was_staff_corrected?: bool, outcome?: string, vector: list<float>}>  $episodes
     * @return array{algorithm: string, clusters: list<array<string, mixed>>, members: list<array<string, mixed>>, noise_count: int, elapsed_ms: float}
     *
     * @throws PythonEngineException
     */
    public function clusterEpisodes(
        array $episodes,
        int $minClusterSize = 3,
        int $minSamples = 2,
        int $maxPerConversation = 3,
        int $maxRepresentatives = 5,
    ): array {
        if ($episodes === []) {
            return ['algorithm' => 'hdbscan', 'clusters' => [], 'members' => [], 'noise_count' => 0, 'elapsed_ms' => 0.0];
        }

        $res = $this->pythonEngine->postJson('/api/learning/cluster', [
            'episodes'             => $episodes,
            'min_cluster_size'     => max(2, $minClusterSize),
            'min_samples'          => max(1, $minSamples),
            'max_per_conversation' => max(1, $maxPerConversation),
            'max_representatives'  => max(1, $maxRepresentatives),
        ], 60);

        return [
            'algorithm'   => (string) ($res['algorithm'] ?? 'hdbscan'),
            'clusters'    => is_array($res['clusters'] ?? null) ? array_values($res['clusters']) : [],
            'members'     => is_array($res['members'] ?? null) ? array_values($res['members']) : [],
            'noise_count' => (int) ($res['noise_count'] ?? 0),
            'elapsed_ms'  => (float) ($res['elapsed_ms'] ?? 0.0),
        ];
    }
}
