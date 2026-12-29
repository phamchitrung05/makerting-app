<?php

namespace Modules\CoreAi\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đầu vào tìm kiếm trang web (`searchWeb`).
 * =====================================================================
 */
readonly class AiWebSearchRequestDto
{
    public function __construct(
        public string $query,
        public int $num = 10,
        public string $country = 'vn',
        public string $language = 'vi',
        public ?string $siteFilter = null,
        public string $module = 'core_ai',
        public string $operation = 'web_search',
        public ?int $initiatedBy = null,
    ) {}

    /**
     * CHỨC NĂNG: Ghép chuỗi truy vấn thực tế kèm toán tử `site:` nếu có.
     * INPUT: không. OUTPUT: string.
     */
    public function buildEffectiveQuery(): string
    {
        $base = trim($this->query);
        $site = $this->cleanSiteFilter($this->siteFilter);
        if ($site !== null && ! str_contains(mb_strtolower($base), 'site:')) {
            return trim("{$base} site:{$site}");
        }

        return $base;
    }

    /** @return array<string, mixed> */
    public function toRunInput(): array
    {
        return [
            'query'           => $this->query,
            'effective_query' => $this->buildEffectiveQuery(),
            'num'             => $this->num,
            'country'         => $this->country,
            'language'        => $this->language,
            'site_filter'     => $this->siteFilter,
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
