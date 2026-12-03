<?php

namespace Modules\WritingStyle\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO cổng đọc công khai DNA Văn phong cho Tầng 3 & Agents.
 * =====================================================================
 *
 * Được trả về bởi `WritingProfileSnapshotService::snapshot()` sau khi đã
 * trộn `overrides_json`, bỏ qua trường `unknown`, cách ly `source_specific_items`
 * và biên dịch sẵn `compiled_system_prompt`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : thông số đã chuẩn hóa của WritingProfile.
 * - OUTPUT: readonly DTO dùng trong Tool, Lab & các module Tầng 3.
 * =====================================================================
 */
final readonly class WritingProfileSnapshotDto
{
    /**
     * @param  array<string, mixed>  $dnaJson
     * @param  array<string, mixed>  $metricsJson
     * @param  list<array{role: string, excerpt: string}>  $styleAnchors
     * @param  list<string>  $sourceSpecificItems
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $contentType,
        public string $language,
        public int $dnaSchemaVersion,
        public array $dnaJson,
        public array $metricsJson,
        public string $compiledSystemPrompt,
        public array $styleAnchors,
        public array $sourceSpecificItems,
        public string $status,
    ) {}

    /**
     * CHỨC NĂNG: Tuần tự hóa snapshot thành mảng trả cho Tool / API.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'writing_profile_id'     => $this->id,
            'name'                   => $this->name,
            'content_type'           => $this->contentType,
            'language'               => $this->language,
            'dna_schema_version'     => $this->dnaSchemaVersion,
            'status'                 => $this->status,
            'compiled_system_prompt' => $this->compiledSystemPrompt,
            'style_anchors'          => $this->styleAnchors,
            'source_specific_items'  => $this->sourceSpecificItems,
            'metrics'                => $this->metricsJson,
            'dna'                    => $this->dnaJson,
        ];
    }
}
