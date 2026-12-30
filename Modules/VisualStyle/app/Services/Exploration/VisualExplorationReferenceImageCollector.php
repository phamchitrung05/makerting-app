<?php

namespace Modules\VisualStyle\Services\Exploration;

use Illuminate\Support\Facades\Log;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Imaging\VisualReferenceImageProcessor;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixGuard;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thu thập và lọc ảnh tham chiếu hợp lệ từ
 * `dna_sources_json` của biến thể để gửi kèm `AiImageRequest`.
 * =====================================================================
 *
 * Kiểm tra lại quyền ảnh qua `VisualStyleMixGuard::inspectReferencePermission`,
 * giới hạn `max_reference_images`, chống trùng lặp theo `(media_asset_id, vùng cắt)`,
 * cắt ảnh có `crop_rect_json` sang JPEG (bỏ qua nếu vùng cắt lỗi hoặc ảnh hỏng
 * để không lộ thương hiệu ngoài vùng cắt; vùng cắt toàn ảnh coi như không cắt),
 * bỏ qua an toàn nếu đọc stream lỗi để không làm gián đoạn việc tạo ảnh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - collect()            : trả danh sách `['mime' => ..., 'data' => base64]`.
 * - extractRefSections() : trích map `refId => section` không trùng.
 * - buildDedupeKey()     : tạo khóa chống trùng gồm `media_asset_id` và vùng cắt hiệu lực.
 * - readImageAttachment(): đọc stream ảnh, cắt sang JPEG nếu có vùng cắt hoặc giữ nguyên byte gốc.
 * =====================================================================
 */
class VisualExplorationReferenceImageCollector
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly MediaUsageServiceContract $mediaUsage,
        private readonly VisualStyleMixGuard $mixGuard,
        private readonly ?VisualReferenceImageProcessor $imageProcessor = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Thu thập danh sách ảnh tham chiếu base64 hợp lệ cho biến thể.
     * =====================================================================
     * INPUT : VisualExplorationVariant $variant.
     * OUTPUT: list<array{mime: string, data: string}>.
     * SIDE EFFECT: đọc stream từ Media Library; ghi Log::warning nếu ảnh đọc lỗi.
     * =====================================================================
     *
     * @return list<array{mime: string, data: string}>
     */
    public function collect(VisualExplorationVariant $variant): array
    {
        $maxImages = max(0, (int) config('visualstyle.exploration.max_reference_images', 3));
        $maxBytes = max(1, (int) config('visualstyle.analysis.max_reference_bytes', 8 * 1024 * 1024));
        $refSectionMap = $this->extractRefSections($variant->dna_sources_json);

        if ($maxImages === 0 || $refSectionMap === []) {
            return [];
        }

        $references = VisualReference::query()
            ->with('mediaAsset.media')
            ->whereIn('id', array_keys($refSectionMap))
            ->get()
            ->keyBy('id');

        $images = [];
        $seenKeys = [];
        $processor = $this->imageProcessor ?? app(VisualReferenceImageProcessor::class);

        foreach ($refSectionMap as $refId => $section) {
            if (count($images) >= $maxImages) {
                break;
            }

            /** @var VisualReference|null $ref */
            $ref = $references->get($refId);
            $permission = $this->mixGuard->inspectReferencePermission($ref, $section);
            if (($permission['allow_image_gen'] ?? false) !== true || $ref === null) {
                continue;
            }

            $rawCrop = $ref->crop_rect_json;
            $effectiveCrop = null;
            if (! empty($rawCrop)) {
                if (! is_array($rawCrop) || ! $processor->isValidCropRect($rawCrop)) {
                    continue;
                }
                if ($processor->hasEffectiveCrop($rawCrop)) {
                    $effectiveCrop = $rawCrop;
                }
            }

            $mediaAssetId = (int) ($ref->media_asset_id ?? 0);
            if ($mediaAssetId <= 0) {
                continue;
            }

            $dedupeKey = $this->buildDedupeKey($mediaAssetId, $effectiveCrop);
            if (isset($seenKeys[$dedupeKey])) {
                continue;
            }

            $attachment = $this->readImageAttachment($variant->id, $ref, $mediaAssetId, $maxBytes, $effectiveCrop, $processor);
            if ($attachment !== null) {
                $seenKeys[$dedupeKey] = true;
                $images[] = $attachment;
            }
        }

        return $images;
    }

    /** Trích map `refId => section` duy nhất theo thứ tự từ `dna_sources_json`. */
    private function extractRefSections(mixed $dnaSources): array
    {
        if (! is_array($dnaSources) || $dnaSources === []) {
            return [];
        }

        $refSectionMap = [];
        foreach ($dnaSources as $section => $source) {
            if (! is_string($source) || preg_match('/^ref:(\d+)$/', trim($source), $matches) !== 1) {
                continue;
            }

            $refId = (int) $matches[1];
            if ($refId > 0 && ! isset($refSectionMap[$refId])) {
                $refSectionMap[$refId] = is_string($section) ? $section : 'reference';
            }
        }

        return $refSectionMap;
    }

    /**
     * CHỨC NĂNG: Tạo khóa chống trùng gồm `media_asset_id` và vùng cắt hiệu lực.
     *
     * @param  array<string, mixed>|null  $effectiveCrop
     */
    private function buildDedupeKey(int $mediaAssetId, ?array $effectiveCrop): string
    {
        if ($effectiveCrop === null) {
            return "{$mediaAssetId}|full";
        }

        return sprintf(
            '%d|%.4f,%.4f,%.4f,%.4f',
            $mediaAssetId,
            (float) $effectiveCrop['x'],
            (float) $effectiveCrop['y'],
            (float) $effectiveCrop['width'],
            (float) $effectiveCrop['height'],
        );
    }

    /**
     * CHỨC NĂNG: Mở stream đọc ảnh tham chiếu, kiểm tra dung lượng, cắt sang JPEG nếu có vùng cắt
     *            (bỏ qua nếu cắt thất bại) hoặc giữ nguyên byte gốc khi không cắt.
     *
     * @param  array<string, mixed>|null  $effectiveCrop
     * @return array{mime: string, data: string}|null
     */
    private function readImageAttachment(
        int $variantId,
        VisualReference $ref,
        int $mediaAssetId,
        int $maxBytes,
        ?array $effectiveCrop,
        VisualReferenceImageProcessor $processor,
    ): ?array {
        try {
            $stream = $this->mediaUsage->openReadStream($mediaAssetId);
            if (! is_resource($stream)) {
                return null;
            }

            try {
                $binary = stream_get_contents($stream, $maxBytes + 1);
            } finally {
                fclose($stream);
            }

            if (! is_string($binary) || $binary === '' || strlen($binary) > $maxBytes) {
                return null;
            }

            if ($effectiveCrop !== null) {
                $croppedJpeg = $processor->toJpeg($binary, $effectiveCrop);
                if ($croppedJpeg === null) {
                    return null;
                }

                return [
                    'mime' => 'image/jpeg',
                    'data' => base64_encode($croppedJpeg),
                ];
            }

            $mime = (string) ($ref->mediaAsset?->mediaFile()?->mime_type ?? '');
            if ($mime === '') {
                $detected = @getimagesizefromstring($binary);
                $mime = is_array($detected) && ! empty($detected['mime'])
                    ? (string) $detected['mime']
                    : 'image/png';
            }

            return [
                'mime' => $mime,
                'data' => base64_encode($binary),
            ];
        } catch (Throwable $e) {
            Log::warning('VisualExploration skipped unreadable reference image', [
                'variant_id'     => $variantId,
                'reference_id'   => $ref->id,
                'media_asset_id' => $mediaAssetId,
                'error'          => $e->getMessage(),
            ]);

            return null;
        }
    }
}
