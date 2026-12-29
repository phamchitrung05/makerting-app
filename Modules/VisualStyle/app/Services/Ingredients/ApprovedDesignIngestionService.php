<?php

namespace Modules\VisualStyle\Services\Ingredients;

use InvalidArgumentException;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Modules\VisualStyle\Services\VisualStyleCrudService;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ Nạp Mẫu Thiết Kế Khách Đã Chốt vào Kho Chất
 * liệu & nuôi xương sống Visual Styles nội bộ (`ApprovedDesignIngestionService`).
 * =====================================================================
 *
 * Bảo đảm 4 chốt chặn an toàn thực chiến tại xưởng Malibu Print (Task 2.2):
 * 1. Đọc file qua `MediaUsageServiceContract::openReadStream()` (không chọc
 *    cứng `storage_path` chéo module).
 * 2. Đo CIE Lab + lọc trùng `SHA-256` & `pHash/dHash` qua Python Engine để
 *    chặn nạp lặp 1 mẫu tem bán cho nhiều khách chỉ đổi SĐT/tên quán.
 * 3. Khóa cứng bảo mật thương hiệu khách cũ: `source_type = approved_order`,
 *    `allow_image_gen_ref = false`, gột sạch 100% tên quán/logo/SĐT qua
 *    `content_exclusions` trước khi lập chỉ mục hoặc tạo Style nháp.
 * 4. Tự động đối chiếu với kho `VisualStyle` hiện có:
 *    - Nếu tương đồng `>= 0.82`: gợi ý gắn bổ sung (`overall`) vào Style đó.
 *    - Nếu là phong cách mới: hỗ trợ 1 chạm tạo `VisualStyle` nháp (`draft`)
 *      điền sẵn 8 DNA sạch.
 */
class ApprovedDesignIngestionService
{
    /** @var list<string> Các nhóm từ khóa riêng của khách cũ bắt buộc gột sạch. */
    private const EXCLUSION_BUCKETS = [
        'brand_names',
        'product_names',
        'contact_info',
        'characters_or_mascots',
        'sample_text',
    ];

    public function __construct(
        private readonly MediaUsageServiceContract $media,
        private readonly VisualStylePythonClient $pythonClient,
        private readonly VisualReferenceService $referenceService,
        private readonly VisualStyleAnalyzerService $analyzerService,
        private readonly VisualStyleMatchService $matchService,
        private readonly VisualStyleCrudService $crudService,
        private readonly VisualStyleEmbeddingService $embeddingService,
        private readonly ?TaskTrackerContract $taskTracker = null,
    ) {}

    /**
     * CHỨC NĂNG: Nạp 1 file thiết kế 2D khách đã chốt vào ngăn `full_design`,
     * lọc trùng pHash, khóa `allow_image_gen_ref = false`, giải mã 8 DNA V2
     * và đề xuất gắn Style cũ hoặc tạo Style nháp mới.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function ingestApprovedDesign(array $data, ?int $userId = null): array
    {
        $mediaAssetId = isset($data['media_asset_id']) ? (int) $data['media_asset_id'] : 0;
        if ($mediaAssetId <= 0) {
            throw new InvalidArgumentException('Thiếu media_asset_id hợp lệ để nạp mẫu thiết kế đã chốt.');
        }

        $designType = in_array((string) ($data['design_type'] ?? ''), VisualDesignType::values(), true)
            ? (string) $data['design_type']
            : VisualDesignType::PrintLabel->value;

        $cropRect = $this->referenceService->normalizeCropRect($data['crop_rect'] ?? $data['crop_rect_json'] ?? null);
        $maxHamming = isset($data['max_hamming_distance']) ? max(0, min(16, (int) $data['max_hamming_distance'])) : 4;
        $similarityThreshold = isset($data['similarity_threshold'])
            ? max(0.3, min(0.99, (float) $data['similarity_threshold']))
            : 0.82;
        $force = (bool) ($data['force'] ?? false);
        $analyzeSync = array_key_exists('analyze_sync', $data) ? (bool) $data['analyze_sync'] : true;

        $binary = $this->readMediaBinary($mediaAssetId);
        $fallbackSha256 = hash('sha256', $binary);
        $pythonMetrics = $this->pythonClient->analyzeImageBase64(base64_encode($binary), $cropRect, 6);

        $hashes = [
            'sha256' => is_string($pythonMetrics['sha256'] ?? null) && $pythonMetrics['sha256'] !== ''
                ? $pythonMetrics['sha256']
                : $fallbackSha256,
            'phash'  => is_string($pythonMetrics['phash'] ?? null) ? $pythonMetrics['phash'] : null,
            'dhash'  => is_string($pythonMetrics['dhash'] ?? null) ? $pythonMetrics['dhash'] : null,
        ];

        $dupCheck = $this->checkExistingDuplicates($hashes, $maxHamming);
        $topDup = $dupCheck['exact_duplicates'][0] ?? $dupCheck['near_duplicates'][0] ?? null;

        if (! $force && $topDup !== null) {
            $existingRef = VisualReference::query()
                ->with(['mediaAsset', 'latestAnalysis'])
                ->find((int) $topDup['id']);

            return [
                'status'              => 'duplicate_skipped',
                'duplicate_type'      => $dupCheck['exact_duplicates'] !== [] ? 'exact' : 'near_phash',
                'duplicate_of_id'     => (int) $topDup['id'],
                'duplicate_match'     => $topDup,
                'reference'           => $existingRef,
                'recommendation'      => null,
                'created_draft_style' => null,
                'attached_link'       => null,
                'task_run_id'         => null,
            ];
        }

        $familyKey = null;
        if ($topDup !== null) {
            $dupRef = VisualReference::query()->find((int) $topDup['id']);
            $familyKey = $dupRef?->duplicate_family_key ?: ('family_ref_' . (int) $topDup['id']);
        }

        // Khóa cứng allow_image_gen_ref = false & source_type = approved_order
        $reference = $this->referenceService->createReference([
            'media_asset_id'       => $mediaAssetId,
            'title'                => $data['title'] ?? null,
            'ingredient_category'  => VisualIngredientCategory::FullDesign->value,
            'source_type'          => VisualReferenceSource::ApprovedOrder->value,
            'order_id'             => isset($data['order_id']) ? (int) $data['order_id'] : null,
            'source_note'          => $data['source_note'] ?? null,
            'tags'                 => $data['tags'] ?? $data['tags_json'] ?? null,
            'usage_scope'          => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref'  => false,
            'crop_rect'            => $cropRect,
            'sha256'               => $hashes['sha256'],
            'phash'                => $hashes['phash'],
            'dhash'                => $hashes['dhash'],
            'duplicate_family_key' => $data['duplicate_family_key'] ?? $familyKey,
            'python_metrics_json'  => $pythonMetrics,
            'status'               => $analyzeSync ? VisualReference::STATUS_ANALYZING : VisualReference::STATUS_PENDING,
        ], $userId);

        if (! $analyzeSync) {
            $taskRunId = $this->dispatchQueuedAnalysis($reference, $designType, $userId);

            return [
                'status'              => 'queued_analysis',
                'duplicate_type'      => null,
                'duplicate_of_id'     => null,
                'duplicate_match'     => null,
                'reference'           => $reference->fresh(['mediaAsset', 'latestAnalysis']),
                'recommendation'      => null,
                'created_draft_style' => null,
                'attached_link'       => null,
                'task_run_id'         => $taskRunId,
            ];
        }

        $this->analyzerService->analyzeReferenceV2($reference, $designType, null, $userId);
        $reference = $reference->fresh(['mediaAsset', 'latestAnalysis']) ?? $reference;
        $this->embeddingService->syncReference($reference, null, $designType);

        $recommendation = $this->evaluateStyleRecommendation($reference, $designType, $similarityThreshold, $userId);
        $attachedLink = null;
        $createdDraft = null;

        if (
            $recommendation['action'] === 'attach_existing_style'
            && (bool) ($data['auto_attach_matched_style'] ?? false)
            && ! empty($recommendation['recommended_style_id'])
        ) {
            $targetStyle = VisualStyle::query()->find((int) $recommendation['recommended_style_id']);
            if ($targetStyle !== null) {
                $attachedLink = $this->referenceService->attachToStyle($targetStyle, $reference, [
                    'role'         => VisualReferenceRole::Overall->value,
                    'review_state' => VisualStyleReference::REVIEW_PENDING,
                    'note'         => 'Tự động gợi ý gắn từ mẫu khách đã chốt #' . $reference->id,
                ], $userId);
            }
        } elseif (
            $recommendation['action'] === 'create_draft_style'
            && (bool) ($data['auto_create_draft_style'] ?? false)
        ) {
            $createdDraft = $this->createDraftStyleFromReference($reference, [
                'name'        => $data['draft_style_name'] ?? null,
                'design_type' => $designType,
            ], $userId);
        }

        return [
            'status'              => 'ingested',
            'duplicate_type'      => null,
            'duplicate_of_id'     => null,
            'duplicate_match'     => null,
            'reference'           => $reference,
            'recommendation'      => $recommendation,
            'created_draft_style' => $createdDraft,
            'attached_link'       => $attachedLink,
            'task_run_id'         => null,
        ];
    }

    /**
     * CHỨC NĂNG: Tạo 1 hồ sơ `VisualStyle` Nháp (`status = draft`, `is_enabled = false`)
     * điền sẵn 8 DNA đã gột sạch 100% tên quán, SĐT, email, logo riêng của khách cũ,
     * đồng thời gắn sẵn `$reference` làm nguồn tham chiếu `overall`.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function createDraftStyleFromReference(
        VisualReference $reference,
        array $overrides = [],
        ?int $userId = null,
    ): VisualStyle {
        $reference->loadMissing('latestAnalysis');
        $analysis = $reference->latestAnalysis;
        if ($analysis === null || ! is_array($analysis->raw_dna_json) || $analysis->raw_dna_json === []) {
            throw new InvalidArgumentException(
                "Mẫu tham chiếu #{$reference->id} chưa có kết quả giải mã 8 DNA V2 để tạo Visual Style nháp.",
            );
        }

        // Luôn bảo đảm nguồn mẫu khách đã chốt không bật cờ đính kèm ảnh trực tiếp
        if ($reference->source_type === VisualReferenceSource::ApprovedOrder->value && $reference->allow_image_gen_ref) {
            $reference->update(['allow_image_gen_ref' => false]);
        }

        $rawDna = $analysis->raw_dna_json;
        $designType = in_array((string) ($overrides['design_type'] ?? $rawDna['design_type'] ?? ''), VisualDesignType::values(), true)
            ? (string) ($overrides['design_type'] ?? $rawDna['design_type'])
            : VisualDesignType::PrintLabel->value;

        $excludedTerms = $this->collectExcludedTerms(
            $rawDna['content_exclusions'] ?? $analysis->content_exclusions_json ?? [],
        );

        $cleanDna = VisualStyleDnaDefinition::normalizeDnaV2($rawDna, $designType);
        $cleanDna['style_summary'] = $this->scrubCustomerIdentifiers((string) ($cleanDna['style_summary'] ?? ''), $excludedTerms);
        $cleanDna['style_constraints'] = $this->scrubCustomerIdentifiers((string) ($cleanDna['style_constraints'] ?? ''), $excludedTerms);

        $rawName = trim((string) ($overrides['name'] ?? ''));
        $cleanName = $rawName !== '' ? $this->scrubCustomerIdentifiers($rawName, $excludedTerms) : '';
        if ($cleanName === '') {
            $cleanName = "Style nháp từ mẫu chốt #{$reference->id}";
        }

        $rawDescription = trim((string) ($overrides['description'] ?? $cleanDna['style_summary'] ?? ''));
        $cleanDescription = $this->scrubCustomerIdentifiers($rawDescription, $excludedTerms);

        $cleanCategories = $this->scrubStringList(
            is_array($cleanDna['category_suggestions'] ?? null) ? $cleanDna['category_suggestions'] : [],
            $excludedTerms,
        );
        $cleanTags = $this->scrubStringList(
            is_array($cleanDna['tag_suggestions'] ?? null) ? $cleanDna['tag_suggestions'] : [],
            $excludedTerms,
        );

        $style = $this->crudService->create([
            'name'               => mb_substr($cleanName, 0, 180),
            'description'        => $cleanDescription !== '' ? $cleanDescription : null,
            'reference_media_id' => $reference->media_asset_id,
            'design_type'        => $designType,
            'schema_version'     => '2.0',
            'dna_json'           => $cleanDna,
            'status'             => VisualStyleStatus::Draft->value,
            'is_enabled'         => false,
            'new_categories'     => $cleanCategories,
            'new_tags'           => $cleanTags,
        ], $userId);

        $this->referenceService->attachToStyle($style, $reference, [
            'role'         => VisualReferenceRole::Overall->value,
            'review_state' => VisualStyleReference::REVIEW_APPROVED,
            'note'         => 'Nguồn mẫu thiết kế khách đã chốt #' . $reference->id,
        ], $userId);

        return $style->fresh(['referenceMedia', 'categories', 'tags', 'styleReferences.reference']);
    }

    private function readMediaBinary(int $mediaAssetId): string
    {
        $maxBytes = (int) config('visualstyle.analysis.max_reference_bytes', 8 * 1024 * 1024);
        $stream = $this->media->openReadStream($mediaAssetId);
        try {
            $binary = (string) stream_get_contents($stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($binary === '') {
            throw new RuntimeException("MediaAsset [{$mediaAssetId}] rỗng hoặc không đọc được nội dung.");
        }
        if (strlen($binary) > $maxBytes) {
            throw new InvalidArgumentException("Ảnh mẫu [{$mediaAssetId}] vượt giới hạn dung lượng cho phép.");
        }

        return $binary;
    }

    /**
     * @param  array{sha256: ?string, phash: ?string, dhash: ?string}  $hashes
     * @return array{exact_duplicates: list<array<string, mixed>>, near_duplicates: list<array<string, mixed>>, elapsed_ms: float}
     */
    private function checkExistingDuplicates(array $hashes, int $maxHammingDistance): array
    {
        $candidates = VisualReference::query()
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->where(static function ($q): void {
                $q->whereNotNull('sha256')->orWhereNotNull('phash')->orWhereNotNull('dhash');
            })
            ->latest('id')
            ->limit(1500)
            ->get(['id', 'sha256', 'phash', 'dhash'])
            ->map(static fn (VisualReference $r): array => [
                'id'     => (int) $r->id,
                'sha256' => $r->sha256,
                'phash'  => $r->phash,
                'dhash'  => $r->dhash,
            ])
            ->values()
            ->all();

        return $this->pythonClient->checkDuplicates($hashes, $candidates, $maxHammingDistance);
    }

    /**
     * @return array{
     *   action: string,
     *   similarity_threshold: float,
     *   top_score: float,
     *   recommended_style_id: ?int,
     *   recommended_style_name: ?string,
     *   candidates: list<array<string, mixed>>
     * }
     */
    private function evaluateStyleRecommendation(
        VisualReference $reference,
        string $designType,
        float $similarityThreshold,
        ?int $userId,
    ): array {
        $match = $this->matchService->match(new VisualStyleMatchRequestDto(
            queryText: null,
            queryReferenceId: (int) $reference->id,
            designType: $designType,
            topK: 3,
            persist: false,
            userId: $userId,
        ));

        $top = $match->candidates[0] ?? null;
        $topScore = $top !== null
            ? round((float) max($top['normalized_score'] ?? 0.0, $top['best_raw_signal'] ?? 0.0), 4)
            : 0.0;

        if ($top !== null && $topScore >= $similarityThreshold) {
            return [
                'action'                 => 'attach_existing_style',
                'similarity_threshold'   => $similarityThreshold,
                'top_score'              => $topScore,
                'recommended_style_id'   => isset($top['style_id']) ? (int) $top['style_id'] : null,
                'recommended_style_name' => isset($top['name']) ? (string) $top['name'] : null,
                'candidates'             => $match->candidates,
            ];
        }

        return [
            'action'                 => 'create_draft_style',
            'similarity_threshold'   => $similarityThreshold,
            'top_score'              => $topScore,
            'recommended_style_id'   => null,
            'recommended_style_name' => null,
            'candidates'             => $match->candidates,
        ];
    }

    private function dispatchQueuedAnalysis(VisualReference $reference, string $designType, ?int $userId): ?string
    {
        $taskRunId = null;
        if ($this->taskTracker !== null) {
            $taskRun = $this->taskTracker->create(new CreateTaskRunDto(
                dedupeKey: "visual_reference:approved_ingest:{$reference->id}:r{$reference->revision}:" . uniqid('', true),
                module: 'visualstyle',
                taskType: 'visual_style.analyze_v2',
                title: "Giải mã 8 DNA mẫu khách chốt #{$reference->id}",
                taskableType: VisualReference::class,
                taskableId: (string) $reference->id,
                meta: [
                    'visual_reference_id' => (int) $reference->id,
                    'reference_revision'  => (int) $reference->revision,
                    'design_type'         => $designType,
                    'source_type'         => VisualReferenceSource::ApprovedOrder->value,
                ],
                initiatedBy: $userId,
            ));
            $taskRunId = $taskRun->id;
        }

        AnalyzeVisualReferenceJob::dispatch(
            visualReferenceId: (int) $reference->id,
            designType: $designType,
            taskRunId: $taskRunId,
            initiatedBy: $userId,
        );

        return $taskRunId;
    }

    /** @return list<string> */
    private function collectExcludedTerms(mixed $rawExclusions): array
    {
        if (! is_array($rawExclusions)) {
            return [];
        }

        $map = [];
        foreach (self::EXCLUSION_BUCKETS as $bucketKey) {
            $items = $rawExclusions[$bucketKey] ?? [];
            if (is_string($items)) {
                $items = [$items];
            }
            if (! is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                $clean = trim((string) $item);
                if (mb_strlen($clean, 'UTF-8') >= 2) {
                    $map[mb_strtolower($clean, 'UTF-8')] = $clean;
                }
            }
        }

        $terms = array_values($map);
        usort($terms, static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));

        return $terms;
    }

    /** @param list<string> $excludedTerms */
    private function scrubCustomerIdentifiers(string $text, array $excludedTerms): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        $clean = preg_replace('/https?:\/\/\S+|www\.\S+/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(?:\+?84|0)(?:[\s.\-]?\d){8,10}\b/u', ' ', $clean) ?? $clean;

        foreach ($excludedTerms as $term) {
            $escaped = preg_quote($term, '/');
            $clean = preg_replace('/(?<!\p{L}\p{N})' . $escaped . '(?!\p{L}\p{N})/iu', ' ', $clean) ?? $clean;
        }

        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean, " \t\n\r\0\x0B,;|/-");
    }

    /**
     * @param  array<int, mixed>  $items
     * @param  list<string>  $excludedTerms
     * @return list<string>
     */
    private function scrubStringList(array $items, array $excludedTerms): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $scrubbed = $this->scrubCustomerIdentifiers($item, $excludedTerms);
            if ($scrubbed !== '' && ! in_array($scrubbed, $out, true)) {
                $out[] = $scrubbed;
            }
        }

        return $out;
    }
}
