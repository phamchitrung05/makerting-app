<?php

namespace Modules\AiAgentStudio\Services\Knowledge;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tách từ khóa và chấm điểm tương đồng tri thức
 * (`StudioKnowledgeScorer`) cho `StudioKnowledgeRepository`.
 * =====================================================================
 *
 * Tách riêng logic xử lý ngôn ngữ tự nhiên (loại bỏ stopword tiếng Việt,
 * hỗ trợ đối chiếu có dấu + không dấu, chuẩn hóa tags, format payload kết quả)
 * nhằm giữ `StudioKnowledgeRepository` gọn dưới ngưỡng chuẩn kiến trúc.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - tokenize()          : tách truy vấn thành danh sách token sạch bỏ stopword.
 * - scoreItem()         : chấm điểm độ liên quan của 1 `AiAgentKnowledgeItem`.
 * - normalizeTags()     : chuẩn hóa mảng tags giới hạn độ dài & trùng lặp.
 * - formatSearchResult(): định dạng 1 bản ghi kết quả trả về cho Tool / UI.
 * - formatRuleResult()  : định dạng 1 quy tắc hành vi (`rule`) đưa vào system prompt.
 * =====================================================================
 */
class StudioKnowledgeScorer
{
    /** Các từ đệm tiếng Việt phổ biến bỏ qua khi chấm điểm từ khóa (GIỮ NGUYÊN từ phủ định có/không/ko/k/chưa). */
    private const STOPWORDS = [
        'cho', 'em', 'anh', 'chị', 'chi', 'bạn', 'ban', 'mình', 'minh', 'shop',
        'ơi', 'oi', 'ạ', 'a', 'nhé', 'nhe', 'nha', 'với', 'voi', 'của', 'cua',
        'là', 'la', 'được', 'duoc',
        'đc', 'dc', 'thì', 'thi', 'mà', 'ma', 'này', 'nay', 'kia', 'đó', 'do',
        'như', 'nhu', 'thế', 'the', 'nào', 'nao', 'bao', 'nhiêu', 'nhieu',
        'hỏi', 'hoi', 'tư', 'tu', 'vấn', 'van', 'giúp', 'giup', 'một', 'mot',
        'các', 'cac', 'những', 'nhung', 'và', 'va', 'hay', 'hoặc', 'hoac',
    ];

    /**
     * CHỨC NĂNG: Tách chuỗi truy vấn thành danh sách từ khóa sạch (loại dấu câu & stopword).
     * INPUT: string $query. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function tokenize(string $query): array
    {
        $lower = mb_strtolower(trim($query), 'UTF-8');
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower) ?? $lower;
        $parts = preg_split('/\s+/u', trim($clean)) ?: [];

        $tokens = [];
        foreach ($parts as $part) {
            if (mb_strlen($part, 'UTF-8') < 2) {
                continue;
            }
            if (in_array($part, self::STOPWORDS, true)) {
                continue;
            }
            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * CHỨC NĂNG: Chấm điểm mức độ khớp giữa truy vấn và 1 bản ghi `AiAgentKnowledgeItem`.
     * INPUT: AiAgentKnowledgeItem $item, string $queryLower, string $queryAscii, list<string> $tokens.
     * OUTPUT: float.
     *
     * @param  list<string>  $tokens
     */
    public function scoreItem(
        AiAgentKnowledgeItem $item,
        string $queryLower,
        string $queryAscii,
        array $tokens,
    ): float {
        $titleLower = mb_strtolower((string) $item->title_or_question, 'UTF-8');
        $titleAscii = Str::ascii($titleLower);
        $conditionLower = mb_strtolower((string) ($item->condition_text ?? ''), 'UTF-8');
        $conditionAscii = Str::ascii($conditionLower);
        $contentLower = mb_strtolower((string) $item->content_or_answer, 'UTF-8');
        $contentAscii = Str::ascii($contentLower);
        $categoryLower = mb_strtolower((string) ($item->category ?? ''), 'UTF-8');
        $categoryAscii = Str::ascii($categoryLower);

        $tagsText = mb_strtolower(implode(' ', $item->normalizedTags()), 'UTF-8');
        $tagsAscii = Str::ascii($tagsText);

        $score = 0.0;

        // Ưu tiên khớp nguyên cụm ở tiêu đề/câu hỏi & điều kiện.
        if (str_contains($titleLower, $queryLower)) {
            $score += 12.0;
        } elseif ($queryAscii !== '' && str_contains($titleAscii, $queryAscii)) {
            $score += 9.0;
        }

        if ($conditionLower !== '' && str_contains($conditionLower, $queryLower)) {
            $score += 8.0;
        } elseif ($conditionAscii !== '' && $queryAscii !== '' && str_contains($conditionAscii, $queryAscii)) {
            $score += 6.0;
        }

        if ($tagsText !== '' && str_contains($tagsText, $queryLower)) {
            $score += 10.0;
        } elseif ($categoryLower !== '' && str_contains($categoryLower, $queryLower)) {
            $score += 10.0;
        } elseif ($queryAscii !== '' && (($tagsAscii !== '' && str_contains($tagsAscii, $queryAscii)) || ($categoryAscii !== '' && str_contains($categoryAscii, $queryAscii)))) {
            $score += 8.0;
        }

        if (str_contains($contentLower, $queryLower)) {
            $score += 6.0;
        } elseif ($queryAscii !== '' && str_contains($contentAscii, $queryAscii)) {
            $score += 4.5;
        }

        // Chấm điểm từng từ khóa thành phần (hỗ trợ diễn đạt đảo thứ tự từ).
        foreach ($tokens as $token) {
            $tokenAscii = Str::ascii($token);

            if (str_contains($titleLower, $token)) {
                $score += 4.0;
            } elseif ($tokenAscii !== '' && str_contains($titleAscii, $tokenAscii)) {
                $score += 3.0;
            }

            if ($conditionLower !== '' && str_contains($conditionLower, $token)) {
                $score += 2.5;
            } elseif ($conditionAscii !== '' && $tokenAscii !== '' && str_contains($conditionAscii, $tokenAscii)) {
                $score += 2.0;
            }

            if (($tagsText !== '' && str_contains($tagsText, $token)) || ($categoryLower !== '' && str_contains($categoryLower, $token))) {
                $score += 3.5;
            } elseif ($tokenAscii !== '' && (($tagsAscii !== '' && str_contains($tagsAscii, $tokenAscii)) || ($categoryAscii !== '' && str_contains($categoryAscii, $tokenAscii)))) {
                $score += 2.5;
            }

            if (str_contains($contentLower, $token)) {
                $score += 2.0;
            } elseif ($tokenAscii !== '' && str_contains($contentAscii, $tokenAscii)) {
                $score += 1.5;
            }
        }

        if ($item->relationLoaded('variants')) {
            foreach ($item->variants as $variant) {
                $vLower = mb_strtolower((string) $variant->question_variant, 'UTF-8');
                $vAscii = Str::ascii($vLower);
                if ($vLower !== '' && str_contains($vLower, $queryLower)) {
                    $score += 11.0;
                    break;
                }
                if ($queryAscii !== '' && $vAscii !== '' && str_contains($vAscii, $queryAscii)) {
                    $score += 8.5;
                    break;
                }
            }
        }

        return $score;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng tags về danh sách chuỗi sạch không trùng lặp.
     * INPUT: mixed $rawTags. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function normalizeTags(mixed $rawTags): array
    {
        if (is_string($rawTags)) {
            $rawTags = array_map('trim', explode(',', $rawTags));
        }

        if (! is_array($rawTags)) {
            return [];
        }

        $clean = [];
        foreach ($rawTags as $tag) {
            $val = trim((string) $tag);
            if ($val !== '') {
                $clean[] = Str::limit($val, 60, '');
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * CHỨC NĂNG: Định dạng bản ghi kết quả tìm kiếm tri thức cho Tool & Bridge.
     * INPUT: AiAgentKnowledgeItem $item, float $score. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function formatSearchResult(AiAgentKnowledgeItem $item, float $score): array
    {
        return [
            'id'                => (int) $item->id,
            'knowledge_domain'  => (string) $item->knowledge_domain,
            'knowledge_type'    => (string) $item->knowledge_type,
            'source_type'       => (string) ($item->source_type ?: KnowledgeSourceType::Manual->value),
            'category'          => $item->category,
            'title_or_question' => (string) $item->title_or_question,
            'condition_text'    => $item->condition_text,
            'content_or_answer' => (string) $item->content_or_answer,
            'tags'              => $item->normalizedTags(),
            'channel_scope_id'  => $item->channel_scope_id !== null ? (int) $item->channel_scope_id : null,
            'score'             => round($score, 2),
        ];
    }

    /**
     * CHỨC NĂNG: Định dạng một quy tắc hành vi (`rule`) phục vụ chèn vào prompt.
     * INPUT: AiAgentKnowledgeItem $item. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function formatRuleResult(AiAgentKnowledgeItem $item): array
    {
        return [
            'id'               => (int) $item->id,
            'knowledge_domain' => (string) $item->knowledge_domain,
            'category'         => $item->category,
            'title'            => (string) $item->title_or_question,
            'condition_text'   => $item->condition_text,
            'rule'             => (string) $item->content_or_answer,
            'tags'             => $item->normalizedTags(),
            'channel_scope_id' => $item->channel_scope_id !== null ? (int) $item->channel_scope_id : null,
        ];
    }
}
