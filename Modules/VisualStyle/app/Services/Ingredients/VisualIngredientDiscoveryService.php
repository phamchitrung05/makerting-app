<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\DTOs\AiImageSearchItemDto;
use Modules\CoreAi\DTOs\AiImageSearchRequestDto;
use Modules\CoreAi\DTOs\AiVisualLensRequestDto;
use Modules\Media\DTOs\MediaItemDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Imaging\VisualReferenceCropImageService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ Tìm kiếm Chất liệu Thiết kế Phẳng và Tìm ảnh
 * tương tự (Visual Lens) (`VisualIngredientDiscoveryService`).
 * =====================================================================
 *
 * Kết nối 1 chiều từ `Modules/VisualStyle` (Tầng 2) xuống:
 * - `CoreAiWebSearchContract` (Tầng 1) để tìm chủ đề & quét Google Lens `/lens`.
 *
 * Việc tải và lưu ảnh nằm ở `VisualIngredientImportService`; class này chỉ chuyển tiếp
 * `importSelectedImages()` để nơi gọi cũ không phải đổi.
 */
class VisualIngredientDiscoveryService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly CoreAiWebSearchContract $webSearch,
        private readonly DesignIngredientQueryBuilder $queryBuilder,
        private readonly VisualIngredientImageDownloader $downloader,
        private readonly VisualIngredientImportService $importer,
        private readonly VisualReferenceCropImageService $cropImageService,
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
        $safeUrl = $this->downloader->assertSafeUrl($imageUrl);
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
     * CHỨC NĂNG: Tải & lưu danh sách ảnh đã chọn, chuyển tiếp sang `VisualIngredientImportService`.
     *
     * @param  array<int, array<string, mixed>>  $selectedItems
     * @return array<string, mixed>
     */
    public function importSelectedImages(array $selectedItems, string $ingredientCategory, ?int $userId = null): array
    {
        return $this->importer->importSelectedImages($selectedItems, $ingredientCategory, $userId);
    }

    /**
     * CHỨC NĂNG: Gắn cờ "đã lưu" cho kết quả tìm kiếm trùng với chất liệu có sẵn.
     *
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
            $pin = VisualIngredientImportService::extractExternalPinId([], $dto->sourceLink, $dto->imageUrl);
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
            $pin = VisualIngredientImportService::extractExternalPinId([], $dto->sourceLink, $dto->imageUrl);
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Chọn URL ảnh công khai đầu tiên mà Google Lens truy cập được,
     *            không có thì trả null. Khi chất liệu có vùng cắt thật thì chỉ
     *            dùng URL ký tạm của vùng đã cắt, tuyệt đối không rơi về ảnh gốc.
     * =====================================================================
     * INPUT : VisualReference $reference.
     * OUTPUT: ?string URL hợp lệ cho Google Lens, hoặc null để rơi về tìm chủ đề.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    private function resolvePublicImageUrlForLens(VisualReference $reference): ?string
    {
        if ($this->cropImageService->hasEffectiveCrop($reference)) {
            $croppedUrl = $this->cropImageService->temporaryUrl($reference);
            if ($croppedUrl === null) {
                return null;
            }

            return $this->validatePublicLensUrl($croppedUrl);
        }

        $candidates = [];
        if (is_string($reference->source_url) && $this->downloader->looksLikeDirectImageUrl($reference->source_url)) {
            $candidates[] = trim($reference->source_url);
        }
        if (is_string($reference->source_note) && preg_match('#https?://[^\s]+\.(?:jpg|jpeg|png|webp)#i', $reference->source_note, $m) === 1) {
            $candidates[] = $m[0];
        }
        if ($reference->mediaAsset !== null) {
            $dto = MediaItemDto::fromModel($reference->mediaAsset);
            if ($dto->url !== null && $dto->url !== '') {
                $candidates[] = $dto->url;
            }
        }

        foreach ($candidates as $url) {
            $safe = $this->validatePublicLensUrl($url);
            if ($safe !== null) {
                return $safe;
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Xác thực URL qua `assertSafeUrl()` và loại bỏ host `.test`.
     * INPUT : string $url. OUTPUT: ?string URL an toàn cho Lens hoặc null. SIDE EFFECT: không.
     */
    private function validatePublicLensUrl(string $url): ?string
    {
        try {
            $safe = $this->downloader->assertSafeUrl($url);
            $host = strtolower((string) parse_url($safe, PHP_URL_HOST));

            return str_ends_with($host, '.test') ? null : $safe;
        } catch (Throwable) {
            return null;
        }
    }
}
