<?php

namespace Modules\OmniInbox\Ai\Learning;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxQaExample;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kho quản lý & tìm kiếm thông minh mẫu Hỏi–Đáp tự học
 * (`ApprovedQaRepository`) cho AI Agent OmniInbox.
 * =====================================================================
 *
 * Đảm nhận toàn bộ nghiệp vụ đọc/ghi kho `inbox_qa_examples`:
 * - Tìm kiếm mẫu đã duyệt (`is_approved = true`) theo chấm điểm từ khóa
 *   (hỗ trợ cả tiếng Việt có dấu lẫn không dấu, khớp `customer_question`,
 *   `tags_json`, `category`, `staff_answer`) và cập nhật `usage_count`.
 * - Fallback an toàn sang hội thoại `won`/`resolved` (có chạy `PiiAnonymizer`)
 *   khi bảng `inbox_qa_examples` chưa có kết quả phù hợp.
 * - Tạo mới mẫu học (tự động ẩn danh PII), liệt kê theo hội thoại nguồn
 *   và duyệt/bỏ duyệt mẫu Q&A.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - searchApproved(): tìm và xếp hạng mẫu Q&A đã duyệt cho `SearchApprovedQaTool`.
 * - searchFallbackFromConversations(): fallback tìm cặp hỏi-đáp từ hội thoại `won`/`resolved`.
 * - createExample(): lưu mẫu Q&A mới (mặc định tự ẩn danh PII).
 * - forConversation(): lấy danh sách mẫu học rút trích từ 1 hội thoại cụ thể.
 * - approve() / unapprove(): chuyển trạng thái duyệt của mẫu Q&A.
 * - tokenize() / scoreExample(): tách từ khóa bỏ stopword & chấm điểm tương đồng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Từ khóa tìm kiếm, `InboxQaExample`, hoặc thuộc tính tạo mẫu mới.
 * - OUTPUT: Danh sách mẫu xếp hạng chuẩn JSON hoặc bản ghi `InboxQaExample`.
 * =====================================================================
 */
class ApprovedQaRepository
{
    /** Các từ đệm tiếng Việt phổ biến bỏ qua khi chấm điểm từ khóa. */
    private const STOPWORDS = [
        'cho', 'em', 'anh', 'chị', 'chi', 'bạn', 'ban', 'mình', 'minh', 'shop',
        'ơi', 'oi', 'ạ', 'a', 'nhé', 'nhe', 'nha', 'với', 'voi', 'của', 'cua',
        'có', 'co', 'không', 'khong', 'ko', 'k', 'là', 'la', 'được', 'duoc',
        'đc', 'dc', 'thì', 'thi', 'mà', 'ma', 'này', 'nay', 'kia', 'đó', 'do',
        'như', 'nhu', 'thế', 'the', 'nào', 'nao', 'bao', 'nhiêu', 'nhieu',
        'hỏi', 'hoi', 'tư', 'tu', 'vấn', 'van', 'giúp', 'giup', 'một', 'mot',
        'các', 'cac', 'những', 'nhung', 'và', 'va', 'hay', 'hoặc', 'hoac',
    ];

    public function __construct(
        protected readonly PiiAnonymizer $anonymizer,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm kiếm và xếp hạng mẫu Q&A đã duyệt (`is_approved = true`).
     * =====================================================================
     *
     * @return list<array{id: int, category: ?string, source_type: string, question: string, answer: string, tags: list<string>, score: float}>
     */
    public function searchApproved(
        string $query,
        int $limit = 5,
        ?int $channelId = null,
        bool $incrementUsage = true,
    ): array {
        $trimmed = trim($query);
        $limit = max(1, min(10, $limit));

        if ($trimmed === '' || ! Schema::hasTable('inbox_qa_examples')) {
            return [];
        }

        /** @var Collection<int, InboxQaExample> $candidates */
        $candidates = InboxQaExample::query()
            ->approved()
            ->forChannel($channelId)
            ->orderByDesc('usage_count')
            ->orderByDesc('id')
            ->limit(250)
            ->get([
                'id',
                'inbox_channel_id',
                'source_type',
                'category',
                'customer_question',
                'staff_answer',
                'tags_json',
                'usage_count',
            ]);

        if ($candidates->isEmpty()) {
            return [];
        }

        $queryLower = mb_strtolower($trimmed, 'UTF-8');
        $queryAscii = Str::ascii($queryLower);
        $tokens = $this->tokenize($trimmed);

        $scored = [];
        foreach ($candidates as $example) {
            $score = $this->scoreExample($example, $queryLower, $queryAscii, $tokens);
            if ($score <= 0.0) {
                continue;
            }

            $scored[] = [
                'example' => $example,
                'score'   => $score,
            ];
        }

        if ($scored === []) {
            return [];
        }

        usort($scored, static function (array $a, array $b): int {
            $scoreCmp = $b['score'] <=> $a['score'];
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            $usageCmp = ((int) $b['example']->usage_count) <=> ((int) $a['example']->usage_count);
            if ($usageCmp !== 0) {
                return $usageCmp;
            }

            return ((int) $b['example']->id) <=> ((int) $a['example']->id);
        });

        $top = array_slice($scored, 0, $limit);
        $matchedIds = array_map(static fn (array $item): int => (int) $item['example']->id, $top);

        if ($incrementUsage && $matchedIds !== []) {
            InboxQaExample::query()
                ->whereIn('id', $matchedIds)
                ->increment('usage_count');
        }

        return array_map(static function (array $item): array {
            /** @var InboxQaExample $ex */
            $ex = $item['example'];
            $tags = is_array($ex->tags_json)
                ? array_values(array_filter(array_map(static fn ($t): string => trim((string) $t), $ex->tags_json)))
                : [];

            return [
                'id'          => (int) $ex->id,
                'category'    => $ex->category,
                'source_type' => (string) ($ex->source_type ?: QaExampleSourceType::Manual->value),
                'question'    => (string) $ex->customer_question,
                'answer'      => (string) $ex->staff_answer,
                'tags'        => $tags,
                'score'       => round((float) $item['score'], 2),
            ];
        }, $top);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Fallback tìm cặp hỏi-đáp từ hội thoại `won`/`resolved` (có ẩn danh PII).
     * =====================================================================
     *
     * @return list<array{conversation_id: int, outcome: string, question: string, answer: string}>
     */
    public function searchFallbackFromConversations(string $query, int $limit = 5): array
    {
        $trimmed = trim($query);
        $limit = max(1, min(10, $limit));
        if ($trimmed === '') {
            return [];
        }

        $tokens = $this->tokenize($trimmed);

        $conversations = InboxConversation::query()
            ->where(static function ($q): void {
                $q->where('outcome', ConversationOutcome::Won->value)
                    ->orWhere('status', ConversationStatus::Resolved->value);
            })
            ->whereHas('messages', static function ($mq) use ($trimmed, $tokens): void {
                $mq->where(static function ($sub) use ($trimmed, $tokens): void {
                    $sub->where('content', 'like', "%{$trimmed}%");
                    foreach (array_slice($tokens, 0, 5) as $token) {
                        $sub->orWhere('content', 'like', "%{$token}%");
                    }
                });
            })
            ->with([
                'contact',
                'messages' => static fn ($mq) => $mq->orderBy('id')->limit(10),
            ])
            ->orderByDesc('last_message_at')
            ->limit($limit)
            ->get();

        $examples = [];
        foreach ($conversations as $conv) {
            $inbound = $conv->messages->firstWhere('direction', MessageDirection::Inbound->value);
            $staffReply = $conv->messages->first(static fn ($m): bool => $m->direction === MessageDirection::Outbound->value
                && in_array($m->sender_type, [MessageSenderType::Staff->value, MessageSenderType::AiAuto->value], true)
                && trim((string) $m->content) !== '');

            if ($inbound !== null && $staffReply !== null) {
                $examples[] = [
                    'conversation_id' => (int) $conv->id,
                    'outcome'         => (string) $conv->outcome,
                    'question'        => $this->anonymizer->anonymize((string) $inbound->content, $conv->contact),
                    'answer'          => $this->anonymizer->anonymize((string) $staffReply->content, $conv->contact),
                ];
            }
        }

        return $examples;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới mẫu Q&A (mặc định tự động ẩn danh PII trước khi lưu DB).
     * =====================================================================
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createExample(
        array $attributes,
        ?InboxContact $contact = null,
        bool $anonymize = true,
    ): InboxQaExample {
        $question = trim((string) ($attributes['customer_question'] ?? ''));
        $answer = trim((string) ($attributes['staff_answer'] ?? ''));
        $aiOriginal = isset($attributes['ai_original_answer']) && $attributes['ai_original_answer'] !== null
            ? trim((string) $attributes['ai_original_answer'])
            : null;

        if ($anonymize) {
            $question = $this->anonymizer->anonymize($question, $contact);
            $answer = $this->anonymizer->anonymize($answer, $contact);
            if ($aiOriginal !== null && $aiOriginal !== '') {
                $aiOriginal = $this->anonymizer->anonymize($aiOriginal, $contact);
            }
        }

        $tags = $this->normalizeTags($attributes['tags_json'] ?? null);
        $isApproved = (bool) ($attributes['is_approved'] ?? false);

        return InboxQaExample::query()->create([
            'inbox_channel_id'       => $attributes['inbox_channel_id'] ?? null,
            'source_conversation_id' => $attributes['source_conversation_id'] ?? null,
            'source_message_id'      => $attributes['source_message_id'] ?? null,
            'source_type'            => (string) ($attributes['source_type'] ?? QaExampleSourceType::Manual->value),
            'category'               => isset($attributes['category']) && trim((string) $attributes['category']) !== ''
                ? Str::limit(trim((string) $attributes['category']), 80, '')
                : null,
            'customer_question'      => $question,
            'ai_original_answer'     => $aiOriginal !== '' ? $aiOriginal : null,
            'staff_answer'           => $answer,
            'tags_json'              => $tags !== [] ? $tags : null,
            'is_approved'            => $isApproved,
            'usage_count'            => max(0, (int) ($attributes['usage_count'] ?? 0)),
            'approved_by'            => $isApproved ? ($attributes['approved_by'] ?? null) : null,
            'approved_at'            => $isApproved ? ($attributes['approved_at'] ?? now()) : null,
        ]);
    }

    /**
     * CHỨC NĂNG: Lấy danh sách mẫu Q&A đã rút trích từ 1 hội thoại (phục vụ tab `AI Học`).
     * INPUT: int $conversationId, ?bool $approved. OUTPUT: Collection<int, InboxQaExample>.
     *
     * @return Collection<int, InboxQaExample>
     */
    public function forConversation(int $conversationId, ?bool $approved = null): Collection
    {
        $query = InboxQaExample::query()
            ->where('source_conversation_id', $conversationId)
            ->orderByDesc('id');

        if ($approved !== null) {
            $query->where('is_approved', $approved);
        }

        return $query->get();
    }

    /**
     * CHỨC NĂNG: Duyệt chính thức một mẫu Q&A để AI Agent sử dụng khi tư vấn.
     * INPUT: InboxQaExample $example, ?int $userId. OUTPUT: InboxQaExample.
     */
    public function approve(InboxQaExample $example, ?int $userId = null): InboxQaExample
    {
        $example->forceFill([
            'is_approved' => true,
            'approved_by' => $userId,
            'approved_at' => now(),
        ])->save();

        return $example->refresh();
    }

    /**
     * CHỨC NĂNG: Bỏ duyệt một mẫu Q&A (tạm rút khỏi kho tri thức Agent đang dùng).
     * INPUT: InboxQaExample $example. OUTPUT: InboxQaExample.
     */
    public function unapprove(InboxQaExample $example): InboxQaExample
    {
        $example->forceFill([
            'is_approved' => false,
            'approved_by' => null,
            'approved_at' => null,
        ])->save();

        return $example->refresh();
    }

    /**
     * CHỨC NĂNG: Tách chuỗi truy vấn thành danh sách từ khóa sạch (loại dấu câu & stopword).
     * INPUT: string $query. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function tokenize(string $query): array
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
     * CHỨC NĂNG: Chấm điểm mức độ khớp giữa truy vấn và 1 mẫu `InboxQaExample`.
     *
     * @param  list<string>  $tokens
     */
    protected function scoreExample(
        InboxQaExample $example,
        string $queryLower,
        string $queryAscii,
        array $tokens,
    ): float {
        $questionLower = mb_strtolower((string) $example->customer_question, 'UTF-8');
        $questionAscii = Str::ascii($questionLower);
        $answerLower = mb_strtolower((string) $example->staff_answer, 'UTF-8');
        $answerAscii = Str::ascii($answerLower);
        $categoryLower = mb_strtolower((string) ($example->category ?? ''), 'UTF-8');
        $categoryAscii = Str::ascii($categoryLower);

        $tagsText = is_array($example->tags_json)
            ? mb_strtolower(implode(' ', array_map(static fn ($t): string => (string) $t, $example->tags_json)), 'UTF-8')
            : '';
        $tagsAscii = Str::ascii($tagsText);

        $score = 0.0;

        // Điểm cộng lớn khi khớp nguyên cụm từ truy vấn.
        if (str_contains($questionLower, $queryLower)) {
            $score += 12.0;
        } elseif ($queryAscii !== '' && str_contains($questionAscii, $queryAscii)) {
            $score += 9.0;
        }

        if ($tagsText !== '' && str_contains($tagsText, $queryLower)) {
            $score += 10.0;
        } elseif ($categoryLower !== '' && str_contains($categoryLower, $queryLower)) {
            $score += 10.0;
        } elseif ($queryAscii !== '' && (($tagsAscii !== '' && str_contains($tagsAscii, $queryAscii)) || ($categoryAscii !== '' && str_contains($categoryAscii, $queryAscii)))) {
            $score += 8.0;
        }

        if (str_contains($answerLower, $queryLower)) {
            $score += 6.0;
        } elseif ($queryAscii !== '' && str_contains($answerAscii, $queryAscii)) {
            $score += 4.5;
        }

        // Chấm điểm từng từ khóa thành phần (tránh tìm hụt khi khách diễn đạt khác thứ tự từ).
        foreach ($tokens as $token) {
            $tokenAscii = Str::ascii($token);

            if (str_contains($questionLower, $token)) {
                $score += 4.0;
            } elseif ($tokenAscii !== '' && str_contains($questionAscii, $tokenAscii)) {
                $score += 3.0;
            }

            if (($tagsText !== '' && str_contains($tagsText, $token)) || ($categoryLower !== '' && str_contains($categoryLower, $token))) {
                $score += 3.5;
            } elseif ($tokenAscii !== '' && (($tagsAscii !== '' && str_contains($tagsAscii, $tokenAscii)) || ($categoryAscii !== '' && str_contains($categoryAscii, $tokenAscii)))) {
                $score += 2.5;
            }

            if (str_contains($answerLower, $token)) {
                $score += 2.0;
            } elseif ($tokenAscii !== '' && str_contains($answerAscii, $tokenAscii)) {
                $score += 1.5;
            }
        }

        return $score;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng `tags_json` về danh sách chuỗi sạch, không trùng lặp.
     *
     * @return list<string>
     */
    protected function normalizeTags(mixed $rawTags): array
    {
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
}
