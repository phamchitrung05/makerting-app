<?php

namespace Modules\CoreAi\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến biểu diễn 1 kết quả tìm kiếm trang web.
 * =====================================================================
 */
readonly class AiWebSearchItemDto
{
    public function __construct(
        public string $title,
        public string $link,
        public string $snippet = '',
        public string $domain = '',
        public int $position = 1,
        public ?string $date = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'title'    => $this->title,
            'link'     => $this->link,
            'snippet'  => $this->snippet,
            'domain'   => $this->domain,
            'position' => $this->position,
            'date'     => $this->date,
        ];
    }
}
