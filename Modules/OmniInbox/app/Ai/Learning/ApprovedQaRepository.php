<?php

namespace Modules\OmniInbox\Ai\Learning;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối Kho mẫu Hỏi–Đáp (`ApprovedQaRepository`)
 * cho OmniInbox — đọc/ghi trực tiếp trên Kho Tri thức chung `AiAgentStudio`
 * (`ai_agent_knowledge_items`) thông qua `StudioKnowledgeRepositoryContract`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - searchApproved()               : tra cứu qua `StudioKnowledgeRepositoryContract` theo domain mặc định.
 * - searchFallbackFromConversations(): fallback cặp hỏi-đáp ẩn danh PII từ hội thoại `won`/`resolved`.
 * - createExample()                : lưu Q&A đã ẩn danh PII vào `ai_agent_knowledge_items`.
 * - createKnowledgeForConversation(): alias rõ nghĩa cho API/UI Live Chat.
 * - forConversation() / forConversationKnowledge(): đọc danh sách tri thức thuộc 1 hội thoại.
 * - findKnowledgeOrExample()       : tìm mục tri thức theo ID trên `ai_agent_knowledge_items`.
 * - updateKnowledgeTarget()        : cập nhật câu hỏi/trả lời/category/tags/trạng thái duyệt.
 * - approve() / unapprove()        : bật/tắt `is_approved` qua Studio Repository.
 * - deleteKnowledgeTarget()        : xóa mục tri thức khỏi `ai_agent_knowledge_items`.
 * =====================================================================
 */
class ApprovedQaRepository
{
    public const SOURCE_MODULE = 'omni_inbox';

    /** @var list<string> */
    public const DEFAULT_SEARCH_DOMAINS = ['chung_toan_shop', 'chuyen_mon_tu_van'];

    public function __construct(
        protected readonly PiiAnonymizer $anonymizer,
        protected readonly ?StudioKnowledgeRepositoryContract $studioKnowledge = null,
    ) {}

    /**
     * CHỨC NĂNG: Tìm kiếm và xếp hạng mẫu tri thức đã duyệt từ `ai_agent_knowledge_items`.
     *
     * @param  array<int, string>|null  $domains
     * @return list<array{id: int, category: ?string, source_type: string, question: string, answer: string, tags: list<string>, score: float}>
     */
    public function searchApproved(
        string $query,
        int $limit = 5,
        ?int $channelId = null,
        bool $incrementUsage = true,
        ?array $domains = null,
    ): array {
        $trimmed = trim($query);
        $limit = max(1, min(10, $limit));

        if ($trimmed === '' || ! Schema::hasTable('ai_agent_knowledge_items')) {
            return [];
        }

        $targetDomains = $domains !== null && $domains !== []
            ? array_values($domains)
            : self::DEFAULT_SEARCH_DOMAINS;

        $items = $this->resolveStudioKnowledge()->searchForDomains(
            query: $trimmed,
            domains: $targetDomains,
            types: ['qa', 'guideline'],
            limit: $limit,
            channelScopeId: $channelId,
            incrementUsage: $incrementUsage,
        );

        return array_map(static fn (array $item): array => [
            'id'          => (int) $item['id'],
            'category'    => $item['category'],
            'source_type' => (string) ($item['source_type'] ?: QaExampleSourceType::Manual->value),
            'question'    => (string) $item['title_or_question'],
            'answer'      => (string) $item['content_or_answer'],
            'tags'        => is_array($item['tags'] ?? null) ? array_values($item['tags']) : [],
            'score'       => (float) $item['score'],
        ], $items);
    }

    /**
     * CHỨC NĂNG: Fallback tìm cặp hỏi-đáp từ hội thoại `won`/`resolved` (có ẩn danh PII).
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
     * CHỨC NĂNG: Lưu mẫu Q&A đã ẩn danh PII trực tiếp vào Kho Tri thức chung `ai_agent_knowledge_items`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createExample(
        array $attributes,
        ?InboxContact $contact = null,
        bool $anonymize = true,
    ): AiAgentKnowledgeItem {
        $normalized = $this->prepareCleanFields($attributes, $contact, $anonymize);
        $isApproved = (bool) ($attributes['is_approved'] ?? false);
        $sourceConvId = ! empty($attributes['source_conversation_id']) ? (int) $attributes['source_conversation_id'] : null;

        return $this->resolveStudioKnowledge()->upsertKnowledge([
            'knowledge_domain'  => (string) ($attributes['knowledge_domain'] ?? 'chung_toan_shop'),
            'knowledge_type'    => (string) ($attributes['knowledge_type'] ?? 'qa'),
            'source_type'       => (string) ($attributes['source_type'] ?? QaExampleSourceType::Manual->value),
            'category'          => $normalized['category'],
            'title_or_question' => $normalized['question'],
            'original_answer'   => $normalized['ai_original'],
            'content_or_answer' => $normalized['answer'],
            'tags_json'         => $normalized['tags'],
            'source_module'     => self::SOURCE_MODULE,
            'source_ref_type'   => $sourceConvId !== null ? 'inbox_conversation' : null,
            'source_ref_id'     => $sourceConvId,
            'channel_scope_id'  => ! empty($attributes['inbox_channel_id']) ? (int) $attributes['inbox_channel_id'] : null,
            'is_approved'       => $isApproved,
            'approved_by'       => $isApproved ? ($attributes['approved_by'] ?? null) : null,
            'approved_at'       => $isApproved ? ($attributes['approved_at'] ?? now()) : null,
        ], anonymize: false);
    }

    /**
     * CHỨC NĂNG: Tạo mới tri thức cho 1 hội thoại trên `ai_agent_knowledge_items`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createKnowledgeForConversation(
        array $attributes,
        ?InboxContact $contact = null,
        bool $anonymize = true,
    ): AiAgentKnowledgeItem {
        return $this->createExample($attributes, $contact, $anonymize);
    }

    /**
     * CHỨC NĂNG: Lấy danh sách tri thức thuộc 1 hội thoại từ `ai_agent_knowledge_items`.
     *
     * @return Collection<int, AiAgentKnowledgeItem>
     */
    public function forConversation(int $conversationId, ?bool $approved = null): Collection
    {
        return $this->forConversationKnowledge($conversationId, $approved);
    }

    /**
     * CHỨC NĂNG: Lấy danh sách tri thức thuộc 1 hội thoại từ `ai_agent_knowledge_items` cho UI tab AI Học.
     *
     * @return Collection<int, AiAgentKnowledgeItem>
     */
    public function forConversationKnowledge(int $conversationId, ?bool $approved = null): Collection
    {
        $items = $this->resolveStudioKnowledge()->forSourceRef(
            self::SOURCE_MODULE,
            'inbox_conversation',
            $conversationId,
        );

        if ($approved !== null) {
            return $items->filter(static fn (AiAgentKnowledgeItem $item): bool => (bool) $item->is_approved === $approved)->values();
        }

        return $items;
    }

    /**
     * CHỨC NĂNG: Tìm bản ghi tri thức theo ID trên `ai_agent_knowledge_items`.
     */
    public function findKnowledgeOrExample(int $id): ?AiAgentKnowledgeItem
    {
        return $this->resolveStudioKnowledge()->findById($id);
    }

    /**
     * CHỨC NĂNG: Cập nhật nội dung & trạng thái duyệt trên `ai_agent_knowledge_items`.
     *
     * @param  array<string, mixed>  $updates
     */
    public function updateKnowledgeTarget(
        AiAgentKnowledgeItem $target,
        array $updates,
        ?int $userId = null,
    ): AiAgentKnowledgeItem {
        $studioUpdates = [];

        if (array_key_exists('customer_question', $updates)) {
            $studioUpdates['title_or_question'] = trim((string) $updates['customer_question']);
        }

        if (array_key_exists('staff_answer', $updates)) {
            $studioUpdates['content_or_answer'] = trim((string) $updates['staff_answer']);
        }

        if (array_key_exists('category', $updates)) {
            $cat = trim((string) ($updates['category'] ?? ''));
            $studioUpdates['category'] = $cat !== '' ? Str::limit($cat, 80, '') : null;
        }

        if (array_key_exists('tags', $updates) || array_key_exists('tags_json', $updates)) {
            $studioUpdates['tags_json'] = $this->normalizeTags($updates['tags'] ?? $updates['tags_json'] ?? []);
        }

        if (array_key_exists('is_approved', $updates)) {
            $approved = (bool) $updates['is_approved'];
            $studioUpdates['is_approved'] = $approved;
            $studioUpdates['approved_by'] = $approved ? $userId : null;
            $studioUpdates['approved_at'] = $approved ? now() : null;
        }

        if ($studioUpdates === []) {
            return $target;
        }

        return $this->resolveStudioKnowledge()->updateById((int) $target->id, $studioUpdates, anonymize: false) ?? $target;
    }

    /**
     * CHỨC NĂNG: Duyệt mục tri thức trên `ai_agent_knowledge_items`.
     */
    public function approve(AiAgentKnowledgeItem $example, ?int $userId = null): AiAgentKnowledgeItem
    {
        return $this->resolveStudioKnowledge()->approve((int) $example->id, $userId) ?? $example->refresh();
    }

    /**
     * CHỨC NĂNG: Bỏ duyệt mục tri thức trên `ai_agent_knowledge_items`.
     */
    public function unapprove(AiAgentKnowledgeItem $example): AiAgentKnowledgeItem
    {
        return $this->resolveStudioKnowledge()->unapprove((int) $example->id) ?? $example->refresh();
    }

    /**
     * CHỨC NĂNG: Xóa mục tri thức khỏi `ai_agent_knowledge_items`.
     */
    public function deleteKnowledgeTarget(AiAgentKnowledgeItem $target): int
    {
        $id = (int) $target->id;
        $this->resolveStudioKnowledge()->deleteOrDisableById($id, hardDelete: true);

        return $id;
    }

    protected function resolveStudioKnowledge(): StudioKnowledgeRepositoryContract
    {
        return $this->studioKnowledge ?? app(StudioKnowledgeRepositoryContract::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{question: string, answer: string, ai_original: ?string, category: ?string, tags: list<string>}
     */
    protected function prepareCleanFields(array $attributes, ?InboxContact $contact, bool $anonymize): array
    {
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

        return [
            'question'    => $question,
            'answer'      => $answer,
            'ai_original' => $aiOriginal !== '' ? $aiOriginal : null,
            'category'    => isset($attributes['category']) && trim((string) $attributes['category']) !== ''
                ? Str::limit(trim((string) $attributes['category']), 80, '')
                : null,
            'tags'        => $this->normalizeTags($attributes['tags_json'] ?? ($attributes['tags'] ?? null)),
        ];
    }

    /**
     * @return list<string>
     */
    protected function tokenize(string $query): array
    {
        $lower = mb_strtolower(trim($query), 'UTF-8');
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower) ?? $lower;
        $parts = preg_split('/\s+/u', trim($clean)) ?: [];

        $stopwords = ['cho', 'em', 'anh', 'chị', 'chi', 'bạn', 'ban', 'mình', 'minh', 'shop', 'ơi', 'ạ', 'nhé', 'nha', 'có', 'không', 'là', 'được'];
        $tokens = [];
        foreach ($parts as $part) {
            if (mb_strlen($part, 'UTF-8') < 2 || in_array($part, $stopwords, true)) {
                continue;
            }
            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    /**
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
