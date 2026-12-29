<?php

namespace Modules\CoreAi\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến kết quả trả về từ `searchImages()` và
 * `searchVisualLens()`.
 * =====================================================================
 */
readonly class AiImageSearchResponseDto
{
    /**
     * @param  list<AiImageSearchItemDto>  $items
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $query,
        public string $effectiveQuery,
        public array $items = [],
        public string $providerKey = 'serper',
        public int $latencyMs = 0,
        public int $creditsUsed = 1,
        public ?string $aiRunId = null,
        public array $raw = [],
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'query'           => $this->query,
            'effective_query' => $this->effectiveQuery,
            'count'           => count($this->items),
            'items'           => array_map(static fn (AiImageSearchItemDto $item): array => $item->toArray(), $this->items),
            'provider_key'    => $this->providerKey,
            'latency_ms'      => $this->latencyMs,
            'credits_used'    => $this->creditsUsed,
            'ai_run_id'       => $this->aiRunId,
        ];
    }

    /** @return array<string, mixed> */
    public function toRunOutput(): array
    {
        return [
            'count'        => count($this->items),
            'credits_used' => $this->creditsUsed,
            'items'        => array_slice(
                array_map(static fn (AiImageSearchItemDto $item): array => $item->toArray(), $this->items),
                0,
                20,
            ),
        ];
    }
}
