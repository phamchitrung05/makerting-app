<?php

namespace Modules\VisualStyle\Services;

use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Exceptions\PythonEngineException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Client gọi Python Visual Styles Analyzer
 * (`/api/visual-styles/*`) thông qua `PythonEngineClientContract` dùng
 * chung của Tầng 0 (`Modules/Core`).
 * =====================================================================
 *
 * Tuân thủ nghiêm `docs/architecture/PYTHON_ENGINE_GUIDE.md`:
 * - KHÔNG tự lưu URL/Token hay tự dựng HTTP client riêng.
 * - Fallback an toàn về `null` / mảng rỗng khi Python Engine tạm tắt để
 *   không làm gián đoạn luồng tạo Style thủ công hoặc xem thư viện.
 * =====================================================================
 */
class VisualStylePythonClient
{
    public function __construct(
        private readonly PythonEngineClientContract $pythonEngine,
    ) {}

    /**
     * CHỨC NĂNG: Gửi ảnh dạng base64 sang Python đo bảng màu Lab, độ sáng/bão hòa,
     * mật độ cạnh, tỷ lệ khung và tính SHA-256 / pHash / dHash (có hỗ trợ crop).
     *
     * @param  array{x: float, y: float, width: float, height: float}|null  $cropRect
     * @return array<string, mixed>|null  null khi Python Engine tạm không khả dụng.
     */
    public function analyzeImageBase64(
        string $imageBase64,
        ?array $cropRect = null,
        int $paletteSize = 6,
    ): ?array {
        $payload = [
            'image_base64' => $imageBase64,
            'palette_size' => max(2, min(10, $paletteSize)),
        ];
        if ($cropRect !== null) {
            $payload['crop_rect'] = $cropRect;
        }

        try {
            return $this->pythonEngine->postJson('/api/visual-styles/analyze-image', $payload, 20);
        } catch (PythonEngineException|Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Phân tích ảnh qua đường dẫn an toàn (đã nằm trong `ALLOWED_BASE_DIRS`).
     *
     * @param  array{x: float, y: float, width: float, height: float}|null  $cropRect
     * @return array<string, mixed>|null
     */
    public function analyzeImagePath(
        string $filePath,
        ?array $cropRect = null,
        int $paletteSize = 6,
    ): ?array {
        $payload = [
            'file_path'    => $filePath,
            'palette_size' => max(2, min(10, $paletteSize)),
        ];
        if ($cropRect !== null) {
            $payload['crop_rect'] = $cropRect;
        }

        try {
            return $this->pythonEngine->postJson('/api/visual-styles/analyze-image', $payload, 20);
        } catch (PythonEngineException|Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Đối chiếu SHA-256 / pHash / dHash tìm ảnh trùng & gần trùng.
     *
     * @param  array{sha256?: ?string, phash?: ?string, dhash?: ?string}  $hashes
     * @param  list<array{id: int|string, sha256?: ?string, phash?: ?string, dhash?: ?string}>  $candidates
     * @return array{exact_duplicates: list<array<string, mixed>>, near_duplicates: list<array<string, mixed>>, elapsed_ms: float}
     */
    public function checkDuplicates(array $hashes, array $candidates, int $maxHammingDistance = 8): array
    {
        if ($candidates === []) {
            return ['exact_duplicates' => [], 'near_duplicates' => [], 'elapsed_ms' => 0.0];
        }

        try {
            $res = $this->pythonEngine->postJson('/api/visual-styles/check-duplicates', [
                'sha256'               => $hashes['sha256'] ?? null,
                'phash'                => $hashes['phash'] ?? null,
                'dhash'                => $hashes['dhash'] ?? null,
                'candidates'           => $candidates,
                'max_hamming_distance' => max(0, min(32, $maxHammingDistance)),
            ], 15);

            return [
                'exact_duplicates' => is_array($res['exact_duplicates'] ?? null) ? array_values($res['exact_duplicates']) : [],
                'near_duplicates'  => is_array($res['near_duplicates'] ?? null) ? array_values($res['near_duplicates']) : [],
                'elapsed_ms'       => (float) ($res['elapsed_ms'] ?? 0.0),
            ];
        } catch (PythonEngineException|Throwable) {
            return $this->checkExactInPhpFallback($hashes, $candidates);
        }
    }

    /**
     * CHỨC NĂNG: Tính Top-K cosine similarity nhanh bằng NumPy trên Python Engine (`/api/learning/similarity`).
     *            Trả `null` khi Engine tạm không khả dụng để service gọi fallback sang PHP thuần.
     * INPUT : list<float> $queryVector, list<array{id: string, vector: list<float>}> $candidates, int $topK, float $minScore.
     * OUTPUT: ?list<array{id: string, score: float}>. SIDE EFFECT: gọi HTTP nội bộ sang Python Engine.
     *
     * @param  list<float>  $queryVector
     * @param  list<array{id: string, vector: list<float>}>  $candidates
     * @return list<array{id: string, score: float}>|null
     */
    public function searchSimilarity(
        array $queryVector,
        array $candidates,
        int $topK = 10,
        float $minScore = 0.0,
    ): ?array {
        if ($queryVector === [] || $candidates === []) {
            return [];
        }

        try {
            $res = $this->pythonEngine->postJson('/api/learning/similarity', [
                'query_vector' => $queryVector,
                'candidates'   => $candidates,
                'top_k'        => max(1, min(100, $topK)),
                'min_score'    => $minScore,
            ], 15);

            return is_array($res['matches'] ?? null) ? array_values($res['matches']) : [];
        } catch (PythonEngineException|Throwable) {
            return null;
        }
    }

    /**
     * @param  array{sha256?: ?string, phash?: ?string, dhash?: ?string}  $hashes
     * @param  list<array{id: int|string, sha256?: ?string, phash?: ?string, dhash?: ?string}>  $candidates
     * @return array{exact_duplicates: list<array<string, mixed>>, near_duplicates: list<array<string, mixed>>, elapsed_ms: float}
     */
    private function checkExactInPhpFallback(array $hashes, array $candidates): array
    {
        $targetSha = isset($hashes['sha256']) ? strtolower((string) $hashes['sha256']) : '';
        $exact = [];

        if ($targetSha !== '') {
            foreach ($candidates as $cand) {
                $candSha = isset($cand['sha256']) ? strtolower((string) $cand['sha256']) : '';
                if ($candSha !== '' && $candSha === $targetSha) {
                    $exact[] = [
                        'id'             => $cand['id'],
                        'match_type'     => 'exact_sha256',
                        'phash_distance' => 0,
                        'dhash_distance' => 0,
                        'similarity'     => 1.0,
                    ];
                }
            }
        }

        return [
            'exact_duplicates' => $exact,
            'near_duplicates'  => [],
            'elapsed_ms'       => 0.0,
        ];
    }
}
