<?php

namespace Modules\CoreAi\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đầu vào tìm kiếm ảnh tương tự bằng thị
 * giác (Serper Google Lens `/lens`).
 * =====================================================================
 */
readonly class AiVisualLensRequestDto
{
    public function __construct(
        public string $imageUrl,
        public int $num = 30,
        public string $country = 'vn',
        public string $language = 'vi',
        public ?string $queryHint = null,
        public string $module = 'core_ai',
        public string $operation = 'visual_lens',
        public ?int $initiatedBy = null,
        public bool $useQueryFilter = false,
    ) {}

    /** @return array<string, mixed> */
    public function toRunInput(): array
    {
        return [
            'image_url'        => $this->imageUrl,
            'query_hint'       => $this->queryHint,
            'use_query_filter' => $this->useQueryFilter,
            'num'              => $this->num,
            'country'          => $this->country,
            'language'         => $this->language,
        ];
    }
}
