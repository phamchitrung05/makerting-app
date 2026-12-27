<?php

namespace Modules\CoreAi\DTOs;

use Modules\CoreAi\Models\AiModel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO đầu vào cho lệnh tạo vector ngữ nghĩa (Embedding)
 * qua `CoreAiGatewayContract::embed()`.
 * =====================================================================
 *
 * Hỗ trợ tạo vector theo lô (`texts[]`) trong 1 lượt gọi HTTP tới
 * Gemini (`:batchEmbedContents`) hoặc OpenAI / OpenAI-compatible (`/embeddings`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : danh sách chuỗi `$texts`, số chiều mục tiêu `$dimensions?`, `$taskType?`,
 *           `$providerKey?`, `$modelId?`, `$module`, `$operation`.
 * - OUTPUT: readonly DTO gửi xuống `CoreAiGateway` & driver.
 * =====================================================================
 */
final readonly class AiEmbeddingRequest
{
    /**
     * @param  list<string>  $texts
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public array $texts,
        public ?int $dimensions = null,
        public ?string $taskType = null,
        public array $options = [],
        public ?string $providerKey = null,
        public ?string $modelId = null,
        public string $module = 'core',
        public string $operation = 'embed',
    ) {}

    /**
     * CHỨC NĂNG: Trả capability bắt buộc cho lệnh tạo vector embedding.
     * INPUT: không. OUTPUT: string (`AiModel::CAP_EMBEDDING`).
     */
    public function requiredCapability(): string
    {
        return AiModel::CAP_EMBEDDING;
    }

    /**
     * CHỨC NĂNG: Serialize gọn để ghi vào `ai_runs.input_json` (không phình log).
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toRunInput(): array
    {
        return [
            'texts_count'  => count($this->texts),
            'dimensions'   => $this->dimensions,
            'task_type'    => $this->taskType,
            'provider_key' => $this->providerKey,
            'model_id'     => $this->modelId,
            'module'       => $this->module,
            'operation'    => $this->operation,
        ];
    }
}
