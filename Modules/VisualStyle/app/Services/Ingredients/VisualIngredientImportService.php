<?php

namespace Modules\VisualStyle\Services\Ingredients;

use InvalidArgumentException;
use Modules\Media\Actions\StoreGeneratedMediaAction;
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
 * CHỨC NĂNG FILE: Tải và lưu ảnh chất liệu đã chọn vào kho ở chế độ 0đ LLM
 * (`VisualIngredientImportService`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận dịch vụ nạp ảnh, đo màu và tạo bảng.
 * - importSelectedImages(): tải, bỏ ảnh trùng, đo màu và lưu từng ảnh.
 * - extractExternalPinId(): lấy mã Pin gốc để chống lưu trùng.
 * - findExistingReferenceByExternal(), detectSourceType(): tra trùng và nhận diện nguồn.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách ảnh, ngăn đích và người tạo.
 * - OUTPUT: Các ảnh đã lưu, bỏ qua hoặc lỗi.
 * =====================================================================
 */
class VisualIngredientImportService
{
    /** Số ảnh tối đa cho phép tải lưu trong 1 lần bấm. */
    private const MAX_BATCH_IMPORT = 30;

    /** Thư mục lưu trong Media Library cho chất liệu thiết kế sưu tầm. */
    private const MEDIA_FOLDER = 'visual-ingredients';

    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualIngredientImageDownloader $downloader,
        private readonly StoreGeneratedMediaAction $storeMedia,
        private readonly VisualReferenceService $referenceService,
        private readonly VisualStylePythonClient $pythonClient,
        private readonly VisualColorPaletteService $palettes,
    ) {}

    /**
     * CHỨC NĂNG: Tải & lưu danh sách ảnh chất liệu nhân viên đã tick chọn vào `MediaAsset`
     * + `VisualReference` ở chế độ **0đ LLM** (chỉ chạy Python đo CIE Lab + `SHA-256 / pHash`,
     * khóa `allow_image_gen_ref = false`).
     * INPUT: Danh sách ảnh, ngăn và người dùng. OUTPUT: Kết quả từng ảnh.
     * SIDE EFFECT: Lưu ảnh và dựng bảng màu từ số đo có sẵn.
     * EXCEPTION/TRANSACTION: Tách lỗi từng ảnh, phân tích lỗi vẫn giữ ảnh chờ đo.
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
            $pinId = self::extractExternalPinId($item, $sourceLink, $imageUrl);

            try {
                $safeUrl = $this->downloader->assertSafeUrl($imageUrl);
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

                [$binary, $mime] = $this->downloader->download($safeUrl);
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

                $isPalette = $category === VisualIngredientCategory::ColorPalette;
                $pythonMetrics = $this->pythonClient->analyzeImageBase64(base64_encode($binary), null, $isPalette ? 8 : 6);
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

                if ($isPalette) {
                    $this->palettes->analyzeFromMetrics($ref, $pythonMetrics, $binary);
                }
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
     * CHỨC NĂNG: Lấy mã Pin dạng `pinterest:<id>` từ dữ liệu có sẵn hoặc từ link Pin.
     *
     * @param  array<string, mixed>  $item
     */
    public static function extractExternalPinId(array $item, string $sourceLink, string $imageUrl): ?string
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

    /** CHỨC NĂNG: Tìm chất liệu còn hiệu lực đã lưu từ cùng mã Pin hoặc cùng URL. */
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

    /** CHỨC NĂNG: Nhận diện ảnh đến từ Pinterest hay từ tìm kiếm web. */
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
