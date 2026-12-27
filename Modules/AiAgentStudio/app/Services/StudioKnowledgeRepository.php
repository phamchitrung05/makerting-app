<?php

namespace Modules\AiAgentStudio\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiKnowledgeVariant;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgePayloadHydrator;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgeScorer;
use Modules\AiAgentStudio\Services\Learning\KnowledgeVectorSyncService;
use Throwable;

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
    protected readonly StudioKnowledgePayloadHydrator $hydrator;

    public function __construct(
        protected readonly StudioPiiAnonymizer $anonymizer,
        protected readonly StudioKnowledgeScorer $scorer,
        ?StudioKnowledgePayloadHydrator $hydrator = null,
        protected readonly ?VectorIndexContract $vectorIndex = null,
        protected readonly ?KnowledgeVectorSyncService $vectorSync = null,
    ) {
        $this->hydrator = $hydrator ?? new StudioKnowledgePayloadHydrator($anonymizer, $scorer);
    }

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
        $cleanDomains = $this->hydrator->sanitizeDomains($domains);
        $cleanTypes = $this->hydrator->sanitizeTypes($types);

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

        if (Schema::hasTable('ai_knowledge_variants')) {
            $baseQuery->with('variants');
        }

        // Lọc sơ bộ bằng SQL LIKE trong phạm vi domain để bảng lớn không bị cắt hụt tại limit(250).
        $candidates = (clone $baseQuery)
            ->tap(fn (Builder $q) => $this->hydrator->applyKeywordLikeFilter($q, $trimmed, $queryAscii, $tokens))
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

        // Hybrid Vector Search (bổ sung điểm ngữ nghĩa cosine từ câu hỏi & biến thể; tự fallback khi tắt/lỗi)
        $vectorScoresById = $this->resolveHybridVectorScores($trimmed, $cleanDomains, $channelScopeId, $limit * 3);
        if ($vectorScoresById !== []) {
            $missingIds = array_values(array_diff(array_keys($vectorScoresById), $candidates->pluck('id')->map(static fn ($v): int => (int) $v)->all()));
            if ($missingIds !== []) {
                $extra = (clone $baseQuery)->whereIn('id', $missingIds)->get();
                $candidates = $candidates->concat($extra);
            }
        }

        if ($candidates->isEmpty()) {
            return [];
        }

        $scored = [];
        foreach ($candidates as $item) {
            $score = $this->scorer->scoreItem($item, $queryLower, $queryAscii, $tokens);
            $vecSim = (float) ($vectorScoresById[(int) $item->id] ?? 0.0);
            if ($vecSim >= 0.55) {
                $score += $vecSim * 18.0;
            }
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
        $cleanDomains = $this->hydrator->sanitizeDomains($domains);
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
        $payload = $this->hydrator->prepareAttributes($attributes, $piiContext, $anonymize, isCreate: true);

        if (! empty($attributes['id'])) {
            $existing = AiAgentKnowledgeItem::query()->find((int) $attributes['id']);
            if ($existing !== null) {
                $existing->fill($payload);
                $existing->save();
                $fresh = $existing->refresh();
                $this->syncItemVectorSafely($fresh);

                return $fresh;
            }
        }

        $existingBySource = $this->findExistingForUpsert($attributes, $payload);
        if ($existingBySource !== null) {
            $existingBySource->fill($payload);
            $existingBySource->save();
            $fresh = $existingBySource->refresh();
            $this->syncItemVectorSafely($fresh);

            return $fresh;
        }

        $created = AiAgentKnowledgeItem::query()->create($payload);
        $this->syncItemVectorSafely($created);

        return $created;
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

        $payload = $this->hydrator->prepareAttributes($attributes, $piiContext, $anonymize, isCreate: false);
        $item->fill($payload);
        $item->save();
        $fresh = $item->refresh();
        $this->syncItemVectorSafely($fresh);

        return $fresh;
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
            $deleted = (bool) $item->delete();
            if ($deleted) {
                $this->deleteItemVectorSafely($id);
            }

            return $deleted;
        }

        $item->is_approved = false;
        $item->approved_by = null;
        $item->approved_at = null;
        $item->save();
        $this->deleteItemVectorSafely($id);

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
            $cleanDomains = $this->hydrator->sanitizeDomains($filters['domains']);
            if ($cleanDomains === []) {
                return [];
            }
            $query->forDomains($cleanDomains);
        }

        if (! empty($filters['type'])) {
            $types = is_array($filters['type']) ? $filters['type'] : [(string) $filters['type']];
            $cleanTypes = $this->hydrator->sanitizeTypes($types);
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
            $this->hydrator->applyKeywordLikeFilter($query, $search, Str::ascii(mb_strtolower($search, 'UTF-8')), $this->scorer->tokenize($search));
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

        $fresh = $item->refresh();
        $this->syncItemVectorSafely($fresh);

        return $fresh;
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

        $this->deleteItemVectorSafely((int) $item->id);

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
     * CHỨC NĂNG: Tra cứu điểm tương đồng vector ngữ nghĩa theo domain (tự fallback mảng rỗng nếu tắt/lỗi).
     *
     * @param  list<string>  $domains
     * @return array<int, float>
     */
    protected function resolveHybridVectorScores(string $query, array $domains, ?int $channelScopeId, int $topK): array
    {
        if ($this->vectorIndex === null || $this->vectorSync === null || ! $this->vectorSync->isEnabled()) {
            return [];
        }
        if (! Schema::hasTable('ai_learning_vectors')) {
            return [];
        }

        try {
            $embedded = $this->vectorSync->embedText($query, 'RETRIEVAL_QUERY');
            if ($embedded === null) {
                return [];
            }

            $hits = $this->vectorIndex->searchTopK(
                queryVector: $embedded['vector'],
                entityTypes: [AiLearningVector::TYPE_KNOWLEDGE_Q, AiLearningVector::TYPE_VARIANT],
                domains: $domains,
                channelScopeId: $channelScopeId,
                topK: max(5, min(30, $topK)),
                minScore: 0.55,
                profileKey: $embedded['profile_key'],
            );

            $scores = [];
            $variantIds = [];
            foreach ($hits as $hit) {
                if ($hit['entity_type'] === AiLearningVector::TYPE_KNOWLEDGE_Q) {
                    $id = (int) $hit['entity_id'];
                    $scores[$id] = max($scores[$id] ?? 0.0, (float) $hit['score']);
                } elseif ($hit['entity_type'] === AiLearningVector::TYPE_VARIANT) {
                    $variantIds[(int) $hit['entity_id']] = (float) $hit['score'];
                }
            }

            if ($variantIds !== [] && Schema::hasTable('ai_knowledge_variants')) {
                $variants = AiKnowledgeVariant::query()
                    ->whereIn('id', array_keys($variantIds))
                    ->get(['id', 'knowledge_item_id']);
                foreach ($variants as $v) {
                    $kid = (int) $v->knowledge_item_id;
                    $vScore = $variantIds[(int) $v->id] ?? 0.0;
                    $scores[$kid] = max($scores[$kid] ?? 0.0, $vScore);
                }
            }

            return $scores;
        } catch (Throwable) {
            return [];
        }
    }

    protected function syncItemVectorSafely(AiAgentKnowledgeItem $item): void
    {
        try {
            $this->vectorSync?->syncKnowledgeItem($item);
        } catch (Throwable) {
            // Không chặn thao tác lưu/duyệt khi dịch vụ vector tạm gián đoạn
        }
    }

    protected function deleteItemVectorSafely(int $id): void
    {
        try {
            $this->vectorSync?->deleteKnowledgeItemVectors($id);
        } catch (Throwable) {
            // Bỏ qua lỗi hạ tầng vector
        }
    }
}
