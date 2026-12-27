<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;
use Modules\AiAgentStudio\Models\AiKnowledgeVariant;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ đồng bộ & tạo vector Embedding cho Kho Tri thức,
 * Biến thể câu hỏi và Ứng viên Phòng chờ (`KnowledgeVectorSyncService`).
 * =====================================================================
 *
 * Nguyên tắc an toàn:
 * - Không bao giờ làm hỏng luồng chính (chat Zalo / duyệt Q&A) nếu chưa cấu
 *   hình model embedding hoặc provider đang lỗi — luôn trả null/bỏ qua êm.
 * - Dùng `content_hash` (SHA-256) để không gọi lại API Embedding khi văn bản
 *   không thay đổi.
 * =====================================================================
 */
class KnowledgeVectorSyncService
{
    public function __construct(
        private readonly VectorIndexContract $vectorIndex,
        private readonly ?CoreAiEmbeddingContract $embeddingGateway = null,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra tính năng Vector Search / Embedding có đang bật và khả dụng không.
     */
    public function isEnabled(): bool
    {
        return (bool) config('aiagentstudio.learning.vector_enabled', true)
            && $this->resolveEmbeddingGateway() !== null;
    }

    /**
     * CHỨC NĂNG: Tạo vector embedding cho 1 câu truy vấn hoặc văn bản ngắn.
     *
     * @return array{vector: list<float>, profile_key: string}|null
     */
    public function embedText(string $text, string $taskType = 'RETRIEVAL_QUERY'): ?array
    {
        $clean = trim($text);
        $gateway = $this->resolveEmbeddingGateway();
        if ($clean === '' || $gateway === null || ! (bool) config('aiagentstudio.learning.vector_enabled', true)) {
            return null;
        }

        try {
            $res = $gateway->embed(new AiEmbeddingRequest(
                texts: [$clean],
                dimensions: $this->configuredDimensions(),
                taskType: $taskType,
                providerKey: $this->configuredProviderKey(),
                modelId: $this->configuredModelId(),
                module: 'ai_agent_studio',
                operation: 'learning_embed',
            ));

            $vec = $res->vectors[0] ?? [];
            if ($vec === []) {
                return null;
            }

            return [
                'vector'      => $vec,
                'profile_key' => $this->buildProfileKey($res->providerKey, $res->modelId, $res->dimensions),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Đồng bộ vector cho 1 mục Tri thức chuẩn (câu hỏi + câu trả lời).
     */
    public function syncKnowledgeItem(AiAgentKnowledgeItem $item): void
    {
        if (! $item->is_approved) {
            $this->deleteKnowledgeItemVectors((int) $item->id);

            return;
        }

        $this->upsertTextVector(
            entityType: AiLearningVector::TYPE_KNOWLEDGE_Q,
            entityId: (int) $item->id,
            text: (string) $item->title_or_question,
            domain: (string) $item->knowledge_domain,
            channelScopeId: $item->channel_scope_id !== null ? (int) $item->channel_scope_id : null,
        );

        $this->upsertTextVector(
            entityType: AiLearningVector::TYPE_KNOWLEDGE_A,
            entityId: (int) $item->id,
            text: (string) $item->content_or_answer,
            domain: (string) $item->knowledge_domain,
            channelScopeId: $item->channel_scope_id !== null ? (int) $item->channel_scope_id : null,
        );
    }

    /**
     * CHỨC NĂNG: Đồng bộ vector cho 1 biến thể câu hỏi (`PARAPHRASE`).
     */
    public function syncVariant(AiKnowledgeVariant $variant, AiAgentKnowledgeItem $parent): void
    {
        $this->upsertTextVector(
            entityType: AiLearningVector::TYPE_VARIANT,
            entityId: (int) $variant->id,
            text: (string) $variant->question_variant,
            domain: (string) $parent->knowledge_domain,
            channelScopeId: $parent->channel_scope_id !== null ? (int) $parent->channel_scope_id : null,
        );
    }

    /**
     * CHỨC NĂNG: Đồng bộ vector cho 1 ứng viên Q&A trong Phòng chờ.
     */
    public function syncCandidate(AiKnowledgeCandidate $candidate): ?array
    {
        return $this->upsertTextVector(
            entityType: AiLearningVector::TYPE_CANDIDATE_Q,
            entityId: (int) $candidate->id,
            text: (string) ($candidate->normalized_question ?: $candidate->question),
            domain: (string) $candidate->knowledge_domain,
            channelScopeId: $candidate->channel_scope_id !== null ? (int) $candidate->channel_scope_id : null,
        );
    }

    /**
     * CHỨC NĂNG: Xóa toàn bộ vector liên quan đến 1 mục Tri thức chuẩn.
     */
    public function deleteKnowledgeItemVectors(int $knowledgeItemId): void
    {
        $this->vectorIndex->deleteForEntity([
            AiLearningVector::TYPE_KNOWLEDGE_Q,
            AiLearningVector::TYPE_KNOWLEDGE_A,
        ], $knowledgeItemId);
    }

    /**
     * CHỨC NĂNG: Xóa vector của 1 ứng viên khi đã xử lý xong (duyệt/từ chối/gộp).
     */
    public function deleteCandidateVectors(int $candidateId): void
    {
        $this->vectorIndex->deleteForEntity([AiLearningVector::TYPE_CANDIDATE_Q], $candidateId);
    }

    /**
     * @return array{vector: list<float>, profile_key: string}|null
     */
    private function upsertTextVector(
        string $entityType,
        int $entityId,
        string $text,
        ?string $domain,
        ?int $channelScopeId,
    ): ?array {
        $clean = trim($text);
        if ($clean === '' || ! Schema::hasTable('ai_learning_vectors')) {
            return null;
        }

        $hash = hash('sha256', $clean);
        $existing = AiLearningVector::query()
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('content_hash', $hash)
            ->first();

        if ($existing !== null) {
            return [
                'vector'      => $existing->unpackVector(),
                'profile_key' => (string) $existing->profile_key,
            ];
        }

        $embedded = $this->embedText($clean, 'RETRIEVAL_DOCUMENT');
        if ($embedded === null) {
            return null;
        }

        $this->vectorIndex->upsert(
            entityType: $entityType,
            entityId: $entityId,
            vector: $embedded['vector'],
            contentHash: $hash,
            knowledgeDomain: $domain,
            channelScopeId: $channelScopeId,
            profileKey: $embedded['profile_key'],
        );

        return $embedded;
    }

    private function resolveEmbeddingGateway(): ?CoreAiEmbeddingContract
    {
        if ($this->embeddingGateway !== null) {
            return $this->embeddingGateway;
        }

        if (! app()->bound(CoreAiEmbeddingContract::class)) {
            return null;
        }

        $resolved = app(CoreAiEmbeddingContract::class);

        return $resolved instanceof CoreAiEmbeddingContract ? $resolved : null;
    }

    private function configuredDimensions(): ?int
    {
        $dim = config('aiagentstudio.learning.embedding_dimensions');

        return is_numeric($dim) && (int) $dim > 0 ? (int) $dim : null;
    }

    private function configuredProviderKey(): ?string
    {
        $val = trim((string) config('aiagentstudio.learning.embedding_provider_key', ''));

        return $val !== '' ? $val : null;
    }

    private function configuredModelId(): ?string
    {
        $val = trim((string) config('aiagentstudio.learning.embedding_model_id', ''));

        return $val !== '' ? $val : null;
    }

    private function buildProfileKey(string $providerKey, string $modelId, int $dimensions): string
    {
        $raw = strtolower(trim("{$providerKey}:{$modelId}:{$dimensions}", ':'));

        return substr($raw !== '' ? $raw : 'default', 0, 80);
    }
}
