<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\DTOs\AiImageSearchItemDto;
use Modules\CoreAi\DTOs\AiImageSearchRequestDto;
use Modules\CoreAi\DTOs\AiVisualLensRequestDto;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ Tìm kiếm Chất liệu Thiết kế Phẳng, Tìm ảnh
 * tương tự (Visual Lens) & Tải lưu chọn lọc 0đ LLM (`VisualIngredientDiscoveryService`).
 * =====================================================================
 *
 * Kết nối 1 chiều từ `Modules/VisualStyle` (Tầng 2) xuống:
 * - `CoreAiWebSearchContract` (Tầng 1) để tìm chủ đề & quét Google Lens `/lens`.
 * - `StoreGeneratedMediaAction` (Tầng 1 `Media`) để lưu file chuẩn Spatie.
 * - `VisualStylePythonClient` (Tầng 0) để đo bảng màu CIE Lab & `pHash` với
 *   **chi phí 0 token LLM** (chỉ giải mã 8 DNA Vision khi nhân viên chọn dùng).
 */
class VisualIngredientDiscoveryService
{
    /** Giới hạn dung lượng tối đa cho mỗi ảnh chất liệu tải từ web (10 MB). */
    private const MAX_DOWNLOAD_BYTES = 10 * 1024 * 1024;

    /** Số ảnh tối đa cho phép tải lưu trong 1 lần bấm. */
    private const MAX_BATCH_IMPORT = 30;

    /** Thư mục lưu trong Media Library cho chất liệu thiết kế sưu tầm. */
    private const MEDIA_FOLDER = 'visual-ingredients';

    public function __construct(
        private readonly CoreAiWebSearchContract $webSearch,
        private readonly DesignIngredientQueryBuilder $queryBuilder,
        private readonly StoreGeneratedMediaAction $storeMedia,
        private readonly VisualReferenceService $referenceService,
        private readonly VisualStylePythonClient $pythonClient,
    ) {}

    /**
     * CHỨC NĂNG: Tìm chất liệu thiết kế theo chủ đề tiếng Việt + ngăn chất liệu + bộ lọc trang.
     *
     * @param  list<string>  $extraExcludeTerms
     * @return array<string, mixed>
     */
    public function searchByTopic(
        string $query,
        string $ingredientCategory = 'decoration_motif',
        ?string $siteFilter = 'pinterest.com',
        int $limit = 24,
        ?int $userId = null,
        array $extraExcludeTerms = [],
        int $page = 1,
    ): array {
        $built = $this->queryBuilder->build($query, $ingredientCategory, $siteFilter, $extraExcludeTerms);
        $num = max(1, min(60, $limit));
        $resolvedPage = max(1, min(10, $page));

        $response = $this->webSearch->searchImages(new AiImageSearchRequestDto(
            query: $built['query'],
            num: $num,
            country: 'vn',
            language: 'vi',
            siteFilter: $built['site_filter'],
            excludeTerms: $built['exclude_terms'],
            module: 'visual_style',
            operation: 'ingredient_topic_search',
            initiatedBy: $userId,
            page: $resolvedPage,
        ));

        $annotated = $this->annotateExistingItems($response->items);

        return [
            'mode'                => 'topic_search',
            'ingredient_category' => $built['category'],
            'raw_query'           => $built['raw_query'],
            'effective_query'     => $response->effectiveQuery,
            'site_filter'         => $built['site_filter'],
            'page'                => $resolvedPage,
            'limit'               => $num,
            'has_more'            => $resolvedPage < 10 && count($annotated) >= max(6, (int) floor($num * 0.4)),
            'provider'            => $response->providerKey,
            'credits_used'        => $response->creditsUsed,
            'ai_run_id'           => $response->aiRunId,
            'items'               => $annotated,
        ];
    }

    /**
     * CHỨC NĂNG: Tìm thêm chất liệu có phong cách thị giác tương tự từ 1 Pin hoặc chất liệu đã lưu.
     * - Khi có URL ảnh công khai (`https://i.pinimg.com/...`): gọi Serper Google Lens (`/lens`).
     * - Khi ảnh chỉ nằm trên ổ đĩa nội bộ (`localhost` / LAN): tự chuyển sang tìm chủ đề dự phòng từ DNA/tags.
     *
     * @return array<string, mixed>
     */
    public function findSimilarFromReference(
        VisualReference $reference,
        ?string $queryHint = null,
        int $limit = 24,
        ?int $userId = null,
    ): array {
        $reference->loadMissing(['mediaAsset', 'latestAnalysis']);
        $num = max(1, min(60, $limit));
        $hint = trim((string) ($queryHint ?? '')) !== ''
            ? trim((string) $queryHint)
            : $this->queryBuilder->buildHintFromReference($reference);

        $publicImageUrl = $this->resolvePublicImageUrlForLens($reference);
        if ($publicImageUrl !== null) {
            $response = $this->webSearch->searchVisualLens(new AiVisualLensRequestDto(
                imageUrl: $publicImageUrl,
                num: $num,
                country: 'vn',
                language: 'vi',
                queryHint: $hint !== '' ? $hint : null,
                module: 'visual_style',
                operation: 'ingredient_visual_lens',
                initiatedBy: $userId,
                useQueryFilter: false,
            ));

            if ($response->items !== []) {
                return [
                    'mode'                => 'visual_lens',
                    'source_reference_id' => (int) $reference->id,
                    'lens_image_url'      => $publicImageUrl,
                    'query_hint'          => $hint,
                    'ingredient_category' => (string) ($reference->ingredient_category ?: VisualIngredientCategory::FullDesign->value),
                    'effective_query'     => $response->effectiveQuery,
                    'provider'            => $response->providerKey,
                    'credits_used'        => $response->creditsUsed,
                    'ai_run_id'           => $response->aiRunId,
                    'items'               => $this->annotateExistingItems($response->items),
                ];
            }
        }

        $fallbackQuery = $this->queryBuilder->sanitizeLensFallbackQuery($hint);
        if ($fallbackQuery === '') {
            $fallbackQuery = $this->queryBuilder->buildHintFromReference($reference);
        }

        $fallback = $this->searchByTopic(
            query: $fallbackQuery,
            ingredientCategory: (string) ($reference->ingredient_category ?: VisualIngredientCategory::DecorationMotif->value),
            siteFilter: 'pinterest.com',
            limit: $num,
            userId: $userId,
        );
        $fallback['mode'] = 'topic_fallback';
        $fallback['source_reference_id'] = (int) $reference->id;
        $fallback['lens_image_url'] = $publicImageUrl;
        $fallback['query_hint'] = $hint;

        return $fallback;
    }

    /**
     * CHỨC NĂNG: Tìm ảnh tương tự trực tiếp từ 1 URL ảnh công khai (vd bấm "✨ Tìm ảnh tương tự"
     * ngay trên 1 tấm Pin trong Board Pinterest cá nhân dù chưa lưu Pin đó về máy).
     *
     * @return array<string, mixed>
     */
    public function findSimilarByImageUrl(
        string $imageUrl,
        ?string $queryHint = null,
        string $ingredientCategory = 'decoration_motif',
        int $limit = 24,
        ?int $userId = null,
    ): array {
        $safeUrl = $this->assertSafeDownloadUrl($imageUrl);
        $category = VisualIngredientCategory::tryFrom($ingredientCategory)
            ?? VisualIngredientCategory::DecorationMotif;
        $num = max(1, min(60, $limit));
        $hint = trim((string) ($queryHint ?? ''));

        $response = $this->webSearch->searchVisualLens(new AiVisualLensRequestDto(
            imageUrl: $safeUrl,
            num: $num,
            country: 'vn',
            language: 'vi',
            queryHint: $hint !== '' ? $hint : null,
            module: 'visual_style',
            operation: 'ingredient_visual_lens',
            initiatedBy: $userId,
            useQueryFilter: false,
        ));

        if ($response->items === []) {
            $fallbackQuery = $this->queryBuilder->sanitizeLensFallbackQuery($hint);
            if ($fallbackQuery !== '') {
                $fallback = $this->searchByTopic(
                    query: $fallbackQuery,
                    ingredientCategory: $category->value,
                    siteFilter: 'pinterest.com',
                    limit: $num,
                    userId: $userId,
                );
                $fallback['mode'] = 'topic_fallback';
                $fallback['source_reference_id'] = null;
                $fallback['lens_image_url'] = $safeUrl;
                $fallback['query_hint'] = $hint;

                return $fallback;
            }
        }

        return [
            'mode'                => 'visual_lens',
            'source_reference_id' => null,
            'lens_image_url'      => $safeUrl,
            'query_hint'          => $hint !== '' ? $hint : null,
            'ingredient_category' => $category->value,
            'effective_query'     => $response->effectiveQuery,
            'provider'            => $response->providerKey,
            'credits_used'        => $response->creditsUsed,
            'ai_run_id'           => $response->aiRunId,
            'items'               => $this->annotateExistingItems($response->items),
        ];
    }

    /**
     * CHỨC NĂNG: Tải & lưu danh sách ảnh chất liệu nhân viên đã tick chọn vào `MediaAsset`
     * + `VisualReference` ở chế độ **0đ LLM** (chỉ chạy Python đo CIE Lab + `SHA-256 / pHash`,
     * khóa `allow_image_gen_ref = false`).
     *
     * @param  array<int, array<string, mixed>>  $selectedItems
     * @return array{
     *   imported_count: int,
     *   skipped_duplicate_count: int,
     *   failed_count: int,
     *   imported: list<VisualReference>,
     *   skipped: list<array<string, mixed>>,
     *   failed: list<array<string, mixed>>
     * }
     */
    public function importSelectedImages(
        array $selectedItems,
        string $ingredientCategory,
        ?int $userId = null,
    ): array {
        $category = VisualIngredientCategory::tryFrom($ingredientCategory)
            ?? throw new InvalidArgumentException("Ngăn chất liệu '{$ingredientCategory}' không hợp lệ.");

        $slice = array_slice(array_values($selectedItems), 0, self::MAX_BATCH_IMPORT);
        $imported = [];
        $skipped = [];
        $failed = [];

        foreach ($slice as $index => $item) {
            $imageUrl = trim((string) ($item['image_url'] ?? $item['imageUrl'] ?? ''));
            $sourceLink = trim((string) ($item['source_link'] ?? $item['sourceLink'] ?? $item['source_url'] ?? ''));
            $title = trim((string) ($item['title'] ?? ''));
            $pinId = $this->extractExternalPinId($item, $sourceLink, $imageUrl);

            try {
                $safeUrl = $this->assertSafeDownloadUrl($imageUrl);
                $existingByUrl = $this->findExistingReferenceByExternal($pinId, $safeUrl, $sourceLink);
                if ($existingByUrl !== null) {
                    $skipped[] = [
                        'index'                 => $index,
                        'image_url'             => $safeUrl,
                        'reason'                => 'already_exists_url_or_pin',
                        'existing_reference_id' => (int) $existingByUrl->id,
                    ];

                    continue;
                }

                [$binary, $mime] = $this->downloadImageBytes($safeUrl);
                $sha256 = hash('sha256', $binary);

                $existingBySha = VisualReference::query()
                    ->where('sha256', $sha256)
                    ->where('status', '!=', VisualReference::STATUS_REVOKED)
                    ->first();
                if ($existingBySha !== null) {
                    $skipped[] = [
                        'index'                 => $index,
                        'image_url'             => $safeUrl,
                        'reason'                => 'exact_sha256_duplicate',
                        'existing_reference_id' => (int) $existingBySha->id,
                    ];

                    continue;
                }

                $pythonMetrics = $this->pythonClient->analyzeImageBase64(base64_encode($binary), null, 6);
                $resolvedTitle = $title !== ''
                    ? mb_substr($title, 0, 180)
                    : ($category->label() . ' #' . ($index + 1));

                $sourceEnum = $this->detectSourceType($safeUrl, $sourceLink, $pinId);
                $tags = is_array($item['tags'] ?? null) ? $item['tags'] : [];

                $asset = $this->storeMedia->executeContent($binary, new StoreGeneratedMediaDto(
                    tmpPath: '',
                    kind: MediaAsset::KIND_IMAGE,
                    title: $resolvedTitle,
                    folder: self::MEDIA_FOLDER,
                    visibility: 'public',
                    createdBy: $userId,
                    source: 'visual_ingredient_discovery',
                    meta: [
                        'ingredient_category' => $category->value,
                        'origin_image_url'    => $safeUrl,
                        'origin_page_url'     => $sourceLink ?: null,
                        'external_source_id'  => $pinId,
                    ],
                    mime: $mime,
                    checksumSha256: $sha256,
                    tags: $tags,
                    dedupe: true,
                ));

                $ref = $this->referenceService->createReference([
                    'media_asset_id'      => (int) $asset->id,
                    'title'               => $resolvedTitle,
                    'ingredient_category' => $category->value,
                    'source_type'         => $sourceEnum->value,
                    'source_url'          => $sourceLink !== '' ? $sourceLink : $safeUrl,
                    'external_source_id'  => $pinId,
                    'pinterest_board_id'  => isset($item['pinterest_board_id']) ? (int) $item['pinterest_board_id'] : null,
                    'source_note'         => $sourceLink !== '' && $sourceLink !== $safeUrl ? "Ảnh gốc: {$safeUrl}" : null,
                    'tags'                => $tags,
                    'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
                    'allow_image_gen_ref' => false,
                    'sha256'              => is_string($pythonMetrics['sha256'] ?? null) ? $pythonMetrics['sha256'] : $sha256,
                    'phash'               => is_string($pythonMetrics['phash'] ?? null) ? $pythonMetrics['phash'] : null,
                    'dhash'               => is_string($pythonMetrics['dhash'] ?? null) ? $pythonMetrics['dhash'] : null,
                    'python_metrics_json' => $pythonMetrics,
                    'status'              => VisualReference::STATUS_PENDING,
                ], $userId);

                $imported[] = $ref->load(['mediaAsset']);
            } catch (Throwable $e) {
                $failed[] = [
                    'index'     => $index,
                    'image_url' => $imageUrl,
                    'error'     => $e->getMessage(),
                ];
            }
        }

        return [
            'imported_count'          => count($imported),
            'skipped_duplicate_count' => count($skipped),
            'failed_count'            => count($failed),
            'imported'                => $imported,
            'skipped'                 => $skipped,
            'failed'                  => $failed,
        ];
    }

    /**
     * @param  list<AiImageSearchItemDto>  $items
     * @return list<array<string, mixed>>
     */
    private function annotateExistingItems(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $urls = [];
        $pinIds = [];
        foreach ($items as $dto) {
            if ($dto->imageUrl !== '') {
                $urls[] = $dto->imageUrl;
            }
            if ($dto->sourceLink !== '') {
                $urls[] = $dto->sourceLink;
            }
            $pin = $this->extractExternalPinId([], $dto->sourceLink, $dto->imageUrl);
            if ($pin !== null) {
                $pinIds[] = $pin;
            }
        }

        $existingRows = VisualReference::query()
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->where(static function ($q) use ($urls, $pinIds): void {
                if ($urls !== []) {
                    $q->whereIn('source_url', array_values(array_unique($urls)));
                }
                if ($pinIds !== []) {
                    $q->orWhereIn('external_source_id', array_values(array_unique($pinIds)));
                }
            })
            ->get(['id', 'source_url', 'external_source_id']);

        $byUrl = [];
        $byPin = [];
        foreach ($existingRows as $row) {
            if (is_string($row->source_url) && $row->source_url !== '') {
                $byUrl[$row->source_url] = (int) $row->id;
            }
            if (is_string($row->external_source_id) && $row->external_source_id !== '') {
                $byPin[$row->external_source_id] = (int) $row->id;
            }
        }

        $out = [];
        foreach ($items as $dto) {
            $arr = $dto->toArray();
            $pin = $this->extractExternalPinId([], $dto->sourceLink, $dto->imageUrl);
            $matchedId = ($pin !== null ? ($byPin[$pin] ?? null) : null)
                ?? ($byUrl[$dto->sourceLink] ?? null)
                ?? ($byUrl[$dto->imageUrl] ?? null);

            $arr['external_source_id'] = $pin;
            $arr['already_saved'] = $matchedId !== null;
            $arr['existing_reference_id'] = $matchedId;
            $out[] = $arr;
        }

        return $out;
    }

    private function resolvePublicImageUrlForLens(VisualReference $reference): ?string
    {
        $candidates = [];
        if (is_string($reference->source_url) && $this->looksLikeDirectImageUrl($reference->source_url)) {
            $candidates[] = trim($reference->source_url);
        }
        if (is_string($reference->source_note) && preg_match('#https?://[^\s]+\.(?:jpg|jpeg|png|webp)#i', $reference->source_note, $m) === 1) {
            $candidates[] = $m[0];
        }
        if ($reference->mediaAsset !== null) {
            $dto = MediaItemDto::fromModel($reference->mediaAsset);
            if ($dto->url !== '') {
                $candidates[] = $dto->url;
            }
        }

        foreach ($candidates as $url) {
            try {
                $safe = $this->assertSafeDownloadUrl($url);
                $host = strtolower((string) parse_url($safe, PHP_URL_HOST));
                if (! str_ends_with($host, '.test')) {
                    return $safe;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    private function looksLikeDirectImageUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return str_contains($host, 'pinimg.com')
            || (bool) preg_match('/\.(?:jpe?g|png|webp|gif|avif)$/i', $path);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function downloadImageBytes(string $safeUrl): array
    {
        $response = Http::connectTimeout(5)
            ->timeout(20)
            ->withoutRedirecting()
            ->withHeaders(['Accept' => 'image/*,*/*;q=0.8'])
            ->get($safeUrl);

        if (! $response->successful()) {
            throw new InvalidArgumentException("Không tải được ảnh từ URL (HTTP {$response->status()}).");
        }

        $body = $response->body();
        if ($body === '') {
            throw new InvalidArgumentException('Nội dung ảnh tải về rỗng.');
        }
        if (strlen($body) > self::MAX_DOWNLOAD_BYTES) {
            throw new InvalidArgumentException('Ảnh vượt quá giới hạn dung lượng 10 MB.');
        }

        $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if ($contentType !== '' && ! str_starts_with($contentType, 'image/') && $contentType !== 'application/octet-stream') {
            throw new InvalidArgumentException("Định dạng phản hồi '{$contentType}' không phải là file hình ảnh.");
        }

        return [$body, str_starts_with($contentType, 'image/') ? $contentType : 'image/jpeg'];
    }

    private function assertSafeDownloadUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('URL hình ảnh không hợp lệ.');
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Chỉ cho phép tải hình ảnh từ giao thức http/https công khai.');
        }

        if (
            in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            throw new InvalidArgumentException('Từ chối URL trỏ vào máy chủ nội bộ (SSRF protection).');
        }

        if (
            filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
        ) {
            throw new InvalidArgumentException('Từ chối địa chỉ IP nội bộ/dự phòng (SSRF protection).');
        }

        return $url;
    }

    /** @param array<string, mixed> $item */
    private function extractExternalPinId(array $item, string $sourceLink, string $imageUrl): ?string
    {
        if (! empty($item['external_source_id']) && is_string($item['external_source_id'])) {
            return trim($item['external_source_id']) ?: null;
        }
        foreach ([$sourceLink, $imageUrl] as $candidate) {
            if ($candidate !== '' && preg_match('#pinterest\.[a-z.]+/pin/(?:[a-z0-9\-]+--)?(\d+)#i', $candidate, $m) === 1) {
                return 'pinterest:' . $m[1];
            }
        }

        return null;
    }

    private function findExistingReferenceByExternal(?string $pinId, string $imageUrl, string $sourceLink): ?VisualReference
    {
        $urls = array_values(array_filter(array_unique([$imageUrl, $sourceLink])));

        return VisualReference::query()
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->where(static function ($q) use ($pinId, $urls): void {
                $hasClause = false;
                if ($pinId !== null) {
                    $q->where('external_source_id', $pinId);
                    $hasClause = true;
                }
                if ($urls !== []) {
                    if ($hasClause) {
                        $q->orWhereIn('source_url', $urls);
                    } else {
                        $q->whereIn('source_url', $urls);
                    }
                }
            })
            ->first();
    }

    private function detectSourceType(string $imageUrl, string $sourceLink, ?string $pinId): VisualReferenceSource
    {
        if (
            $pinId !== null
            || str_contains(strtolower($imageUrl), 'pinimg.com')
            || str_contains(strtolower($sourceLink), 'pinterest.')
        ) {
            return VisualReferenceSource::Pinterest;
        }

        return VisualReferenceSource::WebSearch;
    }
}
