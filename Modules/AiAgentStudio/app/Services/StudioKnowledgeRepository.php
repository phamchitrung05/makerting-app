<?php

namespace Modules\AiAgentStudio\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgeScorer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kho quản lý & tra cứu Kho Tri thức chung
 * (`StudioKnowledgeRepository`) cho toàn bộ AI Agent thuộc `AiAgentStudio`.
 * =====================================================================
 *
 * Thực thi `StudioKnowledgeRepositoryContract` cho bảng `ai_agent_knowledge_items`:
 * - Khóa cứng phân vùng quyền bằng `WHERE knowledge_domain IN (...)` ở tầng SQL
 *   trước khi lọc từ khóa & chấm điểm PHP (không bao giờ lộ tri thức giữa các nhóm).
 * - Hỗ trợ lọc theo `knowledge_type` (`qa`, `guideline`, `rule`), `channel_scope_id`
 *   và ẩn danh PII qua `StudioPiiAnonymizer` khi lưu mới/cập nhật.
 * - Cung cấp CRUD gọn (`upsertKnowledge`, `updateById`, `deleteOrDisableById`,
 *   `listRecent`, `forSourceRef`, `approve`, `unapprove`) cho Lab & Admin UI.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - searchForDomains()    : lọc SQL theo domain/type + chấm điểm PHP & tăng `usage_count`.
 * - activeRulesForDomains(): trả về các `rule` đang hiệu lực theo domain.
 * - upsertKnowledge()     : tạo/cập nhật tri thức có kiểm tra domain, type và ẩn danh PII.
 * - updateById()          : cập nhật từng trường tri thức theo ID.
 * - deleteOrDisableById() : gỡ duyệt hoặc xóa cứng theo ID.
 * - listRecent()          : liệt kê danh sách tri thức gần đây phục vụ tra cứu/Lab.
 * - forSourceRef()        : lấy tri thức gắn với thực thể nguồn (`source_ref`).
 * - approve() / unapprove(): bật/tắt trạng thái `is_approved`.
 * - findById()            : tìm 1 bản ghi theo ID.
 * =====================================================================
 */
class StudioKnowledgeRepository implements StudioKnowledgeRepositoryContract
{
    public function __construct(
        protected readonly StudioPiiAnonymizer $anonymizer,
        protected readonly StudioKnowledgeScorer $scorer,
    ) {}

    /**
     * CHỨC NĂNG: Tra cứu và xếp hạng tri thức đã duyệt khóa cứng theo `knowledge_domain`.
     * INPUT: query, domains, types, limit, channelScopeId, incrementUsage.
     * OUTPUT: list<array<string, mixed>>.
     */
    public function searchForDomains(
        string $query,
        array $domains,
        array $types = ['qa', 'guideline'],
        int $limit = 5,
        ?int $channelScopeId = null,
        bool $incrementUsage = true,
    ): array {
        $trimmed = trim($query);
        $limit = max(1, min(20, $limit));
        $cleanDomains = $this->sanitizeDomains($domains);
        $cleanTypes = $this->sanitizeTypes($types);

        if ($trimmed === '' || $cleanDomains === [] || ! Schema::hasTable('ai_agent_knowledge_items')) {
            return [];
        }

        $tokens = $this->scorer->tokenize($trimmed);
        $queryLower = mb_strtolower($trimmed, 'UTF-8');
        $queryAscii = Str::ascii($queryLower);

        $baseQuery = AiAgentKnowledgeItem::query()
            ->approved()
            ->forDomains($cleanDomains)
            ->ofType($cleanTypes)
            ->forChannelScope($channelScopeId);

        // Lọc sơ bộ bằng SQL LIKE trong phạm vi domain để bảng lớn không bị cắt hụt tại limit(250).
        $candidates = (clone $baseQuery)
            ->tap(fn (Builder $q) => $this->applyKeywordLikeFilter($q, $trimmed, $queryAscii, $tokens))
            ->orderByDesc('usage_count')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        // Fallback an toàn cho trường hợp truy vấn không dấu trên collation phân biệt dấu/chữ đ.
        if ($candidates->isEmpty()) {
            $candidates = (clone $baseQuery)
                ->orderByDesc('usage_count')
                ->orderByDesc('id')
                ->limit(250)
                ->get();
        }

        if ($candidates->isEmpty()) {
            return [];
        }

        $scored = [];
        foreach ($candidates as $item) {
            $score = $this->scorer->scoreItem($item, $queryLower, $queryAscii, $tokens);
            if ($score <= 0.0) {
                continue;
            }

            if ($channelScopeId !== null && (int) $item->channel_scope_id === $channelScopeId) {
                $score += 2.0;
            }

            $scored[] = [
                'item'  => $item,
                'score' => $score,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];

            return $cmp !== 0 ? $cmp : ($b['item']->usage_count <=> $a['item']->usage_count);
        });

        $top = array_slice($scored, 0, $limit);
        if ($incrementUsage && $top !== []) {
            $ids = array_map(static fn (array $entry): int => (int) $entry['item']->id, $top);
            AiAgentKnowledgeItem::query()->whereIn('id', $ids)->increment('usage_count');
        }

        return array_map(
            fn (array $entry): array => $this->scorer->formatSearchResult($entry['item'], (float) $entry['score']),
            $top,
        );
    }

    /**
     * CHỨC NĂNG: Lấy danh sách các `rule` đã duyệt đang hiệu lực theo domain.
     * INPUT: domains, channelScopeId, limit. OUTPUT: list<array<string, mixed>>.
     */
    public function activeRulesForDomains(
        array $domains,
        ?int $channelScopeId = null,
        int $limit = 30,
    ): array {
        $cleanDomains = $this->sanitizeDomains($domains);
        $limit = max(1, min(100, $limit));

        if ($cleanDomains === [] || ! Schema::hasTable('ai_agent_knowledge_items')) {
            return [];
        }

        /** @var Collection<int, AiAgentKnowledgeItem> $rules */
        $rules = AiAgentKnowledgeItem::query()
            ->approved()
            ->forDomains($cleanDomains)
            ->ofType(KnowledgeType::Rule->value)
            ->forChannelScope($channelScopeId)
            ->orderByDesc('usage_count')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $rules->map(fn (AiAgentKnowledgeItem $item): array => $this->scorer->formatRuleResult($item))->all();
    }

    /**
     * CHỨC NĂNG: Lưu mới hoặc cập nhật mục tri thức (tự ẩn danh PII nếu `$anonymize = true`).
     * INPUT: $attributes, $piiContext, $anonymize. OUTPUT: AiAgentKnowledgeItem.
     */
    public function upsertKnowledge(
        array $attributes,
        array $piiContext = [],
        bool $anonymize = true,
    ): AiAgentKnowledgeItem {
        $payload = $this->prepareAttributes($attributes, $piiContext, $anonymize, isCreate: true);

        if (! empty($attributes['id'])) {
            $existing = AiAgentKnowledgeItem::query()->find((int) $attributes['id']);
            if ($existing !== null) {
                $existing->fill($payload);
                $existing->save();

                return $existing->refresh();
            }
        }

        $existingBySource = $this->findExistingForUpsert($attributes, $payload);
        if ($existingBySource !== null) {
            $existingBySource->fill($payload);
            $existingBySource->save();

            return $existingBySource->refresh();
        }

        return AiAgentKnowledgeItem::query()->create($payload);
    }

    /**
     * CHỨC NĂNG: Cập nhật một mục tri thức theo ID.
     * INPUT: int $id, array $attributes, array $piiContext, bool $anonymize.
     * OUTPUT: ?AiAgentKnowledgeItem.
     */
    public function updateById(
        int $id,
        array $attributes,
        array $piiContext = [],
        bool $anonymize = true,
    ): ?AiAgentKnowledgeItem {
        $item = AiAgentKnowledgeItem::query()->find($id);
        if ($item === null) {
            return null;
        }

        $payload = $this->prepareAttributes($attributes, $piiContext, $anonymize, isCreate: false);
        $item->fill($payload);
        $item->save();

        return $item->refresh();
    }

    /**
     * CHỨC NĂNG: Tắt duyệt (`is_approved = false`) hoặc xóa cứng mục tri thức theo ID.
     * INPUT: int $id, bool $hardDelete. OUTPUT: bool.
     */
    public function deleteOrDisableById(int $id, bool $hardDelete = false): bool
    {
        $item = AiAgentKnowledgeItem::query()->find($id);
        if ($item === null) {
            return false;
        }

        if ($hardDelete) {
            return (bool) $item->delete();
        }

        $item->is_approved = false;
        $item->approved_by = null;
        $item->approved_at = null;
        $item->save();

        return true;
    }

    /**
     * CHỨC NĂNG: Liệt kê các mục tri thức gần đây phục vụ tra cứu hoặc Admin UI.
     * INPUT: array $filters, int $limit. OUTPUT: list<array<string, mixed>>.
     */
    public function listRecent(array $filters = [], int $limit = 20): array
    {
        if (! Schema::hasTable('ai_agent_knowledge_items')) {
            return [];
        }

        $limit = max(1, min(100, $limit));
        $query = AiAgentKnowledgeItem::query();

        if (isset($filters['domains']) && is_array($filters['domains'])) {
            $cleanDomains = $this->sanitizeDomains($filters['domains']);
            if ($cleanDomains === []) {
                return [];
            }
            $query->forDomains($cleanDomains);
        }

        if (! empty($filters['type'])) {
            $types = is_array($filters['type']) ? $filters['type'] : [(string) $filters['type']];
            $cleanTypes = $this->sanitizeTypes($types);
            if ($cleanTypes !== []) {
                $query->ofType($cleanTypes);
            }
        }

        if (array_key_exists('is_approved', $filters) && $filters['is_approved'] !== null) {
            $query->where('is_approved', (bool) $filters['is_approved']);
        }

        if (! empty($filters['channel_scope_id'])) {
            $query->forChannelScope((int) $filters['channel_scope_id']);
        }

        if (! empty($filters['source_module'])) {
            $query->where('source_module', trim((string) $filters['source_module']));
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $this->applyKeywordLikeFilter($query, $search, Str::ascii(mb_strtolower($search, 'UTF-8')), $this->scorer->tokenize($search));
        }

        return $query
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AiAgentKnowledgeItem $item): array => [
                'id'                => (int) $item->id,
                'knowledge_domain'  => (string) $item->knowledge_domain,
                'knowledge_type'    => (string) $item->knowledge_type,
                'source_type'       => (string) $item->source_type,
                'category'          => $item->category,
                'title_or_question' => (string) $item->title_or_question,
                'condition_text'    => $item->condition_text,
                'content_or_answer' => (string) $item->content_or_answer,
                'tags'              => $item->normalizedTags(),
                'channel_scope_id'  => $item->channel_scope_id !== null ? (int) $item->channel_scope_id : null,
                'is_approved'       => (bool) $item->is_approved,
                'usage_count'       => (int) $item->usage_count,
                'source_module'     => $item->source_module,
                'source_ref_type'   => $item->source_ref_type,
                'source_ref_id'     => $item->source_ref_id !== null ? (int) $item->source_ref_id : null,
                'updated_at'        => $item->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * CHỨC NĂNG: Lấy danh sách mục tri thức liên kết với một đối tượng nguồn cụ thể.
     * INPUT: sourceModule, sourceRefType, sourceRefId. OUTPUT: Collection<int, AiAgentKnowledgeItem>.
     */
    public function forSourceRef(string $sourceModule, string $sourceRefType, int $sourceRefId): Collection
    {
        if (! Schema::hasTable('ai_agent_knowledge_items')) {
            return new Collection();
        }

        return AiAgentKnowledgeItem::query()
            ->forSourceRef($sourceModule, $sourceRefType, $sourceRefId)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * CHỨC NĂNG: Phê duyệt mục tri thức.
     * INPUT: int $id, ?int $userId. OUTPUT: ?AiAgentKnowledgeItem.
     */
    public function approve(int $id, ?int $userId = null): ?AiAgentKnowledgeItem
    {
        $item = AiAgentKnowledgeItem::query()->find($id);
        if ($item === null) {
            return null;
        }

        $item->is_approved = true;
        $item->approved_by = $userId;
        $item->approved_at = now();
        $item->save();

        return $item->refresh();
    }

    /**
     * CHỨC NĂNG: Gỡ duyệt mục tri thức.
     * INPUT: int $id. OUTPUT: ?AiAgentKnowledgeItem.
     */
    public function unapprove(int $id): ?AiAgentKnowledgeItem
    {
        $item = AiAgentKnowledgeItem::query()->find($id);
        if ($item === null) {
            return null;
        }

        $item->is_approved = false;
        $item->approved_by = null;
        $item->approved_at = null;
        $item->save();

        return $item->refresh();
    }

    /**
     * CHỨC NĂNG: Tìm một mục tri thức theo ID.
     * INPUT: int $id. OUTPUT: ?AiAgentKnowledgeItem.
     */
    public function findById(int $id): ?AiAgentKnowledgeItem
    {
        return AiAgentKnowledgeItem::query()->find($id);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa dữ liệu đầu vào trước khi ghi DB và tự ẩn danh PII.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $piiContext
     * @return array<string, mixed>
     */
    protected function prepareAttributes(
        array $attributes,
        array $piiContext,
        bool $anonymize,
        bool $isCreate,
    ): array {
        $payload = [];

        if ($isCreate || array_key_exists('knowledge_domain', $attributes)) {
            $domain = KnowledgeDomain::tryFrom((string) ($attributes['knowledge_domain'] ?? ''))
                ?? KnowledgeDomain::ChungToanShop;
            $payload['knowledge_domain'] = $domain->value;
        }

        if ($isCreate || array_key_exists('knowledge_type', $attributes)) {
            $type = KnowledgeType::tryFrom((string) ($attributes['knowledge_type'] ?? ''))
                ?? KnowledgeType::Qa;
            $payload['knowledge_type'] = $type->value;
        }

        if ($isCreate || array_key_exists('source_type', $attributes)) {
            $sourceType = KnowledgeSourceType::tryFrom((string) ($attributes['source_type'] ?? ''))
                ?? KnowledgeSourceType::Manual;
            $payload['source_type'] = $sourceType->value;
        }

        foreach (['title_or_question', 'condition_text', 'original_answer', 'content_or_answer'] as $textField) {
            if (! $isCreate && ! array_key_exists($textField, $attributes)) {
                continue;
            }

            $raw = $attributes[$textField] ?? null;
            if ($raw === null) {
                $payload[$textField] = in_array($textField, ['title_or_question', 'content_or_answer'], true) ? '' : null;
                continue;
            }

            $trimmed = trim((string) $raw);
            if ($trimmed === '' && ! in_array($textField, ['title_or_question', 'content_or_answer'], true)) {
                $payload[$textField] = null;
                continue;
            }

            $payload[$textField] = $anonymize && $trimmed !== ''
                ? $this->anonymizer->anonymize($trimmed, $piiContext)
                : $trimmed;
        }

        if (array_key_exists('category', $attributes)) {
            $category = trim((string) ($attributes['category'] ?? ''));
            $payload['category'] = $category !== '' ? Str::limit($category, 100, '') : null;
        }

        if (array_key_exists('tags_json', $attributes) || array_key_exists('tags', $attributes)) {
            $payload['tags_json'] = $this->scorer->normalizeTags($attributes['tags_json'] ?? $attributes['tags'] ?? []);
        }

        foreach (['source_module', 'source_ref_type'] as $strMeta) {
            if (array_key_exists($strMeta, $attributes)) {
                $val = trim((string) ($attributes[$strMeta] ?? ''));
                $payload[$strMeta] = $val !== '' ? $val : null;
            }
        }

        foreach (['source_ref_id', 'channel_scope_id', 'approved_by', 'created_by'] as $intMeta) {
            if (array_key_exists($intMeta, $attributes)) {
                $payload[$intMeta] = $attributes[$intMeta] !== null ? (int) $attributes[$intMeta] : null;
            }
        }

        if ($isCreate || array_key_exists('is_approved', $attributes)) {
            $approved = (bool) ($attributes['is_approved'] ?? false);
            $payload['is_approved'] = $approved;
            $payload['approved_at'] = $approved
                ? ($attributes['approved_at'] ?? now())
                : null;
            if (! $approved && ! array_key_exists('approved_by', $payload)) {
                $payload['approved_by'] = null;
            }
        }

        return $payload;
    }

    /**
     * CHỨC NĂNG: Tìm bản ghi trùng để upsert theo `source_ref` hoặc cặp `(domain, type, title)`.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $payload
     */
    protected function findExistingForUpsert(array $attributes, array $payload): ?AiAgentKnowledgeItem
    {
        if (
            ! empty($attributes['upsert_by_source_ref'])
            && ! empty($payload['source_module'])
            && ! empty($payload['source_ref_type'])
            && ! empty($payload['source_ref_id'])
        ) {
            return AiAgentKnowledgeItem::query()
                ->where('source_module', $payload['source_module'])
                ->where('source_ref_type', $payload['source_ref_type'])
                ->where('source_ref_id', (int) $payload['source_ref_id'])
                ->where('knowledge_domain', $payload['knowledge_domain'])
                ->where('knowledge_type', $payload['knowledge_type'])
                ->first();
        }

        if (! empty($attributes['deduplicate_by_title']) && ! empty($payload['title_or_question'])) {
            $query = AiAgentKnowledgeItem::query()
                ->where('knowledge_domain', $payload['knowledge_domain'])
                ->where('knowledge_type', $payload['knowledge_type'])
                ->where('title_or_question', $payload['title_or_question']);

            if (array_key_exists('channel_scope_id', $payload) && $payload['channel_scope_id'] !== null) {
                $query->where('channel_scope_id', $payload['channel_scope_id']);
            } else {
                $query->whereNull('channel_scope_id');
            }

            return $query->first();
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Lọc tập `knowledge_domain` hợp lệ theo Enum hệ thống.
     *
     * @param  array<int, string>  $domains
     * @return list<string>
     */
    protected function sanitizeDomains(array $domains): array
    {
        $valid = KnowledgeDomain::values();
        $clean = [];
        foreach ($domains as $domain) {
            $val = trim((string) $domain);
            if ($val !== '' && in_array($val, $valid, true)) {
                $clean[] = $val;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * CHỨC NĂNG: Lọc tập `knowledge_type` hợp lệ theo Enum hệ thống.
     *
     * @param  array<int, string>  $types
     * @return list<string>
     */
    protected function sanitizeTypes(array $types): array
    {
        $valid = KnowledgeType::values();
        $clean = [];
        foreach ($types as $type) {
            $val = trim((string) $type);
            if ($val !== '' && in_array($val, $valid, true)) {
                $clean[] = $val;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * CHỨC NĂNG: Áp dụng bộ lọc SQL LIKE sơ bộ theo cụm từ và tối đa 5 token.
     *
     * @param  list<string>  $tokens
     */
    protected function applyKeywordLikeFilter(Builder $query, string $trimmed, string $queryAscii, array $tokens): void
    {
        $patterns = array_values(array_unique(array_filter(array_merge(
            [$trimmed, $queryAscii],
            array_slice($tokens, 0, 5),
        ), static fn (string $v): bool => $v !== '')));

        if ($patterns === []) {
            return;
        }

        $query->where(static function (Builder $outer) use ($patterns): void {
            foreach ($patterns as $pattern) {
                $like = '%' . $pattern . '%';
                $outer->orWhere('title_or_question', 'like', $like)
                    ->orWhere('condition_text', 'like', $like)
                    ->orWhere('content_or_answer', 'like', $like)
                    ->orWhere('category', 'like', $like)
                    ->orWhere('tags_json', 'like', $like);
            }
        });
    }
}
