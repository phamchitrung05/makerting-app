<?php

namespace Modules\AiAgentStudio\DTOs;

use Modules\Core\Contracts\AgentExecutionContextContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO ngữ cảnh thực thi AI Agent (`userId`, kênh, biến).
 * =====================================================================
 *
 * Mang thông tin nghiệp vụ đặc thù của hệ thống (người khởi chạy để
 * kiểm tra quyền Spatie trên từng Tool kể cả trong Queue Job, nhóm kênh
 * hạch toán chi phí, conversation_id nối tiếp và mảng biến động).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : userId, channelGroupId, conversationId, variables.
 * - OUTPUT: readonly DTO implement AgentExecutionContextContract.
 * =====================================================================
 */
final readonly class AgentExecutionContext implements AgentExecutionContextContract
{
    /**
     * @param  array<string, mixed>  $variables
     */
    public function __construct(
        public ?int $userId = null,
        public ?int $channelGroupId = null,
        public ?string $conversationId = null,
        public array $variables = [],
    ) {}

    /** INPUT: không. OUTPUT: ?int. */
    public function userId(): ?int
    {
        return $this->userId;
    }

    /** INPUT: không. OUTPUT: ?int. */
    public function channelGroupId(): ?int
    {
        return $this->channelGroupId;
    }

    /** INPUT: không. OUTPUT: ?string. */
    public function conversationId(): ?string
    {
        return $this->conversationId;
    }

    /**
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function variables(): array
    {
        return $this->variables;
    }

    /** INPUT: string $key, mixed $default. OUTPUT: mixed. */
    public function variable(string $key, mixed $default = null): mixed
    {
        return $this->variables[$key] ?? $default;
    }

    /**
     * CHỨC NĂNG: Chuyển DTO sang mảng thuần để truyền an toàn qua Queue Job.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function toArray(): array
    {
        return [
            'user_id' => $this->userId,
            'channel_group_id' => $this->channelGroupId,
            'conversation_id' => $this->conversationId,
            'variables' => $this->variables,
        ];
    }

    /**
     * CHỨC NĂNG: Dựng lại DTO từ mảng đã tuần tự hóa.
     * INPUT: array<string, mixed> $data. OUTPUT: self.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            userId: isset($data['user_id']) ? (int) $data['user_id'] : null,
            channelGroupId: isset($data['channel_group_id']) ? (int) $data['channel_group_id'] : null,
            conversationId: isset($data['conversation_id']) && $data['conversation_id'] !== ''
                ? (string) $data['conversation_id']
                : null,
            variables: is_array($data['variables'] ?? null) ? $data['variables'] : [],
        );
    }
}
