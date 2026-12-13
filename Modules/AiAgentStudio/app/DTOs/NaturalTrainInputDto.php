<?php

namespace Modules\AiAgentStudio\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO đầu vào bất biến cho luồng Train AI bằng ngôn ngữ
 * tự nhiên trong `Modules/AiAgentStudio/app/Ai/Train` (`NaturalTrainInputDto`).
 * =====================================================================
 *
 * Đóng gói đầy đủ nội dung tin nhắn, Agent mục tiêu (theo `@tag`),
 * bản nháp đang chờ duyệt, transcript ngữ cảnh và biến ngữ cảnh runtime
 * để mọi module (OmniInbox, Studio Lab, SEO...) gọi dùng chung không phụ thuộc model chéo.
 * =====================================================================
 */
final readonly class NaturalTrainInputDto
{
    /**
     * @param  list<array{role: string, text: string}>  $transcript
     * @param  array<string, mixed>  $contextVariables
     */
    public function __construct(
        public string $message,
        public string $targetAgentCode,
        public string $defaultDomain,
        public array $transcript = [],
        public ?int $pendingDraftItemId = null,
        public string $sourceModule = 'ai_agent_studio',
        public ?string $sourceRefType = null,
        public ?int $sourceRefId = null,
        public ?int $channelScopeId = null,
        public ?int $userId = null,
        public ?int $channelGroupId = null,
        public ?string $aiPersonaName = null,
        public ?string $channelLabel = null,
        public array $contextVariables = [],
        public ?string $providerKey = null,
        public ?string $modelId = null,
        public ?int $timeoutSeconds = null,
    ) {}
}
