<?php

namespace Modules\VisualStyle\Services\Exploration;

use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Định dạng DNA thành bố cục, vai trò màu và chất liệu sạch.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ lọc nội dung mẫu.
 * - buildLayoutMapBlock(): dịch C01–C17, sắp thứ tự bố cục trong tối đa 1000 ký tự.
 * - buildColorRolesBlock(): ghép vai trò, mã màu và tỷ lệ.
 * - buildArtStyleLines(): định dạng các nhóm DNA còn lại.
 * - flattenAssociativePairs(): làm phẳng giá trị DNA.
 * - sanitizeDnaText(): chuẩn hóa và lọc thông tin khách cũ.
 * - truncateText(): giới hạn chuỗi UTF-8.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: DNA và danh sách loại trừ. OUTPUT: chuỗi/mảng sạch; không DB/HTTP.
 * =====================================================================
 */
class VisualPromptSectionFormatter
{
    private const MAX_SECTION_LENGTH = 650;

    private const MAX_LAYOUT_SECTION_LENGTH = 1000;

    /** CHỨC NĂNG: Nhận bộ lọc. INPUT: scrubber. OUTPUT: helper thuần tính toán. */
    public function __construct(private readonly VisualContentScrubber $scrubber) {}

    /**
     * CHỨC NĂNG: Dịch C01–C17 sang chỉ dẫn không gian; đọc file dự phòng khi chưa có config Laravel.
     * INPUT: composition, từ loại trừ. OUTPUT: khối LAYOUT MAP tối đa 1000 ký tự hoặc null.
     */
    public function buildLayoutMapBlock(mixed $composition, array $exclusionTerms): ?string
    {
        if (! is_array($composition)) {
            $pairs = $this->flattenAssociativePairs($composition, '', $exclusionTerms);
        } else {
            $patterns = app()->bound('config') ? config('visualstyle.composition_patterns') : null;
            if (! is_array($patterns)) {
                $patterns = require __DIR__.'/../../../config/composition_patterns.php';
            }
            $keys = ['layout_mode', 'primary_pattern', 'secondary_pattern', 'focal_role', 'hierarchy', 'text_density', 'image_text_relation',
                'alignment', 'symmetry', 'negative_space', 'title_position', 'subject_position', 'info_position', 'zone_plan'];
            $ordered = array_replace(array_fill_keys($keys, null), $composition);
            $pairs = [];
            foreach ($ordered as $key => $value) {
                if (in_array($key, ['primary_pattern', 'secondary_pattern'], true) && is_string($value)) {
                    $directive = $patterns[$value]['prompt_directive'] ?? null;
                    if (is_string($directive) && trim($directive) !== '') {
                        $value .= ' (' . $directive . ')';
                    }
                }
                if ($key === 'hierarchy' && is_array($value)) {
                    $items = [];
                    foreach ($value as $item) {
                        if (is_scalar($item) && ! is_bool($item)) {
                            $clean = $this->sanitizeDnaText((string) $item, $exclusionTerms);
                            if ($clean !== '') {
                                $items[] = $clean;
                            }
                        }
                    }
                    $value = implode(' > ', $items);
                }
                array_push($pairs, ...$this->flattenAssociativePairs([$key => $value], '', $exclusionTerms));
            }
        }

        return $pairs === [] ? null : $this->truncateText('LAYOUT MAP: ' . implode('; ', $pairs), self::MAX_LAYOUT_SECTION_LENGTH);
    }

    /**
     * CHỨC NĂNG: Nêu rõ màu theo vai trò, giữ palette cũ khi thiếu vai trò.
     * INPUT: colorMood, từ loại trừ. OUTPUT: khối COLOR ROLES hoặc null.
     */
    public function buildColorRolesBlock(mixed $colorMood, array $exclusionTerms): ?string
    {
        if (! is_array($colorMood)) {
            $pairs = $this->flattenAssociativePairs($colorMood, '', $exclusionTerms);
        } else {
            $pairs = [];
            $seenHex = [];
            foreach (is_array($colorMood['color_roles'] ?? null) ? $colorMood['color_roles'] : [] as $entry) {
                if (! is_array($entry) || ! is_string($entry['role'] ?? null) || ! is_string($entry['hex'] ?? null)) {
                    continue;
                }
                $role = $this->sanitizeDnaText($entry['role'], $exclusionTerms);
                $hex = $this->sanitizeDnaText($entry['hex'], $exclusionTerms);
                if ($role === '' || $hex === '') {
                    continue;
                }
                $rawRatio = $entry['ratio'] ?? null;
                $hasPercentSign = is_string($rawRatio) && str_contains($rawRatio, '%');
                $ratio = is_string($rawRatio) ? rtrim(trim($rawRatio), '%') : $rawRatio;
                $percent = '';
                if (is_numeric($ratio) && (float) $ratio > 0) {
                    $value = (float) $ratio;
                    $scaled = (! $hasPercentSign && $value <= 1.0) ? round($value * 100, 1) : round($value, 1);
                    $percent = ' (' . (string) (0 + $scaled) . '%)';
                }
                $pairs[] = "$role: $hex$percent";
                $seenHex[strtoupper($hex)] = true;
            }
            if ($pairs === []) {
                $palette = $this->flattenAssociativePairs($colorMood['palette_hex'] ?? [], 'palette', $exclusionTerms);
                array_push($pairs, ...$palette);
            }
            $background = $colorMood['background_color'] ?? null;
            if (is_string($background)) {
                $background = $this->sanitizeDnaText($background, $exclusionTerms);
                if ($background !== '' && ! isset($seenHex[strtoupper($background)])) {
                    $pairs[] = 'background: ' . $background;
                }
            }
            unset($colorMood['color_roles'], $colorMood['palette_hex'], $colorMood['background_color']);
            preg_match_all('/#[0-9a-f]{3}(?:[0-9a-f]{3})?\b/i', implode('; ', $pairs), $colors);
            $remainingTerms = array_merge($exclusionTerms, $colors[0]);
            array_push($pairs, ...$this->flattenAssociativePairs($colorMood, '', $remainingTerms));
        }

        return $pairs === [] ? null : $this->truncateText('COLOR ROLES: ' . implode('; ', array_unique($pairs)), self::MAX_SECTION_LENGTH);
    }

    /**
     * CHỨC NĂNG: Định dạng các nhóm DNA ngoài bố cục và màu, giới hạn từng nhóm.
     * INPUT: DNA, từ loại trừ, độ dài nhóm. OUTPUT: danh sách dòng chất liệu sạch.
     */
    public function buildArtStyleLines(mixed $dna, array $exclusionTerms, int $maxSectionLength): array
    {
        $lines = [];
        foreach (is_array($dna) ? $dna : [] as $key => $value) {
            if (! is_string($key) || in_array($key, ['composition', 'color_mood'], true)) {
                continue;
            }
            $pairs = $this->flattenAssociativePairs([$key => $value], '', $exclusionTerms);
            if ($pairs !== []) {
                $lines[] = $this->truncateText(implode('; ', $pairs), $maxSectionLength);
            }
        }

        return $lines;
    }

    /**
     * CHỨC NĂNG: Làm phẳng DNA đệ quy, bỏ giá trị rỗng và thông tin nội bộ.
     * INPUT: dữ liệu, tiền tố, từ loại trừ. OUTPUT: danh sách key: value đã scrub.
     */
    public function flattenAssociativePairs(mixed $data, string $prefix, array $exclusionTerms): array
    {
        if ($data === null || $data === false || $data === '' || $data === []) {
            return [];
        }
        if ($data === true) {
            return $prefix !== '' ? [$prefix . ': yes'] : [];
        }
        if (is_scalar($data)) {
            $clean = $this->sanitizeDnaText((string) $data, $exclusionTerms);

            return $clean === '' ? [] : [$prefix !== '' ? "$prefix: $clean" : $clean];
        }
        if (! is_array($data)) {
            return [];
        }
        if (array_is_list($data)) {
            $scalars = [];
            $nested = [];
            foreach ($data as $item) {
                if (is_array($item)) {
                    array_push($nested, ...$this->flattenAssociativePairs($item, $prefix, $exclusionTerms));
                } elseif (is_scalar($item) && ! is_bool($item)) {
                    $clean = $this->sanitizeDnaText((string) $item, $exclusionTerms);
                    if ($clean !== '') {
                        $scalars[] = $clean;
                    }
                }
            }
            $joined = implode(', ', array_unique($scalars));
            $out = $joined === '' ? [] : [$prefix !== '' ? "$prefix: $joined" : $joined];

            return array_merge($out, $nested);
        }

        $pairs = [];
        foreach ($data as $key => $value) {
            if (in_array($key, ['do_not_copy_from_samples', 'base_style', 'warnings', 'last_edit_note'], true)) {
                continue;
            }
            $label = is_string($key) ? $this->sanitizeDnaText($key, $exclusionTerms) : '';
            $nextPrefix = trim($prefix . ' ' . $label);
            array_push($pairs, ...$this->flattenAssociativePairs($value, $nextPrefix, $exclusionTerms));
        }

        return $pairs;
    }

    /** CHỨC NĂNG: Lọc tên/URL/SĐT mẫu. INPUT: chuỗi, từ loại trừ. OUTPUT: chữ sạch. */
    public function sanitizeDnaText(string $text, array $exclusionTerms): string
    {
        $normalized = trim(str_replace('_', ' ', $text));

        return $normalized !== '' ? $this->scrubber->scrub($normalized, $exclusionTerms) : '';
    }

    /** CHỨC NĂNG: Cắt UTF-8. INPUT: chuỗi, giới hạn ký tự. OUTPUT: chuỗi không vượt giới hạn. */
    public function truncateText(string $text, int $maxLength): string
    {
        if ($maxLength <= 0) {
            return '';
        }
        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return $text;
        }

        return $maxLength <= 3 ? mb_substr($text, 0, $maxLength, 'UTF-8')
            : rtrim(mb_substr($text, 0, $maxLength - 3, 'UTF-8')) . '...';
    }
}
