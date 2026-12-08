<?php

namespace Modules\WritingStyle\DTOs;

use Modules\WritingStyle\Services\DnaBlueprintService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đóng gói DNA 7 trục + extra_fields theo Blueprint.
 * =====================================================================
 *
 * Thiết kế động theo `DnaBlueprintService`: không viết cứng tên từng trường
 * vào thuộc tính DTO để khi mở rộng `config/dna_blueprint.php`, DTO tự
 * tương thích mà không phải sửa code.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng `dna_json` đã chuẩn hóa qua `DnaBlueprintService::hydrate()`.
 * - OUTPUT: readonly DTO + section()/extra()/toArray().
 * =====================================================================
 */
final readonly class WritingDnaDto
{
    /**
     * @param  array<string, array<string, mixed>>  $sections
     * @param  array<string, mixed>  $extraFields
     */
    public function __construct(
        public int $schemaVersion,
        public array $sections = [],
        public array $extraFields = [],
    ) {}

    /**
     * CHỨC NĂNG: Tạo DTO từ mảng `dna_json` dựa trên định nghĩa Blueprint theo `content_type`.
     *
     * @param  array<string, mixed>  $dna
     */
    public static function fromArray(array $dna, ?DnaBlueprintService $blueprint = null, ?string $contentType = null): self
    {
        $bp = $blueprint ?? app(DnaBlueprintService::class);
        $hydrated = $bp->hydrate($dna, [], $contentType);

        $sections = [];
        foreach (array_keys($bp->sections($contentType)) as $sectionKey) {
            $sections[$sectionKey] = is_array($hydrated[$sectionKey] ?? null)
                ? $hydrated[$sectionKey]
                : [];
        }

        $extraFields = [];
        foreach (array_keys($bp->extraFields($contentType)) as $fieldKey) {
            $extraFields[$fieldKey] = $hydrated[$fieldKey] ?? null;
        }

        return new self(
            schemaVersion: (int) ($hydrated['schema_version'] ?? $bp->schemaVersion($contentType)),
            sections:      $sections,
            extraFields:   $extraFields,
        );
    }

    /**
     * CHỨC NĂNG: Lấy dữ liệu của 1 trục DNA theo khóa (rỗng nếu thiếu).
     *
     * @return array<string, mixed>
     */
    public function section(string $key): array
    {
        return $this->sections[$key] ?? [];
    }

    /**
     * CHỨC NĂNG: Lấy giá trị 1 extra field (null nếu thiếu).
     */
    public function extra(string $key, mixed $default = null): mixed
    {
        return $this->extraFields[$key] ?? $default;
    }

    /**
     * CHỨC NĂNG: Xuất về mảng `dna_json` phẳng lưu DB và trả API.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge(
            ['schema_version' => $this->schemaVersion],
            $this->sections,
            $this->extraFields,
        );
    }
}
