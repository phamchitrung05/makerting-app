<?php

namespace Modules\AiAgentStudio\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO đầu vào yêu cầu chạy một Agent qua AgentStudioRunner.
 * =====================================================================
 *
 * Chuẩn hóa phiếu gọi từ các module Tầng 4 (`WritingStyle`, `Blog`...),
 * Controller Playground và `RunStudioAgentJob` mà không phụ thuộc vào
 * thứ tự tham số rời rạc.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : agentCodeOrId, prompt, attachments, context, override provider/model/timeout.
 * - OUTPUT: readonly DTO + serialize toArray()/fromArray().
 * =====================================================================
 */
final readonly class AgentRunInputDto
{
    public AgentExecutionContext $context;

    /**
     * @param  array<int, mixed>  $attachments
     */
    public function __construct(
        public int|string $agentCodeOrId,
        public string $prompt,
        public array $attachments = [],
        ?AgentExecutionContext $context = null,
        public ?string $overrideProviderKey = null,
        public ?string $overrideModelId = null,
        public ?int $timeout = null,
        public ?string $operation = null,
        public ?array $overrideOutputSchema = null,
    ) {
        $this->context = $context ?? new AgentExecutionContext();
    }

    /**
     * CHỨC NĂNG: Tuần tự hóa đầu vào để truyền qua Queue Job.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function toArray(): array
    {
        return [
            'agent_code_or_id' => $this->agentCodeOrId,
            'prompt' => $this->prompt,
            'attachments' => $this->attachments,
            'context' => $this->context->toArray(),
            'override_provider_key' => $this->overrideProviderKey,
            'override_model_id' => $this->overrideModelId,
            'timeout' => $this->timeout,
            'operation' => $this->operation,
            'override_output_schema' => $this->overrideOutputSchema,
        ];
    }

    /**
     * CHỨC NĂNG: Khôi phục DTO từ payload Queue Job.
     * INPUT: array<string, mixed> $data. OUTPUT: self.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            agentCodeOrId: $data['agent_code_or_id'],
            prompt: (string) ($data['prompt'] ?? ''),
            attachments: is_array($data['attachments'] ?? null) ? $data['attachments'] : [],
            context: AgentExecutionContext::fromArray(is_array($data['context'] ?? null) ? $data['context'] : []),
            overrideProviderKey: isset($data['override_provider_key']) ? (string) $data['override_provider_key'] : null,
            overrideModelId: isset($data['override_model_id']) ? (string) $data['override_model_id'] : null,
            timeout: isset($data['timeout']) ? (int) $data['timeout'] : null,
            operation: isset($data['operation']) ? (string) $data['operation'] : null,
            overrideOutputSchema: is_array($data['override_output_schema'] ?? null) ? $data['override_output_schema'] : null,
        );
    }
}
