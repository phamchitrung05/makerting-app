<?php

namespace Modules\WritingStyle\Services;

use Modules\WritingStyle\DTOs\WritingSampleInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tính toán chỉ số định lượng ngôn ngữ bằng PHP thuần.
 * =====================================================================
 *
 * Tính chính xác tuyệt đối các thông số đo đếm được trên văn bản mẫu
 * (không để LLM tự đoán số từ hay phần trăm):
 * - Tổng số từ, ký tự, đoạn văn, số câu.
 * - Độ dài câu trung bình (từ/câu), độ dài đoạn trung bình (câu/đoạn).
 * - Phân bố độ dài câu: ngắn (< 8 từ), vừa (8–20 từ), dài (> 20 từ).
 * - Tỷ lệ câu hỏi (?), câu cảm thán (!), mật độ dấu —, ..., (), emoji, bullet.
 * - Top từ lặp lại có nghĩa (đã lọc stopword tiếng Việt/Anh).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : chuỗi văn bản thuần hoặc mảng WritingSampleInputDto.
 * - OUTPUT: mảng chỉ số định lượng chi tiết (`metrics_json`).
 * =====================================================================
 */
class LinguisticMetricsCalculator
{
    /** @var array<string, true> */
    private const STOPWORDS = [
        'và' => true, 'của' => true, 'là' => true, 'có' => true, 'cho' => true,
        'trong' => true, 'với' => true, 'một' => true, 'những' => true, 'các' => true,
        'được' => true, 'không' => true, 'này' => true, 'đó' => true, 'thì' => true,
        'mà' => true, 'ở' => true, 'như' => true, 'để' => true, 'khi' => true,
        'đã' => true, 'sẽ' => true, 'cũng' => true, 'từ' => true, 'về' => true,
        'ra' => true, 'vào' => true, 'nên' => true, 'rất' => true, 'lại' => true,
        'nhưng' => true, 'vì' => true, 'hay' => true, 'hoặc' => true, 'nếu' => true,
        'còn' => true, 'đều' => true, 'đang' => true, 'vừa' => true, 'làm' => true,
        'người' => true, 'cái' => true, 'chiếc' => true, 'chỉ' => true, 'hơn' => true,
        'bị' => true, 'theo' => true, 'sau' => true, 'trước' => true, 'lên' => true,
        'xuống' => true, 'tới' => true, 'qua' => true, 'lúc' => true, 'nơi' => true,
        'the' => true, 'and' => true, 'for' => true, 'that' => true, 'with' => true,
        'this' => true, 'from' => true, 'are' => true, 'you' => true, 'not' => true,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính toàn bộ chỉ số định lượng cho một văn bản đơn lẻ.
     * =====================================================================
     * INPUT: string $text (văn bản thuần đã chuẩn hóa).
     * OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     */
    public function analyzeSample(string $text): array
    {
        $clean = trim($text);
        if ($clean === '') {
            return $this->emptySampleMetrics();
        }

        $wordCount = $this->countWords($clean);
        $charCount = mb_strlen($clean, 'UTF-8');
        $paragraphs = $this->splitParagraphs($clean);
        $sentences = $this->splitSentences($clean);

        $sentenceCount = count($sentences);
        $paragraphCount = count($paragraphs);

        $shortCount = 0;
        $mediumCount = 0;
        $longCount = 0;
        $questionCount = 0;
        $exclamationCount = 0;
        $totalSentenceWords = 0;

        foreach ($sentences as $sentence) {
            $sWords = $this->countWords($sentence);
            $totalSentenceWords += $sWords;

            if ($sWords > 0 && $sWords < 8) {
                $shortCount++;
            } elseif ($sWords <= 20) {
                $mediumCount++;
            } elseif ($sWords > 20) {
                $longCount++;
            }

            $trimmedSentence = rtrim($sentence);
            if (str_ends_with($trimmedSentence, '?')) {
                $questionCount++;
            } elseif (str_ends_with($trimmedSentence, '!')) {
                $exclamationCount++;
            }
        }

        $bulletLines = 0;
        foreach (preg_split("/\r?\n/", $clean) ?: [] as $line) {
            if (preg_match('/^\s*(?:[-*•]|\d+[.)])\s+/u', $line) === 1) {
                $bulletLines++;
            }
        }

        $ellipsisCount = preg_match_all('/(?:\.{3}|…)/u', $clean);
        $emDashCount = preg_match_all('/(?:[—–]|[ \t]+--?[ \t]+)/u', $clean);
        $parenthesisCount = preg_match_all('/\([^()\n]{1,120}\)/u', $clean);
        $emojiCount = $this->countEmojis($clean);

        $avgSentenceWords = $sentenceCount > 0 ? round($totalSentenceWords / $sentenceCount, 1) : 0.0;
        $avgParagraphSentences = $paragraphCount > 0 ? round($sentenceCount / $paragraphCount, 1) : 0.0;

        return [
            'word_count'              => $wordCount,
            'char_count'              => $charCount,
            'paragraph_count'         => $paragraphCount,
            'sentence_count'          => $sentenceCount,
            'avg_sentence_words'      => $avgSentenceWords,
            'avg_paragraph_sentences' => $avgParagraphSentences,
            'sentence_length_distribution' => [
                'short_lt_8'  => [
                    'count' => $shortCount,
                    'pct'   => $sentenceCount > 0 ? round(($shortCount / $sentenceCount) * 100, 1) : 0.0,
                ],
                'medium_8_20' => [
                    'count' => $mediumCount,
                    'pct'   => $sentenceCount > 0 ? round(($mediumCount / $sentenceCount) * 100, 1) : 0.0,
                ],
                'long_gt_20'  => [
                    'count' => $longCount,
                    'pct'   => $sentenceCount > 0 ? round(($longCount / $sentenceCount) * 100, 1) : 0.0,
                ],
            ],
            'question_count'          => $questionCount,
            'question_ratio_pct'      => $sentenceCount > 0 ? round(($questionCount / $sentenceCount) * 100, 1) : 0.0,
            'exclamation_count'       => $exclamationCount,
            'exclamation_ratio_pct'   => $sentenceCount > 0 ? round(($exclamationCount / $sentenceCount) * 100, 1) : 0.0,
            'ellipsis_count'          => (int) $ellipsisCount,
            'em_dash_count'           => (int) $emDashCount,
            'parenthesis_count'       => (int) $parenthesisCount,
            'emoji_count'             => $emojiCount,
            'emoji_per_100_words'     => $wordCount > 0 ? round(($emojiCount / $wordCount) * 100, 2) : 0.0,
            'bullet_line_count'       => $bulletLines,
            'top_frequent_words'      => $this->extractTopWords($clean, 12),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp chỉ số định lượng trên toàn bộ tập bài mẫu (1–5 mẫu).
     * =====================================================================
     *
     * @param  list<WritingSampleInputDto|string>  $samples
     * @return array<string, mixed>
     */
    public function aggregate(array $samples): array
    {
        $combinedTexts = [];
        $totalWords = 0;
        $totalChars = 0;
        $totalParagraphs = 0;
        $totalSentences = 0;
        $shortCount = 0;
        $mediumCount = 0;
        $longCount = 0;
        $questionCount = 0;
        $exclamationCount = 0;
        $ellipsisCount = 0;
        $emDashCount = 0;
        $parenthesisCount = 0;
        $emojiCount = 0;
        $bulletLines = 0;
        $weightedSentenceWords = 0.0;

        foreach ($samples as $item) {
            $raw = $item instanceof WritingSampleInputDto ? $item->rawContent : (string) $item;
            $metrics = ($item instanceof WritingSampleInputDto && $item->metrics !== [])
                ? $item->metrics
                : $this->analyzeSample($raw);

            $combinedTexts[] = $raw;
            $totalWords += (int) ($metrics['word_count'] ?? 0);
            $totalChars += (int) ($metrics['char_count'] ?? 0);
            $totalParagraphs += (int) ($metrics['paragraph_count'] ?? 0);
            $sCount = (int) ($metrics['sentence_count'] ?? 0);
            $totalSentences += $sCount;
            $weightedSentenceWords += ((float) ($metrics['avg_sentence_words'] ?? 0.0)) * $sCount;

            $dist = (array) ($metrics['sentence_length_distribution'] ?? []);
            $shortCount += (int) ($dist['short_lt_8']['count'] ?? 0);
            $mediumCount += (int) ($dist['medium_8_20']['count'] ?? 0);
            $longCount += (int) ($dist['long_gt_20']['count'] ?? 0);

            $questionCount += (int) ($metrics['question_count'] ?? 0);
            $exclamationCount += (int) ($metrics['exclamation_count'] ?? 0);
            $ellipsisCount += (int) ($metrics['ellipsis_count'] ?? 0);
            $emDashCount += (int) ($metrics['em_dash_count'] ?? 0);
            $parenthesisCount += (int) ($metrics['parenthesis_count'] ?? 0);
            $emojiCount += (int) ($metrics['emoji_count'] ?? 0);
            $bulletLines += (int) ($metrics['bullet_line_count'] ?? 0);
        }

        $mergedText = implode("\n\n", $combinedTexts);

        return [
            'sample_count'            => count($samples),
            'total_words'             => $totalWords,
            'total_chars'             => $totalChars,
            'total_paragraphs'        => $totalParagraphs,
            'total_sentences'         => $totalSentences,
            'avg_sentence_words'      => $totalSentences > 0 ? round($weightedSentenceWords / $totalSentences, 1) : 0.0,
            'avg_paragraph_sentences' => $totalParagraphs > 0 ? round($totalSentences / $totalParagraphs, 1) : 0.0,
            'sentence_length_distribution' => [
                'short_lt_8'  => [
                    'count' => $shortCount,
                    'pct'   => $totalSentences > 0 ? round(($shortCount / $totalSentences) * 100, 1) : 0.0,
                ],
                'medium_8_20' => [
                    'count' => $mediumCount,
                    'pct'   => $totalSentences > 0 ? round(($mediumCount / $totalSentences) * 100, 1) : 0.0,
                ],
                'long_gt_20'  => [
                    'count' => $longCount,
                    'pct'   => $totalSentences > 0 ? round(($longCount / $totalSentences) * 100, 1) : 0.0,
                ],
            ],
            'question_ratio_pct'      => $totalSentences > 0 ? round(($questionCount / $totalSentences) * 100, 1) : 0.0,
            'exclamation_ratio_pct'   => $totalSentences > 0 ? round(($exclamationCount / $totalSentences) * 100, 1) : 0.0,
            'ellipsis_count'          => $ellipsisCount,
            'em_dash_count'           => $emDashCount,
            'parenthesis_count'       => $parenthesisCount,
            'emoji_count'             => $emojiCount,
            'emoji_per_100_words'     => $totalWords > 0 ? round(($emojiCount / $totalWords) * 100, 2) : 0.0,
            'bullet_line_count'       => $bulletLines,
            'top_frequent_words'      => $this->extractTopWords($mergedText, 12),
        ];
    }

    /**
     * CHỨC NĂNG: Đếm số từ hỗ trợ đầy đủ Unicode tiếng Việt.
     */
    public function countWords(string $text): int
    {
        $matches = preg_match_all('/[\p{L}\p{N}]+(?:[\'’-][\p{L}\p{N}]+)*/u', $text);

        return $matches === false ? 0 : (int) $matches;
    }

    /** @return list<string> */
    private function splitParagraphs(string $text): array
    {
        $blocks = preg_split('/\R{2,}/u', $text) ?: [];
        $blocks = array_values(array_filter(array_map('trim', $blocks), static fn (string $b): bool => $b !== ''));

        // Nếu bài đăng social chỉ xuống 1 dòng giữa mỗi câu/đoạn ngắn thì tính theo dòng có chữ.
        if (count($blocks) === 1 && str_contains($blocks[0], "\n")) {
            $lines = preg_split('/\R+/u', $blocks[0]) ?: [];
            $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
            if (count($lines) > 1) {
                return $lines;
            }
        }

        return $blocks;
    }

    /** @return list<string> */
    private function splitSentences(string $text): array
    {
        $chunks = preg_split('/(?<=[.!?…])\s+|\R+/u', $text) ?: [];
        $sentences = [];

        foreach ($chunks as $chunk) {
            $trimmed = trim($chunk);
            if ($trimmed !== '' && $this->countWords($trimmed) > 0) {
                $sentences[] = $trimmed;
            }
        }

        return $sentences;
    }

    private function countEmojis(string $text): int
    {
        $matches = preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text);

        return $matches === false ? 0 : (int) $matches;
    }

    /**
     * @return list<array{word: string, count: int}>
     */
    private function extractTopWords(string $text, int $limit): array
    {
        if (preg_match_all('/\p{L}{2,}/u', mb_strtolower($text, 'UTF-8'), $matches) === false) {
            return [];
        }

        $counts = [];
        foreach ($matches[0] as $word) {
            if (isset(self::STOPWORDS[$word])) {
                continue;
            }
            $counts[$word] = ($counts[$word] ?? 0) + 1;
        }

        arsort($counts);

        $top = [];
        foreach ($counts as $word => $count) {
            if ($count < 2 && count($counts) > 5) {
                continue;
            }
            $top[] = ['word' => (string) $word, 'count' => (int) $count];
            if (count($top) >= $limit) {
                break;
            }
        }

        return $top;
    }

    /** @return array<string, mixed> */
    private function emptySampleMetrics(): array
    {
        return [
            'word_count'              => 0,
            'char_count'              => 0,
            'paragraph_count'         => 0,
            'sentence_count'          => 0,
            'avg_sentence_words'      => 0.0,
            'avg_paragraph_sentences' => 0.0,
            'sentence_length_distribution' => [
                'short_lt_8'  => ['count' => 0, 'pct' => 0.0],
                'medium_8_20' => ['count' => 0, 'pct' => 0.0],
                'long_gt_20'  => ['count' => 0, 'pct' => 0.0],
            ],
            'question_count'        => 0,
            'question_ratio_pct'    => 0.0,
            'exclamation_count'     => 0,
            'exclamation_ratio_pct' => 0.0,
            'ellipsis_count'        => 0,
            'em_dash_count'         => 0,
            'parenthesis_count'     => 0,
            'emoji_count'           => 0,
            'emoji_per_100_words'   => 0.0,
            'bullet_line_count'     => 0,
            'top_frequent_words'    => [],
        ];
    }
}
