<?php

namespace Modules\AiAgentStudio\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng chỉ mục vector (`VectorIndexContract`) của
 * `AiAgentStudio` — tách biệt tầng lưu/tìm vector khỏi nghiệp vụ Q&A và
 * Tình huống để sau này có thể đổi driver sang PostgreSQL + pgvector mà
 * không phải sửa service nghiệp vụ.
 * =====================================================================
 */
interface VectorIndexContract
{
    /**
     * Lưu hoặc cập nhật vector cho 1 thực thể theo `(entity_type, entity_id, profile_key)`.
     *
     * @param  list<float>  $vector
     */
    public function upsert(
        string $entityType,
        int $entityId,
        array $vector,
        string $contentHash,
        ?string $knowledgeDomain = null,
        ?int $channelScopeId = null,
        string $profileKey = 'default',
    ): void;

    /**
     * Xóa toàn bộ vector của 1 thực thể.
     *
     * @param  list<string>  $entityTypes
     */
    public function deleteForEntity(array $entityTypes, int $entityId): void;

    /**
     * Tìm Top-K thực thể tương đồng nhất trong tập `entityTypes` & phạm vi domain được cấp.
     *
     * @param  list<float>  $queryVector
     * @param  list<string>  $entityTypes
     * @param  list<string>|null  $domains
     * @return list<array{entity_type: string, entity_id: int, score: float, knowledge_domain: ?string, channel_scope_id: ?int}>
     */
    public function searchTopK(
        array $queryVector,
        array $entityTypes,
        ?array $domains = null,
        ?int $channelScopeId = null,
        int $topK = 10,
        float $minScore = 0.0,
        ?string $profileKey = null,
    ): array;
}
