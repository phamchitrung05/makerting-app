<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\DB;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver chỉ mục vector PostgreSQL + `pgvector`
 * (`PgvectorVectorIndexService`) — Cổng chuyển đổi khi quy mô vượt ngưỡng
 * (~50.000 vector).
 * =====================================================================
 *
 * Thực thi cùng giao diện `VectorIndexContract` để bật/tắt bằng 1 biến
 * môi trường `AI_LEARNING_VECTOR_DRIVER=pgvector` mà KHÔNG sửa nghiệp vụ.
 * Nếu kết nối PostgreSQL tạm lỗi hoặc chưa dựng bảng -> tự fallback về
 * `DatabaseVectorIndexService` để không làm gián đoạn luồng chat Zalo.
 * =====================================================================
 */
class PgvectorVectorIndexService implements VectorIndexContract
{
    public function __construct(
        private readonly DatabaseVectorIndexService $fallback,
        private readonly string $connectionName = 'pgsql',
        private readonly string $tableName = 'ai_learning_pgvectors',
    ) {}

    public function upsert(
        string $entityType,
        int $entityId,
        array $vector,
        string $contentHash,
        ?string $knowledgeDomain = null,
        ?int $channelScopeId = null,
        string $profileKey = 'default',
    ): void {
        if ($vector === []) {
            return;
        }

        // Luôn đồng bộ bản ghi dự phòng để chuyển đổi 2 chiều không mất dữ liệu
        $this->fallback->upsert($entityType, $entityId, $vector, $contentHash, $knowledgeDomain, $channelScopeId, $profileKey);

        try {
            $conn = DB::connection($this->connectionName);
            $literal = $this->toPgVectorLiteral($vector);
            $now = now()->toDateTimeString();

            $conn->statement(
                "INSERT INTO {$this->tableName}
                    (entity_type, entity_id, profile_key, knowledge_domain, channel_scope_id, dimensions, content_hash, embedding, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?::vector, ?, ?)
                 ON CONFLICT (entity_type, entity_id, profile_key)
                 DO UPDATE SET
                    knowledge_domain = EXCLUDED.knowledge_domain,
                    channel_scope_id = EXCLUDED.channel_scope_id,
                    dimensions = EXCLUDED.dimensions,
                    content_hash = EXCLUDED.content_hash,
                    embedding = EXCLUDED.embedding,
                    updated_at = EXCLUDED.updated_at",
                [
                    $entityType,
                    $entityId,
                    $profileKey,
                    $knowledgeDomain,
                    $channelScopeId,
                    count($vector),
                    $contentHash,
                    $literal,
                    $now,
                    $now,
                ],
            );
        } catch (Throwable) {
            // Giữ fallback an toàn, không làm đứt luồng duyệt Q&A / nạp Episode
        }
    }

    public function deleteForEntity(array $entityTypes, int $entityId): void
    {
        $this->fallback->deleteForEntity($entityTypes, $entityId);

        if ($entityTypes === []) {
            return;
        }

        try {
            DB::connection($this->connectionName)
                ->table($this->tableName)
                ->whereIn('entity_type', $entityTypes)
                ->where('entity_id', $entityId)
                ->delete();
        } catch (Throwable) {
            // Bỏ qua lỗi kết nối pgvector phụ
        }
    }

    public function searchTopK(
        array $queryVector,
        array $entityTypes,
        ?array $domains = null,
        ?int $channelScopeId = null,
        int $topK = 10,
        float $minScore = 0.0,
        ?string $profileKey = null,
    ): array {
        if ($queryVector === [] || $entityTypes === []) {
            return [];
        }

        try {
            $conn = DB::connection($this->connectionName);
            $literal = $this->toPgVectorLiteral($queryVector);
            $dim = count($queryVector);

            $where = ['dimensions = ?'];
            $bindings = [$literal, $dim];

            $typePlaceholders = implode(',', array_fill(0, count($entityTypes), '?'));
            $where[] = "entity_type IN ({$typePlaceholders})";
            array_push($bindings, ...$entityTypes);

            if ($profileKey !== null && $profileKey !== '') {
                $where[] = 'profile_key = ?';
                $bindings[] = $profileKey;
            }
            if ($domains !== null && $domains !== []) {
                $domPlaceholders = implode(',', array_fill(0, count($domains), '?'));
                $where[] = "knowledge_domain IN ({$domPlaceholders})";
                array_push($bindings, ...$domains);
            }
            if ($channelScopeId !== null) {
                $where[] = '(channel_scope_id IS NULL OR channel_scope_id = ?)';
                $bindings[] = $channelScopeId;
            }

            $bindings[] = $literal;
            $bindings[] = max(1, min(100, $topK));

            $sql = sprintf(
                'SELECT entity_type, entity_id, knowledge_domain, channel_scope_id, (1 - (embedding <=> ?::vector)) AS score
                 FROM %s
                 WHERE %s
                 ORDER BY embedding <=> ?::vector ASC
                 LIMIT ?',
                $this->tableName,
                implode(' AND ', $where),
            );

            $rows = $conn->select($sql, $bindings);
            $out = [];
            foreach ($rows as $row) {
                $score = (float) ($row->score ?? 0.0);
                if ($score < $minScore) {
                    continue;
                }
                $out[] = [
                    'entity_type'      => (string) $row->entity_type,
                    'entity_id'        => (int) $row->entity_id,
                    'score'            => round($score, 6),
                    'knowledge_domain' => $row->knowledge_domain !== null ? (string) $row->knowledge_domain : null,
                    'channel_scope_id' => $row->channel_scope_id !== null ? (int) $row->channel_scope_id : null,
                ];
            }

            return $out;
        } catch (Throwable) {
            return $this->fallback->searchTopK(
                $queryVector,
                $entityTypes,
                $domains,
                $channelScopeId,
                $topK,
                $minScore,
                $profileKey,
            );
        }
    }

    /** @param list<float> $vector */
    private function toPgVectorLiteral(array $vector): string
    {
        $parts = array_map(static fn (float|int $v): string => sprintf('%.6F', (float) $v), $vector);

        return '[' . implode(',', $parts) . ']';
    }
}
