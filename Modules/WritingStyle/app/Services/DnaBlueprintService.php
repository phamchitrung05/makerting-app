<?php

namespace Modules\WritingStyle\Services;

use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Services\Dna\DnaSchemaBuilder;
use Modules\WritingStyle\Services\Dna\DnaValidatorHydrator;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade đọc, cache & điều phối Blueprint DNA
 * (`Modules/WritingStyle/config/dna_blueprint.php` + overlay `config/dna/*.php`).
 * =====================================================================
 * Giữ nguyên toàn bộ hằng số trạng thái/phạm vi và public API cho toàn
 * module WritingStyle; ủy quyền sinh JSON Schema + Field Guide sang
 * `DnaSchemaBuilder` và ủy quyền emptyDna/hydrate/validate sang
 * `DnaValidatorHydrator`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - blueprint() / schemaVersion() / blueprintHash() : Nạp & cache blueprint theo content_type.
 * - sections() / extraFields() / forUi() / forAllContentTypes() : Xuất cấu trúc đang bật.
 * - buildSchema() / buildFieldGuide() : Ủy quyền sang DnaSchemaBuilder.
 * - emptyDna() / hydrate() / validate() / unwrapValue() / fieldState() : Ủy quyền sang DnaValidatorHydrator.
 * =====================================================================
 */
class DnaBlueprintService
{
    public const STATE_OBSERVED = 'observed';
    public const STATE_INFERRED = 'inferred';
    public const STATE_UNKNOWN = 'unknown';

    public const SCOPE_SINGLE = 'single_sample';
    public const SCOPE_CROSS = 'cross_sample';

    /** @var array<string, array<string, mixed>> */
    private array $cachedBlueprints = [];

    private readonly DnaSchemaBuilder $schemaBuilder;
    private readonly DnaValidatorHydrator $validatorHydrator;

    public function __construct(
        ?DnaSchemaBuilder $schemaBuilder = null,
        ?DnaValidatorHydrator $validatorHydrator = null,
    ) {
        $this->schemaBuilder = $schemaBuilder ?? new DnaSchemaBuilder();
        $this->validatorHydrator = $validatorHydrator ?? new DnaValidatorHydrator();
    }

    /**
     * CHỨC NĂNG: Nạp cấu hình blueprint chuẩn (base + overlay theo `content_type` nếu có).
     * INPUT: ?string $contentType. OUTPUT: array<string, mixed>. SIDE EFFECT: cache in-memory.
     */
    public function blueprint(?string $contentType = null): array
    {
        $normalizedType = $this->normalizeContentType($contentType);
        $cacheKey = $normalizedType !== '' ? $normalizedType : '__base__';

        if (isset($this->cachedBlueprints[$cacheKey])) {
            return $this->cachedBlueprints[$cacheKey];
        }

        $base = config('writingstyle.dna_blueprint');
        if (! is_array($base) || empty($base['sections'])) {
            $path = __DIR__ . '/../../config/dna_blueprint.php';
            $base = is_file($path) ? require $path : [];
        }
        $base = is_array($base) ? $base : [];

        if ($normalizedType !== '') {
            $overlayPath = __DIR__ . "/../../config/dna/{$normalizedType}.php";
            if (is_file($overlayPath)) {
                $overlay = require $overlayPath;
                if (is_array($overlay)) {
                    $base = $this->mergeContentTypeOverlay($base, $overlay);
                }
            }
        }

        return $this->cachedBlueprints[$cacheKey] = $base;
    }

    /**
     * CHỨC NĂNG: Phiên bản schema DNA hiện hành trong blueprint.
     * INPUT: ?string $contentType. OUTPUT: int.
     */
    public function schemaVersion(?string $contentType = null): int
    {
        return max(1, (int) ($this->blueprint($contentType)['schema_version'] ?? 1));
    }

    /**
     * CHỨC NĂNG: Mã băm ngắn định danh phiên bản cấu trúc blueprint theo loại nội dung.
     * INPUT: ?string $contentType. OUTPUT: string (12 ký tự hex).
     */
    public function blueprintHash(?string $contentType = null): string
    {
        return substr(sha1((string) json_encode($this->enabledSpec($contentType))), 0, 12);
    }

    /**
     * CHỨC NĂNG: Danh sách các trục DNA kèm toàn bộ field đang bật (`enabled = true`).
     * INPUT: ?string $contentType. OUTPUT: array<string, array<string, mixed>>.
     */
    public function sections(?string $contentType = null): array
    {
        $raw = (array) ($this->blueprint($contentType)['sections'] ?? []);
        $result = [];

        foreach ($raw as $sectionKey => $section) {
            if (! is_array($section)) {
                continue;
            }
            $fields = $this->filterEnabledFields((array) ($section['fields'] ?? []));
            if ($fields === []) {
                continue;
            }
            $section['fields'] = $fields;
            $result[(string) $sectionKey] = $section;
        }

        return $result;
    }

    /**
     * CHỨC NĂNG: Danh sách extra fields đang bật (`enabled = true`).
     * INPUT: ?string $contentType. OUTPUT: array<string, array<string, mixed>>.
     */
    public function extraFields(?string $contentType = null): array
    {
        return $this->filterEnabledFields((array) ($this->blueprint($contentType)['extra_fields'] ?? []));
    }

    /**
     * CHỨC NĂNG: Xuất metadata blueprint gọn cho UI & endpoint `/options`.
     * INPUT: ?string $contentType. OUTPUT: array<string, mixed>.
     */
    public function forUi(?string $contentType = null): array
    {
        $bp = $this->blueprint($contentType);

        return [
            'content_type'   => $this->normalizeContentType($contentType) ?: null,
            'schema_version' => $this->schemaVersion($contentType),
            'blueprint_hash' => $this->blueprintHash($contentType),
            'states'         => (array) ($bp['states'] ?? []),
            'scopes'         => (array) ($bp['scopes'] ?? []),
            'sections'       => $this->sections($contentType),
            'extra_fields'   => $this->extraFields($contentType),
        ];
    }

    /**
     * CHỨC NĂNG: Xuất toàn bộ metadata blueprint UI theo từng loại nội dung chuẩn.
     * INPUT: không. OUTPUT: array<string, array<string, mixed>>.
     */
    public function forAllContentTypes(): array
    {
        $map = [];
        foreach (WritingContentType::values() as $contentType) {
            $map[$contentType] = $this->forUi($contentType);
        }

        return $map;
    }

    /**
     * CHỨC NĂNG: Sinh JSON Schema strict tự động từ blueprint (+ `content_type`).
     * INPUT: ?string $contentType. OUTPUT: array<string, mixed>.
     */
    public function buildSchema(?string $contentType = null): array
    {
        return $this->schemaBuilder->buildSchema(
            $this->sections($contentType),
            $this->extraFields($contentType),
        );
    }

    /**
     * CHỨC NĂNG: Sinh block chỉ dẫn `<dna_field_guide>` để nhúng trực tiếp vào prompt Agent.
     * INPUT: ?string $contentType. OUTPUT: string.
     */
    public function buildFieldGuide(?string $contentType = null): string
    {
        return $this->schemaBuilder->buildFieldGuide(
            $this->schemaVersion($contentType),
            $this->sections($contentType),
            $this->extraFields($contentType),
        );
    }

    /**
     * CHỨC NĂNG: Sinh khung DNA rỗng chuẩn theo blueprint hiện hành.
     * INPUT: ?string $contentType. OUTPUT: array<string, mixed>.
     */
    public function emptyDna(?string $contentType = null): array
    {
        return $this->validatorHydrator->emptyDna(
            $this->schemaVersion($contentType),
            $this->sections($contentType),
            $this->extraFields($contentType),
        );
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa & hydrate dữ liệu DNA kết hợp `overrides_json` thủ công.
     * INPUT: array $dna, array $overrides, ?string $contentType. OUTPUT: array<string, mixed>.
     */
    public function hydrate(array $dna, array $overrides = [], ?string $contentType = null): array
    {
        return $this->validatorHydrator->hydrate(
            $dna,
            $overrides,
            $this->schemaVersion($contentType),
            $this->sections($contentType),
            $this->extraFields($contentType),
        );
    }

    /**
     * CHỨC NĂNG: Kiểm tra DNA đầu vào so với định nghĩa blueprint (+ `content_type`).
     * INPUT: array<string, mixed> $dna, ?string $contentType. OUTPUT: list<string>.
     */
    public function validate(array $dna, ?string $contentType = null): array
    {
        return $this->validatorHydrator->validate(
            $dna,
            $this->sections($contentType),
            $this->extraFields($contentType),
        );
    }

    /**
     * CHỨC NĂNG: Trích giá trị hiển thị thuần từ 1 field (bóc vỏ supports_state).
     * INPUT: mixed $rawValue, array<string, mixed> $spec. OUTPUT: mixed.
     */
    public function unwrapValue(mixed $rawValue, array $spec): mixed
    {
        return $this->validatorHydrator->unwrapValue($rawValue, $spec);
    }

    /**
     * CHỨC NĂNG: Lấy trạng thái `observed | inferred | unknown` của 1 field.
     * INPUT: mixed $rawValue, array<string, mixed> $spec. OUTPUT: string.
     */
    public function fieldState(mixed $rawValue, array $spec): string
    {
        return $this->validatorHydrator->fieldState($rawValue, $spec);
    }

    /**
     * CHỨC NĂNG: Lọc danh sách field chỉ giữ các trường có `enabled = true`.
     * INPUT: array<string, mixed> $fields. OUTPUT: array<string, array<string, mixed>>.
     */
    private function filterEnabledFields(array $fields): array
    {
        $enabled = [];
        foreach ($fields as $key => $spec) {
            if (! is_string($key) || ! is_array($spec) || ($spec['enabled'] ?? true) !== true) {
                continue;
            }
            $enabled[$key] = $spec;
        }

        return $enabled;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa slug loại nội dung an toàn khi đọc file config overlay.
     * INPUT: ?string $contentType. OUTPUT: string.
     */
    private function normalizeContentType(?string $contentType): string
    {
        $clean = strtolower(trim((string) $contentType));

        return ($clean !== '' && preg_match('/^[a-z0-9_]+$/', $clean)) ? $clean : '';
    }

    /**
     * CHỨC NĂNG: Gộp cấu hình overlay theo `content_type` lên blueprint nền (remove/merge/reorder).
     * INPUT: array<string, mixed> $base, array<string, mixed> $overlay.
     * OUTPUT: array<string, mixed>.
     */
    private function mergeContentTypeOverlay(array $base, array $overlay): array
    {
        $sections = is_array($base['sections'] ?? null) ? $base['sections'] : [];

        foreach ((array) ($overlay['remove_sections'] ?? []) as $removeKey) {
            unset($sections[(string) $removeKey]);
        }

        foreach ((array) ($overlay['sections'] ?? []) as $sectionKey => $sectionOverlay) {
            if (! is_array($sectionOverlay)) {
                continue;
            }

            $baseSection = is_array($sections[$sectionKey] ?? null) ? $sections[$sectionKey] : [];
            $mergedFields = is_array($baseSection['fields'] ?? null) ? $baseSection['fields'] : [];

            foreach ((array) ($sectionOverlay['fields'] ?? []) as $fieldKey => $fieldOverlay) {
                if ($fieldOverlay === false) {
                    unset($mergedFields[$fieldKey]);

                    continue;
                }
                if (! is_array($fieldOverlay)) {
                    continue;
                }

                $baseField = is_array($mergedFields[$fieldKey] ?? null) ? $mergedFields[$fieldKey] : [];
                $mergedField = array_replace($baseField, $fieldOverlay);
                if (is_array($baseField['ui'] ?? null) && is_array($fieldOverlay['ui'] ?? null)) {
                    $mergedField['ui'] = array_replace($baseField['ui'], $fieldOverlay['ui']);
                }
                $mergedFields[$fieldKey] = $mergedField;
            }

            $mergedSection = array_replace($baseSection, $sectionOverlay);
            $mergedSection['fields'] = $mergedFields;
            $sections[(string) $sectionKey] = $mergedSection;
        }

        $sectionOrder = (array) ($overlay['section_order'] ?? []);
        if ($sectionOrder !== []) {
            $ordered = [];
            foreach ($sectionOrder as $orderedKey) {
                $k = (string) $orderedKey;
                if (array_key_exists($k, $sections)) {
                    $ordered[$k] = $sections[$k];
                }
            }
            foreach ($sections as $k => $sec) {
                if (! array_key_exists($k, $ordered)) {
                    $ordered[$k] = $sec;
                }
            }
            $sections = $ordered;
        }

        $extraFields = is_array($base['extra_fields'] ?? null) ? $base['extra_fields'] : [];
        foreach ((array) ($overlay['extra_fields'] ?? []) as $extraKey => $extraOverlay) {
            if (! is_array($extraOverlay)) {
                continue;
            }
            $baseExtra = is_array($extraFields[$extraKey] ?? null) ? $extraFields[$extraKey] : [];
            $mergedExtra = array_replace($baseExtra, $extraOverlay);
            if (is_array($baseExtra['ui'] ?? null) && is_array($extraOverlay['ui'] ?? null)) {
                $mergedExtra['ui'] = array_replace($baseExtra['ui'], $extraOverlay['ui']);
            }
            $extraFields[(string) $extraKey] = $mergedExtra;
        }

        $base['sections'] = $sections;
        $base['extra_fields'] = $extraFields;

        return $base;
    }

    /**
     * CHỨC NĂNG: Gom đặc tả các field đang bật để tính mã băm blueprintHash().
     * INPUT: ?string $contentType. OUTPUT: array<string, mixed>.
     */
    private function enabledSpec(?string $contentType = null): array
    {
        return [
            'schema_version' => $this->schemaVersion($contentType),
            'sections'       => $this->sections($contentType),
            'extra_fields'   => $this->extraFields($contentType),
        ];
    }
}
