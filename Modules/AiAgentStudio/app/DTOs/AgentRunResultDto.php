<?php

namespace Modules\AiAgentStudio\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO kết quả chuẩn trả về sau khi thực thi một AI Agent.
 * =====================================================================
 *
 * Tổng hợp câu trả lời từ `laravel/ai` (text / structuredData / usage)
 * cùng các mã liên kết nội bộ của hệ thống (`executionId`, `conversationId`,
 * `aiRunId`, `toolTraces`) cho module Tầng 4 và giao diện Playground.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : executionId, agentId, agentCode, conversationId, text, structuredData,
 *           toolTraces, aiRunId, usage.
 * - OUTPUT: readonly DTO + toArray() phục vụ JSON response / TaskCenter meta.
 * =====================================================================
 */
final readonly class AgentRunResultDto
{
    /**
     * @param  array<string, mixed>|null  $structuredData
     * @param  list<array<string, mixed>>  $toolTraces
     * @param  array{input_tokens: int, output_tokens: int, total_tokens: int}  $usage
     */
    public function __construct(
        public string $executionId,
        public int $agentId,
        public string $agentCode,
        public ?string $conversationId,
        public string $text,
        public ?array $structuredData = null,
        public array $toolTraces = [],
        public ?string $aiRunId = null,
        public array $usage = [
            'input_tokens' => 0,
            'output_tokens' => 0,
            'total_tokens' => 0,
        ],
    ) {}

    /**
     * CHỨC NĂNG: Biểu diễn kết quả dạng mảng chuẩn cho API / TaskCenter.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function toArray(): array
    {
        return [
            'execution_id' => $this->executionId,
            'agent_id' => $this->agentId,
            'agent_code' => $this->agentCode,
            'conversation_id' => $this->conversationId,
            'text' => $this->text,
            'structured_data' => $this->structuredData,
            'tool_traces' => $this->toolTraces,
            'ai_run_id' => $this->aiRunId,
            'usage' => $this->usage,
        ];
    }
}
