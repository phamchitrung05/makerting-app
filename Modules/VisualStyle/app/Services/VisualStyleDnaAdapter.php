<?php

namespace Modules\VisualStyle\Services;

use Modules\VisualStyle\Enums\VisualDesignType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chuyển đổi tương thích ngược `5 DNA v1 ↔ 8 DNA v2`
 * (`VisualStyleDnaAdapter`).
 * =====================================================================
 *
 * Bảo đảm tuyệt đối:
 * - Đọc mượt cả dữ liệu `schema_version = 1.0` cũ (giữ nguyên toàn bộ 5 nhóm
 *   gốc, giá trị trống, trường lạ và Tab 6 `subject_rules`) lẫn `2.0`.
 * - Ba nhóm mới (`typography`, `illustration`, `decoration`) mặc định ở trạng
 *   thái `unset` khi nâng từ v1 — KHÔNG bao giờ nhầm Tab 6 thành `typography`.
 * - Đổi preset loại thiết kế CHỈ lọc view hiển thị/prompt (`forDesignType`),
 *   KHÔNG xóa thông số đã lưu trong DB.
 * - Kiểm tra xung đột giữa `decoration.required_motifs` & `excluded_motifs`.
 * =====================================================================
 */
class VisualStyleDnaAdapter
{
    /** @var list<string> */
    public const LEGACY_SECTIONS = [
        'composition',
        'camera',
        'lighting',
        'environment',
        'color_mood',
    ];

    /** @var list<string> */
    public const NEW_V2_SECTIONS = [
        'typography',
        'illustration',
        'decoration',
    ];

    public const STATE_APPLICABLE     = 'applicable';
    public const STATE_UNSET          = 'unset';
    public const STATE_NOT_APPLICABLE = 'not_applicable';

    /** @return list<string> */
    public static function allSections(): array
    {
        return (array) config('visualstyle.dna_sections_v2', array_merge(self::LEGACY_SECTIONS, self::NEW_V2_SECTIONS));
    }

    /**
     * CHỨC NĂNG: Trả cấu hình Preset của 1 loại thiết kế (fallback an toàn về `product_photo`).
     *
     * @return array<string, mixed>
     */
    public static function resolvePreset(?string $designType): array
    {
        $presets = (array) config('visualstyle.dna_v2.design_type_presets', []);
        $key = is_string($designType) && isset($presets[$designType])
            ? $designType
            : VisualDesignType::ProductPhoto->value;

        $preset = (array) ($presets[$key] ?? []);

        return array_merge([
            'key'                 => $key,
            'label'               => $key,
            'is_flat_2d'          => false,
            'prompt_strip_camera' => false,
            'open_sections'       => self::LEGACY_SECTIONS,
            'optional_sections'   => self::NEW_V2_SECTIONS,
            'hidden_fields'       => [],
        ], $preset, ['key' => $key]);
    }

    /**
     * CHỨC NĂNG: Chuyển mọi payload `dna_json` (v1 hoặc v2) về cấu trúc chuẩn 8 DNA
     * mà KHÔNG làm mất bất kỳ trường gốc, giá trị trống hay `subject_rules` nào.
     *
     * @param  array<string, mixed>|null  $rawDna
     * @return array<string, mixed>
     */
    public static function toCanonicalV2(
        ?array $rawDna,
        string $schemaVersion = '1.0',
        ?string $designType = null,
    ): array {
        $dna = is_array($rawDna) ? $rawDna : [];
        $resolvedType = is_string($designType) && in_array($designType, VisualDesignType::values(), true)
            ? $designType
            : VisualDesignType::ProductPhoto->value;

        $rawStates = is_array($dna['section_states'] ?? null) ? $dna['section_states'] : [];
        $sectionStates = [];
        $canonical = [];

        foreach (self::allSections() as $section) {
            $group = is_array($dna[$section] ?? null) ? $dna[$section] : [];
            $canonical[$section] = $group;

            if (isset($rawStates[$section]) && in_array($rawStates[$section], [
                self::STATE_APPLICABLE,
                self::STATE_UNSET,
                self::STATE_NOT_APPLICABLE,
            ], true)) {
                $sectionStates[$section] = $rawStates[$section];
            } else {
                $sectionStates[$section] = self::hasMeaningfulValue($group)
                    ? self::STATE_APPLICABLE
                    : self::STATE_UNSET;
            }
        }

        // Giữ nguyên tuyệt đối Tab 6 `subject_rules` (preserve/forbidden + roles nếu có)
        $rawSubjectRules = is_array($dna['subject_rules'] ?? null) ? $dna['subject_rules'] : [];
        $canonical['subject_rules'] = [
            'preserve'  => array_values(array_filter(is_array($rawSubjectRules['preserve'] ?? null) ? $rawSubjectRules['preserve'] : [], 'is_string')),
            'forbidden' => array_values(array_filter(is_array($rawSubjectRules['forbidden'] ?? null) ? $rawSubjectRules['forbidden'] : [], 'is_string')),
        ];
        if (is_array($rawSubjectRules['roles'] ?? null)) {
            $canonical['subject_rules']['roles'] = $rawSubjectRules['roles'];
        }

        $canonical['schema_version'] = '2.0';
        $canonical['source_schema_version'] = $schemaVersion ?: '1.0';
        $canonical['design_type'] = $resolvedType;
        $canonical['section_states'] = $sectionStates;
        $canonical['style_constraints'] = is_string($dna['style_constraints'] ?? null) ? $dna['style_constraints'] : '';
        $canonical['style_summary'] = is_string($dna['style_summary'] ?? null) ? $dna['style_summary'] : '';
        $canonical['confidence'] = is_numeric($dna['confidence'] ?? null) ? (float) $dna['confidence'] : null;
        $canonical['category_suggestions'] = is_array($dna['category_suggestions'] ?? null) ? array_values($dna['category_suggestions']) : [];
        $canonical['tag_suggestions'] = is_array($dna['tag_suggestions'] ?? null) ? array_values($dna['tag_suggestions']) : [];
        $canonical['taxonomy_suggestion'] = is_array($dna['taxonomy_suggestion'] ?? null) ? array_values($dna['taxonomy_suggestion']) : [];
        $canonical['content_exclusions'] = is_array($dna['content_exclusions'] ?? null) ? $dna['content_exclusions'] : [];

        // Giữ nguyên mọi khóa lạ/chưa biết từ payload v1 cũ
        $knownKeys = array_merge(self::allSections(), [
            'subject_rules',
            'schema_version',
            'source_schema_version',
            'design_type',
            'section_states',
            'style_constraints',
            'style_summary',
            'confidence',
            'category_suggestions',
            'tag_suggestions',
            'taxonomy_suggestion',
            'content_exclusions',
            'extra_fields',
        ]);
        $extra = is_array($dna['extra_fields'] ?? null) ? $dna['extra_fields'] : [];
        foreach ($dna as $k => $v) {
            if (! in_array($k, $knownKeys, true)) {
                $extra[$k] = $v;
            }
        }
        if ($extra !== []) {
            $canonical['extra_fields'] = $extra;
        }

        return $canonical;
    }

    /**
     * CHỨC NĂNG: Trả bản xem DNA đã lọc theo Preset loại thiết kế (vd: Tem nhãn 2D
     * tự bỏ `camera.lens_type`, `camera.photography_style`, `composition.depth_of_field`,
     * `composition.camera_angle` khỏi snapshot gửi Agent — KHÔNG xóa dữ liệu gốc).
     *
     * @param  array<string, mixed>  $canonicalDna
     * @return array<string, mixed>
     */
    public static function forDesignType(array $canonicalDna, ?string $designType): array
    {
        $preset = self::resolvePreset($designType);
        $out = $canonicalDna;
        $out['design_type'] = $preset['key'];

        foreach ((array) ($preset['hidden_fields'] ?? []) as $dotted) {
            if (! is_string($dotted) || ! str_contains($dotted, '.')) {
                continue;
            }
            [$section, $field] = explode('.', $dotted, 2);
            if (is_array($out[$section] ?? null)) {
                unset($out[$section][$field]);
            }
        }

        if (! empty($preset['prompt_strip_camera']) && is_array($out['camera'] ?? null)) {
            unset($out['camera']['lens_type'], $out['camera']['photography_style'], $out['camera']['perspective']);
        }

        if (
            ! empty($preset['is_flat_2d'])
            && ($out['lighting']['lighting_mode'] ?? null) === 'flat'
            && is_array($out['lighting'] ?? null)
        ) {
            unset($out['lighting']['key_light'], $out['lighting']['direction'], $out['lighting']['specular']);
        }

        return $out;
    }

    /**
     * CHỨC NĂNG: Trích bản tương thích ngược 5 nhóm DNA gốc + `subject_rules`.
     *
     * @param  array<string, mixed>  $dna
     * @return array<string, mixed>
     */
    public static function toLegacyV1Compatible(array $dna): array
    {
        $legacy = [];
        foreach (self::LEGACY_SECTIONS as $section) {
            $legacy[$section] = is_array($dna[$section] ?? null) ? $dna[$section] : [];
        }

        $sr = is_array($dna['subject_rules'] ?? null) ? $dna['subject_rules'] : [];
        $legacy['subject_rules'] = [
            'preserve'  => array_values(array_filter(is_array($sr['preserve'] ?? null) ? $sr['preserve'] : [], 'is_string')),
            'forbidden' => array_values(array_filter(is_array($sr['forbidden'] ?? null) ? $sr['forbidden'] : [], 'is_string')),
        ];
        $legacy['style_constraints'] = is_string($dna['style_constraints'] ?? null) ? $dna['style_constraints'] : '';
        $legacy['style_summary'] = is_string($dna['style_summary'] ?? null) ? $dna['style_summary'] : '';
        $legacy['confidence'] = is_numeric($dna['confidence'] ?? null) ? (float) $dna['confidence'] : null;
        $legacy['taxonomy_suggestion'] = is_array($dna['taxonomy_suggestion'] ?? null) ? array_values($dna['taxonomy_suggestion']) : [];

        return $legacy;
    }

    /**
     * CHỨC NĂNG: Dò xung đột giữa họa tiết bắt buộc và họa tiết bị loại trừ.
     *
     * @param  array<string, mixed>  $decoration
     * @return list<string>
     */
    public static function detectDecorationConflicts(array $decoration): array
    {
        $required = array_map(
            static fn ($v): string => mb_strtolower(trim((string) $v), 'UTF-8'),
            is_array($decoration['required_motifs'] ?? null) ? $decoration['required_motifs'] : [],
        );
        $excluded = array_map(
            static fn ($v): string => mb_strtolower(trim((string) $v), 'UTF-8'),
            is_array($decoration['excluded_motifs'] ?? null) ? $decoration['excluded_motifs'] : [],
        );

        $conflicts = array_values(array_unique(array_filter(array_intersect($required, $excluded))));

        return $conflicts;
    }

    private static function hasMeaningfulValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return false;
        }
        if (is_bool($value)) {
            return true;
        }
        if (is_numeric($value)) {
            return true;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::hasMeaningfulValue($item)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }
}
