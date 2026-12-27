<?php

namespace Modules\CoreAi\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO đầu ra chuẩn cho lệnh Embedding từ `CoreAiGateway`.
 * =====================================================================
 *
 * Mọi vector trả ra đều đã chuẩn hóa độ dài đơn vị L2 (`||v|| = 1`) để
 * phép nhân vô hướng (`dot product`) tương đương chính xác `cosine similarity`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - l2Normalize(): chuẩn hóa 1 vector float về độ dài đơn vị L2.
 * - toRunOutput(): tóm tắt gọn lưu `ai_runs.output_json` (không nhét mảng float nặng).
 * =====================================================================
 */
final readonly class AiEmbeddingResponse
{
    /**
     * @param  list<list<float>>  $vectors
     */
    public function __construct(
        public array $vectors,
        public int $dimensions,
        public AiUsageDto $usage,
        public string $providerKey = '',
        public string $modelId = '',
        public int $latencyMs = 0,
    ) {}

    /**
     * CHỨC NĂNG: Chuẩn hóa L2 một mảng số thực float về độ dài đơn vị.
     * INPUT: array<int|string, mixed> $raw. OUTPUT: list<float>.
     *
     * @param  array<int|string, mixed>  $raw
     * @return list<float>
     */
    public static function l2Normalize(array $raw): array
    {
        $floats = [];
        $sumSq = 0.0;
        foreach ($raw as $val) {
            $f = (float) $val;
            $floats[] = $f;
            $sumSq += $f * $f;
        }

        if ($sumSq <= 1e-18) {
            return $floats;
        }

        $invNorm = 1.0 / sqrt($sumSq);
        foreach ($floats as $i => $f) {
            $floats[$i] = $f * $invNorm;
        }

        return $floats;
    }

    /**
     * CHỨC NĂNG: Tóm tắt kết quả lưu vào `ai_runs.output_json`.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toRunOutput(): array
    {
        return [
            'vectors_count' => count($this->vectors),
            'dimensions'    => $this->dimensions,
            'provider_key'  => $this->providerKey,
            'model_id'      => $this->modelId,
            'latency_ms'    => $this->latencyMs,
        ];
    }
}
