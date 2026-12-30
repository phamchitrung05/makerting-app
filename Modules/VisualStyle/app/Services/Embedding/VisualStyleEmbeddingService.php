<?php

namespace Modules\VisualStyle\Services\Embedding;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\VisualStyle\DTOs\StyleEmbeddingDocumentDto;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ quản lý chỉ mục Vector 8 DNA (`visual_style_embeddings`)
 * tách biệt hoàn toàn khỏi Q&A, tuân thủ phân tầng 1 chiều Tầng 2 (`VisualStyle`)
 * -> Tầng 1 (`CoreAiEmbeddingContract`) & Tầng 0 (`PythonEngineClientContract`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - isEnabled(): kiểm tra tính năng vector & gateway Embedding đang khả dụng.
 * - embedQueryText(): sinh vector cho chuỗi truy vấn tìm kiếm (dùng cho Task 2.2).
 * - syncStyle(): đồng bộ vector 8 DNA cho 1 Style (và các ảnh `library_shared` đã duyệt);
 *   tự xóa vector nếu Style ngừng hoạt động hoặc bị ẩn.
 * - syncReference(): đồng bộ vector cho 1 ảnh tham chiếu & cập nhật `indexed_at`;
 *   tự xóa ngay nếu ảnh bị thu hồi (`revoked`) hoặc hạ về `case_only`.
 * - handleReferencePermissionChanged(): xử lý ngay khi thu hồi/đổi quyền ảnh -> xóa vector
 *   ảnh & đồng bộ lại mọi Style liên quan.
 * - deleteForStyle() / deleteForReference(): xóa sạch vector khỏi chỉ mục & xóa `indexed_at`.
 * - searchTopK(): tìm Top-K vector tương đồng bằng Python NumPy (fallback PHP dot-product).
 * - syncAllActiveStyles(): tiện ích đồng bộ lại toàn bộ Style đang hoạt động.
 * =====================================================================
 */
class VisualStyleEmbeddingService
{
    public function __construct(
        private readonly VisualStyleEmbeddingTextBuilder $textBuilder,
        private readonly ?CoreAiEmbeddingContract $embeddingGateway = null,
        private readonly ?VisualStylePythonClient $pythonClient = null,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra chỉ mục vector Visual Style có đang bật và kết nối được `CoreAiEmbeddingContract`.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function isEnabled(): bool
    {
        return (bool) config('visualstyle.embedding.enabled', true)
            && $this->resolveEmbeddingGateway() !== null;
    }

    /**
     * CHỨC NĂNG: Sinh vector embedding cho câu truy vấn tìm Style (`RETRIEVAL_QUERY`).
     * INPUT : string $text. OUTPUT: ?array{vector: list<float>, profile_key: string}. SIDE EFFECT: gọi API Embedding.
     *
     * @return array{vector: list<float>, profile_key: string}|null
     */
    public function embedQueryText(string $text): ?array
    {
        return $this->embedSingleText($text, 'RETRIEVAL_QUERY');
    }

    /**
     * CHỨC NĂNG: Đồng bộ chỉ mục vector cho 1 `VisualStyle` (gọi tự động sau `publishDraft` / `rollbackToVersion`).
     *            Nếu Style không còn ở trạng thái `active` + `is_enabled` sẽ xóa vector khỏi chỉ mục tìm kiếm.
     * INPUT : VisualStyle $style, bool $includeReferences. OUTPUT: ?VisualStyleEmbedding. SIDE EFFECT: ghi/xóa DB.
     */
    public function syncStyle(VisualStyle $style, bool $includeReferences = true): ?VisualStyleEmbedding
    {
        if (! Schema::hasTable('visual_style_embeddings')) {
            return null;
        }
        if (! $style->is_enabled || ! in_array($style->status, [VisualStyleStatus::Active->value, VisualStyleStatus::Analyzed->value], true)) {
            $this->deleteForStyle((int) $style->id);

            return null;
        }

        $saved = $this->upsertDocument($this->textBuilder->buildForStyle($style));
        if ($includeReferences) {
            $style->loadMissing([
                'styleReferences' => static fn ($q) => $q->where('review_state', VisualStyleReference::REVIEW_APPROVED)->with(['reference.latestAnalysis']),
            ]);
            foreach ($style->styleReferences as $link) {
                $ref = $link->reference;
                if ($ref === null || $link->is_negative_example || $link->role === VisualReferenceRole::NegativeExample->value) {
                    continue;
                }
                $this->syncReference($ref, (int) $style->id, (string) $style->design_type);
            }
        }

        return $saved;
    }

    /**
     * CHỨC NĂNG: Đồng bộ vector cho 1 `VisualReference`; tự xóa ngay nếu ảnh bị thu hồi (`revoked`)
     *            hoặc không thuộc phạm vi chia sẻ thư viện (`usage_scope !== library_shared`).
     * INPUT : VisualReference $reference, ?int $primaryStyleId, ?string $designType.
     * OUTPUT: ?VisualStyleEmbedding. SIDE EFFECT: ghi/xóa DB.
     */
    public function syncReference(VisualReference $reference, ?int $primaryStyleId = null, ?string $designType = null): ?VisualStyleEmbedding
    {
        if (! Schema::hasTable('visual_style_embeddings')) {
            return null;
        }
        if ($reference->status === VisualReference::STATUS_REVOKED || $reference->usage_scope !== VisualReferenceUsageScope::LibraryShared->value) {
            $this->deleteForReference((int) $reference->id);
            $this->markReferenceIndexedAt((int) $reference->id, null, $reference, true);
            return null;
        }
        $reference->loadMissing('latestAnalysis');
        if ($reference->latestAnalysis === null || $reference->latestAnalysis->is_stale) {
            return null;
        }
        $saved = $this->upsertDocument($this->textBuilder->buildForReference($reference, $primaryStyleId, $designType));
        if ($saved !== null) {
            $this->markReferenceIndexedAt((int) $reference->id, now(), $reference);
        }
        return $saved;
    }

    /**
     * CHỨC NĂNG: Đồng bộ ngay khi quyền sử dụng ảnh bị thu hồi hoặc hạ về `case_only`:
     *            xóa vector ảnh tham chiếu và re-sync mọi Style đang liên kết để không giữ metadata cũ.
     * INPUT : VisualReference $reference. OUTPUT: int (số Style đã re-sync). SIDE EFFECT: xóa/cập nhật DB.
     */
    public function handleReferencePermissionChanged(VisualReference $reference): int
    {
        $this->syncReference($reference);

        $styleIds = VisualStyleReference::query()
            ->where('visual_reference_id', $reference->id)
            ->pluck('visual_style_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $resynced = 0;
        if ($styleIds !== []) {
            $styles = VisualStyle::query()->whereIn('id', $styleIds)->get();
            foreach ($styles as $style) {
                $this->syncStyle($style, includeReferences: false);
                $resynced++;
            }
        }

        return $resynced;
    }

    /**
     * CHỨC NĂNG: Xóa toàn bộ bản ghi chỉ mục vector cấp Style của `$styleId`.
     * INPUT : int $styleId. OUTPUT: int (số bản ghi đã xóa). SIDE EFFECT: xóa DB.
     */
    public function deleteForStyle(int $styleId): int
    {
        if (! Schema::hasTable('visual_style_embeddings')) {
            return 0;
        }

        return VisualStyleEmbedding::query()
            ->where('entity_type', VisualStyleEmbedding::TYPE_STYLE_DNA)
            ->where('entity_id', $styleId)
            ->delete();
    }

    /**
     * CHỨC NĂNG: Xóa toàn bộ bản ghi chỉ mục vector của 1 `VisualReference`.
     * INPUT : int $referenceId. OUTPUT: int (số bản ghi đã xóa). SIDE EFFECT: xóa DB.
     */
    public function deleteForReference(int $referenceId): int
    {
        if (! Schema::hasTable('visual_style_embeddings')) {
            return 0;
        }

        $deleted = VisualStyleEmbedding::query()->where('entity_type', VisualStyleEmbedding::TYPE_REFERENCE_DNA)->where('entity_id', $referenceId)->delete();
        $this->markReferenceIndexedAt($referenceId, null);
        return $deleted;
    }

    /**
     * CHỨC NĂNG: Cập nhật `indexed_at` không đổi `updated_at`/event và đồng bộ model (an toàn khi chưa migrate).
     */
    private function markReferenceIndexedAt(int $referenceId, ?CarbonInterface $indexedAt, ?VisualReference $model = null, bool $modelOnly = false): void
    {
        if (! Schema::hasTable('visual_references') || ! Schema::hasColumn('visual_references', 'indexed_at')) {
            return;
        }
        if (! $modelOnly) {
            DB::table('visual_references')->where('id', $referenceId)->update(['indexed_at' => $indexedAt?->toDateTimeString()]);
        }
        if ($model !== null) {
            $model->setAttribute('indexed_at', $indexedAt);
            $model->syncOriginalAttribute('indexed_at');
        }
    }

    /**
     * CHỨC NĂNG: Tìm Top-K bản ghi tương đồng cosine trong `visual_style_embeddings` (dùng cho Task 2.2 & chất liệu).
     *            Ưu tiên tính ma trận bằng Python NumPy qua `VisualStylePythonClient`, fallback PHP thuần.
     * INPUT : list<float> $queryVector, list<string> $entityTypes, ?string $designType, int $topK, float $minScore,
     *         ?string $profileKey, ?list<string> $ingredientCategories, bool $requireStyle.
     * OUTPUT: list<array<string, mixed>>. SIDE EFFECT: chỉ đọc DB & tùy chọn gọi HTTP Python.
     *
     * @param  list<float>  $queryVector
     * @param  list<string>  $entityTypes
     * @param  array<int, string>|null  $ingredientCategories
     * @return list<array{entity_type: string, entity_id: int, visual_style_id: ?int, visual_reference_id: ?int, design_type: ?string, score: float, metadata: array<string, mixed>}>
     */
    public function searchTopK(
        array $queryVector,
        array $entityTypes = [VisualStyleEmbedding::TYPE_STYLE_DNA],
        ?string $designType = null,
        int $topK = 10,
        float $minScore = 0.0,
        ?string $profileKey = null,
        ?array $ingredientCategories = null,
        bool $requireStyle = false,
    ): array {
        if ($queryVector === [] || $entityTypes === [] || ! Schema::hasTable('visual_style_embeddings')) {
            return [];
        }

        $dim = count($queryVector);
        $rows = VisualStyleEmbedding::query()
            ->forEntityTypes($entityTypes)->forDesignType($designType)->forProfile($profileKey)
            ->forIngredientCategories($ingredientCategories)->requireStyle($requireStyle)
            ->where('dimensions', $dim)->limit(3000)->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $candidates = [];
        $metaByKey = [];
        foreach ($rows as $row) {
            $vec = $row->unpackVector();
            if (count($vec) !== $dim) {
                continue;
            }
            $compositeId = "{$row->entity_type}:{$row->entity_id}";
            $candidates[] = ['id' => $compositeId, 'vector' => $vec];
            $metaByKey[$compositeId] = [
                'entity_type'         => (string) $row->entity_type,
                'entity_id'           => (int) $row->entity_id,
                'visual_style_id'     => $row->visual_style_id !== null ? (int) $row->visual_style_id : null,
                'visual_reference_id' => $row->visual_reference_id !== null ? (int) $row->visual_reference_id : null,
                'design_type'         => $row->design_type,
                'metadata'            => is_array($row->metadata_json) ? $row->metadata_json : [],
            ];
        }

        if ($candidates === []) {
            return [];
        }

        $matches = $this->pythonClient?->searchSimilarity($queryVector, $candidates, $topK, $minScore);
        if (is_array($matches)) {
            $out = [];
            foreach ($matches as $m) {
                $key = (string) ($m['id'] ?? '');
                if (isset($metaByKey[$key])) {
                    $out[] = array_merge($metaByKey[$key], ['score' => round((float) ($m['score'] ?? 0.0), 6)]);
                }
            }

            return $out;
        }

        return $this->searchInPhpFallback($queryVector, $candidates, $metaByKey, $topK, $minScore);
    }

    /**
     * CHỨC NĂNG: Đồng bộ chỉ mục vector cho toàn bộ các Visual Style đang hoạt động.
     * INPUT : không. OUTPUT: array{total: int, synced: int, skipped: int}. SIDE EFFECT: ghi DB.
     *
     * @return array{total: int, synced: int, skipped: int}
     */
    public function syncAllActiveStyles(): array
    {
        $styles = VisualStyle::query()->active()->get();
        $synced = 0;

        foreach ($styles as $style) {
            if ($this->syncStyle($style, includeReferences: true) !== null) {
                $synced++;
            }
        }

        return ['total' => $styles->count(), 'synced' => $synced, 'skipped' => $styles->count() - $synced];
    }

    /**
     * CHỨC NĂNG: Ghi hoặc cập nhật 1 `StyleEmbeddingDocumentDto` (bỏ qua gọi API nếu `content_hash` chưa đổi).
     * INPUT : StyleEmbeddingDocumentDto $doc. OUTPUT: ?VisualStyleEmbedding. SIDE EFFECT: gọi API Embedding & ghi DB.
     */
    private function upsertDocument(StyleEmbeddingDocumentDto $doc): ?VisualStyleEmbedding
    {
        if ($doc->isEmpty() || ! $this->isEnabled()) {
            return null;
        }

        $existing = VisualStyleEmbedding::query()
            ->where('entity_type', $doc->entityType)
            ->where('entity_id', $doc->entityId)
            ->where('content_hash', $doc->contentHash)
            ->first();

        if ($existing !== null) {
            $existing->update([
                'visual_style_id'      => $doc->visualStyleId,
                'visual_reference_id'  => $doc->visualReferenceId,
                'style_version_number' => $doc->styleVersionNumber,
                'design_type'          => $doc->designType,
                'indexed_text'         => $doc->indexedText,
                'metadata_json'        => $doc->metadata,
            ]);

            return $existing->fresh();
        }

        $embedded = $this->embedSingleText($doc->indexedText, 'RETRIEVAL_DOCUMENT');
        if ($embedded === null) {
            return null;
        }

        return VisualStyleEmbedding::query()->updateOrCreate(
            ['entity_type' => $doc->entityType, 'entity_id' => $doc->entityId, 'profile_key' => $embedded['profile_key']],
            [
                'visual_style_id'      => $doc->visualStyleId,
                'visual_reference_id'  => $doc->visualReferenceId,
                'style_version_number' => $doc->styleVersionNumber,
                'design_type'          => $doc->designType,
                'dimensions'           => count($embedded['vector']),
                'content_hash'         => $doc->contentHash,
                'indexed_text'         => $doc->indexedText,
                'metadata_json'        => $doc->metadata,
                'vector_blob'          => VisualStyleEmbedding::packVector($embedded['vector']),
            ],
        );
    }

    /**
     * CHỨC NĂNG: Gọi `CoreAiEmbeddingContract::embed()` an toàn (fail-safe trả null khi lỗi/chưa cấu hình).
     * INPUT : string $text, string $taskType. OUTPUT: ?array{vector: list<float>, profile_key: string}.
     *
     * @return array{vector: list<float>, profile_key: string}|null
     */
    private function embedSingleText(string $text, string $taskType): ?array
    {
        $clean = trim($text);
        $gateway = $this->resolveEmbeddingGateway();
        if ($clean === '' || $gateway === null || ! (bool) config('visualstyle.embedding.enabled', true)) {
            return null;
        }

        try {
            $dims = config('visualstyle.embedding.dimensions');
            $res = $gateway->embed(new AiEmbeddingRequest(
                texts: [$clean],
                dimensions: is_numeric($dims) && (int) $dims > 0 ? (int) $dims : null,
                taskType: $taskType,
                providerKey: trim((string) config('visualstyle.embedding.provider_key', '')) ?: null,
                modelId: trim((string) config('visualstyle.embedding.model_id', '')) ?: null,
                module: 'visual_style',
                operation: 'visual_style_dna_embed',
            ));

            $vec = $res->vectors[0] ?? [];
            if ($vec === []) {
                return null;
            }

            $profileKey = strtolower(trim($res->providerKey ?: 'auto'))
                . ':' . trim($res->modelId ?: 'default')
                . ':' . max(count($vec), (int) $res->dimensions);

            return ['vector' => $vec, 'profile_key' => $profileKey];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Lấy `CoreAiEmbeddingContract` từ DI hoặc container (null-safe).
     * INPUT : không. OUTPUT: ?CoreAiEmbeddingContract. SIDE EFFECT: không.
     */
    private function resolveEmbeddingGateway(): ?CoreAiEmbeddingContract
    {
        if ($this->embeddingGateway !== null) {
            return $this->embeddingGateway;
        }

        return (interface_exists(CoreAiEmbeddingContract::class) && app()->bound(CoreAiEmbeddingContract::class))
            ? app(CoreAiEmbeddingContract::class)
            : null;
    }

    /**
     * CHỨC NĂNG: Dự phòng tính cosine similarity bằng PHP thuần khi Python Engine tạm tắt.
     *
     * @param  list<float>  $queryVector
     * @param  list<array{id: string, vector: list<float>}>  $candidates
     * @param  array<string, array<string, mixed>>  $metaByKey
     * @return list<array<string, mixed>>
     */
    private function searchInPhpFallback(array $queryVector, array $candidates, array $metaByKey, int $topK, float $minScore): array
    {
        $qNorm = sqrt(array_sum(array_map(static fn (float $v): float => $v * $v, $queryVector)));
        if ($qNorm <= 0.0) {
            return [];
        }

        $scored = [];
        foreach ($candidates as $cand) {
            $vec = $cand['vector'];
            $cNorm = sqrt(array_sum(array_map(static fn (float $v): float => $v * $v, $vec)));
            if ($cNorm <= 0.0) {
                continue;
            }
            $dot = 0.0;
            foreach ($queryVector as $i => $qv) {
                $dot += $qv * $vec[$i];
            }
            $sim = $dot / ($qNorm * $cNorm);
            if ($sim >= $minScore && isset($metaByKey[$cand['id']])) {
                $scored[] = array_merge($metaByKey[$cand['id']], ['score' => round($sim, 6)]);
            }
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, max(1, $topK));
    }
}
