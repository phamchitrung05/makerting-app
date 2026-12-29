<?php

namespace Modules\CoreAi\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đầu vào tìm kiếm hình ảnh (`searchImages`).
 * =====================================================================
 */
readonly class AiImageSearchRequestDto
{
    /**
     * @param  list<string>  $excludeTerms
     */
    public function __construct(
        public string $query,
        public int $num = 30,
        public string $country = 'vn',
        public string $language = 'vi',
        public ?string $siteFilter = null,
        public array $excludeTerms = [],
        public string $module = 'core_ai',
        public string $operation = 'image_search',
        public ?int $initiatedBy = null,
        public int $page = 1,
    ) {}

    /**
     * CHỨC NĂNG: Ghép chuỗi truy vấn ảnh kèm `site:` và các từ khóa loại trừ `-term`.
     * INPUT: không. OUTPUT: string.
     */
    public function buildEffectiveQuery(): string
    {
        $parts = [trim($this->query)];

        $site = $this->cleanSiteFilter($this->siteFilter);
        if ($site !== null && ! str_contains(mb_strtolower($parts[0]), 'site:')) {
            $parts[] = "site:{$site}";
        }

        foreach ($this->excludeTerms as $term) {
            $cleanTerm = ltrim(trim((string) $term), '-');
            if ($cleanTerm === '') {
                continue;
            }
            $parts[] = str_contains($cleanTerm, ' ') ? "-\"{$cleanTerm}\"" : "-{$cleanTerm}";
        }

        return trim(implode(' ', array_filter($parts, static fn (string $p): bool => $p !== '')));
    }

    /** @return array<string, mixed> */
    public function toRunInput(): array
    {
        return [
            'query'           => $this->query,
            'effective_query' => $this->buildEffectiveQuery(),
            'num'             => $this->num,
            'page'            => max(1, $this->page),
            'country'         => $this->country,
            'language'        => $this->language,
            'site_filter'     => $this->siteFilter,
            'exclude_terms'   => $this->excludeTerms,
        ];
    }

    private function cleanSiteFilter(?string $site): ?string
    {
        if ($site === null) {
            return null;
        }
        $clean = preg_replace('#^https?://#i', '', trim($site)) ?? '';
        $clean = trim($clean, " \t\n\r\0\x0B/");

        return $clean !== '' ? $clean : null;
    }
}
