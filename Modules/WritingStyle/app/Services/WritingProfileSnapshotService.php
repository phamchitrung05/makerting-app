<?php

namespace Modules\WritingStyle\Services;

use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Models\WritingProfile;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Biên dịch & xuất Snapshot DNA Văn phong cho Agents/Tầng 3.
 * =====================================================================
 *
 * Đọc `dna_blueprint.php` qua `DnaBlueprintService` để:
 * - Gộp `dna_json` + `overrides_json` (ưu tiên tinh chỉnh của Admin).
 * - Chỉ đưa các trường có `state !== 'unknown'` và `compile_mode !== 'ignore'`
 *   vào `compiled_system_prompt` (tránh ép AI theo yếu tố không quan sát thấy).
 * - Tách riêng khối `[ĐOẠN TRÍCH NEO GIỌNG]` (`compile_mode = 'anchor'`) và
 *   `[RANH GIỚI CHỐNG RÒ RỈ]` (`compile_mode = 'exclude_guard'`).
 * - Xuất `WritingProfileSnapshotDto` làm cổng đọc công khai cho Tool & Tầng 3.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : WritingProfile model hoặc mảng dna_json/metrics_json/overrides_json.
 * - OUTPUT: chuỗi `compiled_system_prompt` và `WritingProfileSnapshotDto`.
 * =====================================================================
 */
class WritingProfileSnapshotService
{
    public function __construct(
        protected readonly DnaBlueprintService $blueprint,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Đóng gói WritingProfile thành Snapshot công khai hoàn chỉnh.
     * =====================================================================
     */
    public function snapshot(WritingProfile $profile): WritingProfileSnapshotDto
    {
        $rawDna = is_array($profile->dna_json) ? $profile->dna_json : [];
        $overrides = is_array($profile->overrides_json) ? $profile->overrides_json : [];
        $metrics = is_array($profile->metrics_json) ? $profile->metrics_json : [];

        $contentType = (string) ($profile->content_type ?: '');
        $hydrated = $this->blueprint->hydrate($rawDna, $overrides, $contentType);
        $compiled = $this->compilePrompt($hydrated, $metrics, [], $contentType);

        $anchors = is_array($hydrated['guardrails_anchors']['style_anchors'] ?? null)
            ? array_values(array_map(static fn ($item): array => [
                'role'    => (string) ($item['role'] ?? ''),
                'excerpt' => (string) ($item['excerpt'] ?? ''),
            ], array_filter($hydrated['guardrails_anchors']['style_anchors'], 'is_array')))
            : [];

        $sourceSpecific = is_array($hydrated['guardrails_anchors']['source_specific_items'] ?? null)
            ? array_values(array_filter(array_map(
                static fn ($v): string => trim((string) $v),
                $hydrated['guardrails_anchors']['source_specific_items']
            )))
            : [];

        return new WritingProfileSnapshotDto(
            id:                   (int) $profile->id,
            name:                 (string) $profile->name,
            contentType:          (string) $profile->content_type,
            language:             (string) $profile->language,
            dnaSchemaVersion:     (int) ($hydrated['schema_version'] ?? $this->blueprint->schemaVersion($contentType)),
            dnaJson:              $hydrated,
            metricsJson:          $metrics,
            compiledSystemPrompt: $compiled,
            styleAnchors:         $anchors,
            sourceSpecificItems:  $sourceSpecific,
            status:               (string) $profile->status,
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Biên dịch `compiled_system_prompt` động từ Blueprint + DNA.
     * =====================================================================
     *
     * @param  array<string, mixed>  $dna
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $overrides
     */
    public function compilePrompt(array $dna, array $metrics = [], array $overrides = [], ?string $contentType = null): string
    {
        $hydrated = $this->blueprint->hydrate($dna, $overrides, $contentType);

        $includeBlocks = [];
        $anchorLines = [];
        $guardLines = [];
        $hasExplicitParagraphPacing = false;
        $paragraphPacingValue = '';
        $bubbleSplitStrategy = '';

        foreach ($this->blueprint->sections($contentType) as $sectionKey => $section) {
            $sectionLines = [];
            $sectionData = is_array($hydrated[$sectionKey] ?? null) ? $hydrated[$sectionKey] : [];

            foreach ($section['fields'] as $fieldKey => $spec) {
                $mode = (string) ($spec['compile_mode'] ?? 'include');
                $template = trim((string) ($spec['compile_template'] ?? ''));

                if ($mode === 'ignore' || $template === '') {
                    continue;
                }

                $rawField = $sectionData[$fieldKey] ?? null;
                $state = $this->blueprint->fieldState($rawField, $spec);
                if ($state === DnaBlueprintService::STATE_UNKNOWN) {
                    continue;
                }

                $value = $this->blueprint->unwrapValue($rawField, $spec);
                if ($sectionKey === 'syntax_cadence' && $fieldKey === 'paragraph_pacing') {
                    $pacingStr = trim((string) $value);
                    if ($pacingStr !== '' && $pacingStr !== DnaBlueprintService::STATE_UNKNOWN) {
                        $hasExplicitParagraphPacing = true;
                        $paragraphPacingValue = $pacingStr;
                    }
                }
                if ($sectionKey === 'syntax_cadence' && $fieldKey === 'bubble_split_strategy') {
                    $strategyStr = trim((string) $value);
                    if ($strategyStr !== '' && $strategyStr !== DnaBlueprintService::STATE_UNKNOWN) {
                        $bubbleSplitStrategy = $strategyStr;
                    }
                }
                $rendered = $this->renderTemplateValue($value, $spec, $template);
                if ($rendered === '' || $rendered === []) {
                    continue;
                }

                if ($mode === 'anchor') {
                    $anchorLines = array_merge($anchorLines, is_array($rendered) ? $rendered : [$rendered]);
                } elseif ($mode === 'exclude_guard') {
                    $guardLines = array_merge($guardLines, is_array($rendered) ? $rendered : [$rendered]);
                } else {
                    $items = is_array($rendered) ? $rendered : [$rendered];
                    foreach ($items as $item) {
                        $clean = trim((string) $item);
                        if ($clean !== '') {
                            $sectionLines[] = '- ' . $clean;
                        }
                    }
                }
            }

            $isChatStyle = in_array(strtolower(trim((string) $contentType)), [
                WritingContentType::SalesConsultation->value,
                WritingContentType::Agent->value,
            ], true);

            if ($sectionKey === 'persona_stance' && $isChatStyle) {
                $sectionLines[] = '- Quy tắc ghép cặp xưng hô chuẩn tiếng Việt (BẮT BUỘC): chỉ ghép cặp đại từ tương xứng theo đúng vai vế ("mình"/"bên mình"/"shop" ↔ "bạn"; "em"/"bên em" ↔ "anh"/"chị"/"anh/chị"/"sếp"; "anh"/"chị" ↔ "em"). Tuyệt đối KHÔNG ghép chéo lệch vai kiểu tự xưng "em" nhưng gọi người nhận "bạn", tự xưng "chị" gọi "bạn", hay tự xưng "mình" gọi "mình". Khi chưa rõ danh xưng, ưu tiên tuân thủ đúng `pronoun_pairing_rules` nếu đã chỉ định.';
            }

            if ($sectionKey === 'syntax_cadence' && $isChatStyle) {
                if ($bubbleSplitStrategy === 'single_message') {
                    $sectionLines[] = '- Định hướng nhịp bong bóng chat: gom trọn câu trả lời mạch lạc trong 1 đoạn duy nhất, không chẻ nhỏ thành nhiều bong bóng rời rạc.';
                } elseif ($bubbleSplitStrategy === 'quick_chat_bubbles') {
                    $sectionLines[] = '- Định hướng nhịp bong bóng chat: giữ mỗi đoạn thật ngắn (1–2 câu); khi có từ 2 ý trở lên thì tách bằng 1 dòng trống (`\n\n`) thành tối đa 2–3 đoạn gọn để gửi nối tiếp tự nhiên như người thật đang chat.';
                } elseif ($bubbleSplitStrategy === 'natural_by_intent' || $paragraphPacingValue === 'micro_1_2_lines') {
                    $sectionLines[] = '- Định hướng nhịp bong bóng chat tự nhiên: ưu tiên đoạn ngắn gọn (1–2 câu). Nếu chỉ chào hỏi, xác nhận nhanh hoặc trả lời 1 ý ngắn thì giữ gọn trong 1 tin duy nhất; chỉ tách bằng 1 dòng trống (`\n\n`) thành 2–3 đoạn khi câu trả lời thực sự có nhiều ý tách biệt rõ (ví dụ: xác nhận/báo giá → hỏi thông số còn thiếu) để khách dễ đọc trên điện thoại.';
                }
            }

            if ($sectionLines !== []) {
                $sectionLabel = (string) ($section['label'] ?? $sectionKey);
                $includeBlocks[] = "### {$sectionLabel}\n" . implode("\n", $sectionLines);
            }
        }

        $parts = [];
        if ($includeBlocks !== []) {
            $parts[] = "[ĐẶC TRƯNG VĂN PHONG]\n" . implode("\n\n", $includeBlocks);
        }

        $skipParagraphMetric = in_array(strtolower(trim((string) $contentType)), [
            WritingContentType::SalesConsultation->value,
            WritingContentType::Agent->value,
        ], true)
            || $hasExplicitParagraphPacing;
        $metricSummary = $this->formatMetricsSummary($metrics, $skipParagraphMetric);
        if ($metricSummary !== '') {
            $parts[] = "[CHỈ SỐ NHỊP ĐIỆU ĐỊNH LƯỢNG]\n" . $metricSummary;
        }

        if ($anchorLines !== []) {
            $parts[] = "[ĐOẠN TRÍCH NEO GIỌNG THAM CHIẾU — HỌC NHỊP ĐIỆU, KHÔNG SAO CHÉP NỘI DUNG]\n"
                . implode("\n", array_map(static fn (string $line): string => '- ' . $line, $anchorLines));
        }

        if ($guardLines !== []) {
            $parts[] = "[RANH GIỚI CHỐNG RÒ RỈ DỮ KIỆN MẪU]\n"
                . implode("\n", array_map(static fn (string $line): string => '- ' . $line, $guardLines));
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return string|list<string>
     */
    private function renderTemplateValue(mixed $value, array $spec, string $template): string|array
    {
        $type = strtolower((string) ($spec['type'] ?? 'text'));

        if ($type === 'object_list') {
            if (! is_array($value) || $value === []) {
                return '';
            }
            $lines = [];
            $compileMode = strtolower((string) ($spec['compile_mode'] ?? 'include'));
            $itemKeys = array_keys((array) ($spec['item_fields'] ?? []));
            $templateKeys = array_values(array_filter(
                $itemKeys,
                static fn (string $key): bool => str_contains($template, '{{' . $key . '}}')
            ));

            foreach ($value as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if ($compileMode === 'anchor' && trim((string) ($row['excerpt'] ?? '')) === '') {
                    continue;
                }
                if ($compileMode !== 'anchor' && $templateKeys !== []) {
                    $allPresent = true;
                    foreach ($templateKeys as $reqKey) {
                        if (trim((string) ($row[$reqKey] ?? '')) === '') {
                            $allPresent = false;
                            break;
                        }
                    }
                    if (! $allPresent) {
                        continue;
                    }
                }
                $line = $template;
                $hasNonEmpty = false;
                foreach ($row as $k => $v) {
                    $str = trim((string) $v);
                    if ($str !== '') {
                        $hasNonEmpty = true;
                    }
                    $line = str_replace('{{' . $k . '}}', $str, $line);
                }
                if ($hasNonEmpty) {
                    $lines[] = trim($line);
                }
            }

            return $lines;
        }

        $formatted = $this->formatScalarOrList($value, $spec);
        if ($formatted === '') {
            return '';
        }

        return str_replace('{{value}}', $formatted, $template);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function formatScalarOrList(mixed $value, array $spec): string
    {
        $type = strtolower((string) ($spec['type'] ?? 'text'));
        $optionLabels = (array) ($spec['option_labels'] ?? []);

        if ($type === 'enum') {
            $key = trim((string) $value);
            if ($key === '' || $key === DnaBlueprintService::STATE_UNKNOWN) {
                return '';
            }

            return (string) ($optionLabels[$key] ?? $key);
        }

        if ($type === 'multi_enum') {
            if (! is_array($value) || $value === []) {
                return '';
            }
            $labels = array_map(
                static fn ($item): string => (string) ($optionLabels[(string) $item] ?? $item),
                $value
            );

            return implode('; ', array_filter($labels));
        }

        if ($type === 'tags') {
            if (! is_array($value) || $value === []) {
                return '';
            }
            $clean = array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $value)));

            return implode(', ', $clean);
        }

        if ($type === 'bipolar_scale') {
            if (! is_numeric($value)) {
                return '';
            }
            $score = (int) round((float) $value);
            $left = (string) ($spec['left_label'] ?? 'Cực trái');
            $right = (string) ($spec['right_label'] ?? 'Cực phải');
            if ($score === 0) {
                return "0 (Cân bằng giữa \"{$left}\" và \"{$right}\")";
            }
            $direction = $score < 0 ? "Nghiêng về \"{$left}\"" : "Nghiêng về \"{$right}\"";
            $signed = $score > 0 ? "+{$score}" : (string) $score;

            return "{$signed}/2 ({$direction})";
        }

        if ($type === 'boolean') {
            return $value ? 'Có' : 'Không';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function formatMetricsSummary(array $metrics, bool $skipParagraphMetric = false): string
    {
        if ($metrics === []) {
            return '';
        }

        $totalWords = (int) ($metrics['total_words'] ?? $metrics['word_count'] ?? 0);
        if ($totalWords <= 0) {
            return '';
        }

        $avgSent = $metrics['avg_sentence_words'] ?? null;
        $avgPara = $metrics['avg_paragraph_sentences'] ?? null;
        $qRatio = $metrics['question_ratio_pct'] ?? null;
        $exRatio = $metrics['exclamation_ratio_pct'] ?? null;

        $lines = [];
        if ($avgSent !== null) {
            $lines[] = "- Độ dài câu trung bình mục tiêu: ~{$avgSent} từ/câu.";
        }
        if ($avgPara !== null && ! $skipParagraphMetric) {
            $lines[] = "- Độ dài đoạn trung bình: ~{$avgPara} câu/đoạn.";
        }
        if ($qRatio !== null && $exRatio !== null) {
            $lines[] = "- Tỷ lệ câu hỏi: {$qRatio}% · Tỷ lệ câu cảm thán: {$exRatio}%.";
        }

        return implode("\n", $lines);
    }
}
