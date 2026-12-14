<?php

namespace Modules\AiAgentStudio\Services\Knowledge;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Services\StudioPiiAnonymizer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chuẩn hóa payload, lọc domain/type và dựng bộ lọc
 * SQL LIKE cho `StudioKnowledgeRepository` (`StudioKnowledgePayloadHydrator`).
 * =====================================================================
 */
class StudioKnowledgePayloadHydrator
{
    public function __construct(
        protected readonly StudioPiiAnonymizer $anonymizer,
        protected readonly StudioKnowledgeScorer $scorer,
    ) {}

    /**
     * CHỨC NĂNG: Chuẩn hóa dữ liệu đầu vào trước khi ghi DB và tự ẩn danh PII.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $piiContext
     * @return array<string, mixed>
     */
    public function prepareAttributes(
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
            $payload['approved_at'] = $approved ? ($attributes['approved_at'] ?? now()) : null;
            if (! $approved && ! array_key_exists('approved_by', $payload)) {
                $payload['approved_by'] = null;
            }
        }

        return $payload;
    }

    /**
     * CHỨC NĂNG: Lọc tập `knowledge_domain` hợp lệ theo Enum hệ thống.
     *
     * @param  array<int, string>  $domains
     * @return list<string>
     */
    public function sanitizeDomains(array $domains): array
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
    public function sanitizeTypes(array $types): array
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
    public function applyKeywordLikeFilter(Builder $query, string $trimmed, string $queryAscii, array $tokens): void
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
