<?php

namespace Modules\WritingStyle\DTOs;

use Modules\WritingStyle\Enums\SampleSourceType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO chuẩn hóa một bài mẫu đầu vào cho Analyzer & Lưu DB.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : sourceType ('paste'|'url'|'file'), sourceLabel, sourceUrl,
 *           rawContent, wordCount, metrics, sortOrder.
 * - OUTPUT: readonly object chuẩn hóa + fromArray()/toArray().
 * =====================================================================
 */
final readonly class WritingSampleInputDto
{
    /**
     * @param  array<string, mixed>  $metrics
     */
    public function __construct(
        public string $sourceType,
        public ?string $sourceLabel,
        public ?string $sourceUrl,
        public string $rawContent,
        public int $wordCount = 0,
        public array $metrics = [],
        public int $sortOrder = 0,
    ) {}

    /**
     * CHỨC NĂNG: Dựng DTO từ mảng request hoặc meta_json.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, int $defaultOrder = 0): self
    {
        $sourceType = (string) ($data['source_type'] ?? SampleSourceType::Paste->value);
        if (! in_array($sourceType, SampleSourceType::values(), true)) {
            $sourceType = SampleSourceType::Paste->value;
        }

        return new self(
            sourceType:  $sourceType,
            sourceLabel: isset($data['source_label']) && trim((string) $data['source_label']) !== ''
                            ? trim((string) $data['source_label'])
                            : null,
            sourceUrl:   isset($data['source_url']) && trim((string) $data['source_url']) !== ''
                            ? trim((string) $data['source_url'])
                            : null,
            rawContent:  (string) ($data['raw_content'] ?? ''),
            wordCount:   max(0, (int) ($data['word_count'] ?? 0)),
            metrics:     is_array($data['metrics_json'] ?? null)
                            ? $data['metrics_json']
                            : (is_array($data['metrics'] ?? null) ? $data['metrics'] : []),
            sortOrder:   max(0, (int) ($data['sort_order'] ?? $defaultOrder)),
        );
    }

    /**
     * CHỨC NĂNG: Tuần tự hóa DTO thành mảng lưu DB hoặc payload job.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source_type'  => $this->sourceType,
            'source_label' => $this->sourceLabel,
            'source_url'   => $this->sourceUrl,
            'raw_content'  => $this->rawContent,
            'word_count'   => $this->wordCount,
            'metrics_json' => $this->metrics,
            'sort_order'   => $this->sortOrder,
        ];
    }
}
