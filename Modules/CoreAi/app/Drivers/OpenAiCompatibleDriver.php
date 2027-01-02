<?php

namespace Modules\CoreAi\Drivers;

use Modules\CoreAi\DTOs\AiResolvedModelDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver cho các cổng nói chuẩn OpenAI API.
 * =====================================================================
 *
 * Kế thừa `OpenAiDriver` — dùng chung payload /chat/completions,
 * /images/generations, /audio/*. Khác biệt:
 * - `key()` trả 'openai-compatible'.
 * - `test()` thử GET {base}/models; 404 vẫn coi ok.
 * - `headers()` bỏ Authorization khi apiKey rỗng (Ollama/LM Studio).
 *
 * Phù hợp: Ollama, LM Studio, vLLM, LiteLLM, OpenRouter, Together,
 * Groq, Mistral-compatible, Azure OpenAI-compatible gateway...
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AiResolvedModelDto + Request DTO (như OpenAiDriver).
 * - OUTPUT: Response DTO chuẩn.
 * =====================================================================
 */
class OpenAiCompatibleDriver extends OpenAiDriver
{
    /** INPUT: không. OUTPUT: 'openai-compatible'. */
    public function key(): string
    {
        return 'openai-compatible';
    }

    /** INPUT: apiKey (có thể rỗng). OUTPUT: headers — bỏ auth khi không key. */
    protected function headers(string $apiKey): array
    {
        if ($apiKey === '') {
            return [];
        }

        return $this->client()->buildAuthHeaders('Authorization', $apiKey, 'Bearer');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ping — GET {base}/models; 404 coi như ok.
     * =====================================================================
     * INPUT: resolved. OUTPUT: array{ok,latency_ms,message,models?}.
     * =====================================================================
     */
    public function test(AiResolvedModelDto $resolved): array
    {
        $start = microtime(true);
        $isWokey = $this->isWokeyProvider($resolved->provider);
        $modelsUrl = $this->url($resolved->provider, 'models')
            . ($isWokey ? '?output_modalities=all' : '');

        try {
            $res = $this->client()->request(
                $resolved->provider,
                'GET',
                $modelsUrl,
                $this->headers($resolved->apiKey),
                null,
                ['timeout' => 15]
            );
            $data = json_decode($res->body, true);
            $rows = is_array($data['data'] ?? null) ? $data['data'] : null;
            $count = $rows !== null ? count($rows) : null;
            $ms = (int) round((microtime(true) - $start) * 1000);

            $payload = [
                'ok' => true,
                'latency_ms' => $ms,
                'message' => 'Kết nối thành công' . ($count !== null ? " — {$count} models" : ''),
                'models' => $rows !== null ? array_column($rows, 'id') : [],
            ];

            if ($isWokey && $rows !== null) {
                $payload['model_meta'] = $this->extractWokeyModelMeta($rows);
            }

            return $payload;
        } catch (AiGatewayException $e) {
            $ms = (int) round((microtime(true) - $start) * 1000);

            // Chỉ tha 404 (endpoint /models không có — Ollama/LM Studio).
            // 400/422 (invalid_request) là lỗi request/base_url sai -> ok:false.
            if ($e->errorCode() === 'not_found') {
                return [
                    'ok' => true,
                    'latency_ms' => $ms,
                    'message' => 'Kết nối được (endpoint /models không khả dụng)',
                    'models' => [],
                ];
            }

            return [
                'ok' => false,
                'latency_ms' => $ms,
                'message' => $e->getMessage(),
                'error_code' => $e->errorCode(),
            ];
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhận diện riêng cổng Wokey (wokey.ai) để bật lấy đủ
     * model ảnh/video (`output_modalities=all`) và ánh xạ metadata gốc.
     * =====================================================================
     * INPUT: AiProvider $provider. OUTPUT: bool.
     */
    protected function isWokeyProvider(AiProvider $provider): bool
    {
        $host = strtolower((string) parse_url((string) $provider->base_url, PHP_URL_HOST));

        return $host === 'wokey.ai' || str_ends_with($host, '.wokey.ai');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trích nhãn hiển thị & capability chính xác từ payload
     * `GET /v1/models?output_modalities=all` của Wokey (không đoán tên).
     * =====================================================================
     * INPUT: array<int, mixed> $rows.
     * OUTPUT: array<string, array{label: string, capabilities: list<string>}>.
     */
    protected function extractWokeyModelMeta(array $rows): array
    {
        $meta = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || $row['id'] === '') {
                continue;
            }

            $id = $row['id'];
            $arch = is_array($row['architecture'] ?? null) ? $row['architecture'] : [];
            $outputMods = is_array($arch['output_modalities'] ?? null) ? array_map('strtolower', $arch['output_modalities']) : [];
            $inputMods = is_array($arch['input_modalities'] ?? null) ? array_map('strtolower', $arch['input_modalities']) : [];
            $supportedParams = is_array($row['supported_parameters'] ?? null) ? array_map('strtolower', $row['supported_parameters']) : [];

            $caps = [];
            if (in_array('image', $outputMods, true)) {
                $caps[] = AiModel::CAP_IMAGE_GENERATION;
            }
            if (in_array('text', $outputMods, true)) {
                $caps[] = AiModel::CAP_TEXT_GENERATION;
                if (in_array('image', $inputMods, true)) {
                    $caps[] = AiModel::CAP_VISION;
                }
                if (in_array('tools', $supportedParams, true)) {
                    $caps[] = AiModel::CAP_TOOL_CALLING;
                }
            }

            $label = is_string($row['name'] ?? null) && trim($row['name']) !== ''
                ? trim($row['name'])
                : $id;

            $meta[$id] = [
                'label' => $label,
                'capabilities' => array_values(array_unique($caps)),
            ];
        }

        return $meta;
    }
}