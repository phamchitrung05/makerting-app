<?php

namespace Modules\VisualStyle\Services\Imaging;

use Illuminate\Support\Facades\Log;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Contracts\VisualReferenceImageResolverContract;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixGuard;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải ảnh mẫu `VisualReference` cho Tool
 * `media.generate_image` (`VisualReferenceGenerationResolver`), cài đặt
 * hợp đồng 1 chiều `VisualReferenceImageResolverContract` của `Modules/Media`.
 * =====================================================================
 *
 * Kiểm tra quyền qua `VisualStyleMixGuard::inspectReferencePermission()`,
 * chặn mẫu `color_palette` (chỉ được mượn mã HEX, không gửi ảnh sinh ảnh),
 * cô lập `channel_group_id` trên `MediaAsset`, cắt `crop_rect_json` sang JPEG
 * sạch (bỏ qua ngay nếu vùng cắt lỗi để không lộ chữ/logo ngoài vùng cắt),
 * chống trùng theo `(media_asset_id, vùng cắt)` và gắn chỉ dẫn vai trò
 * (`typography_style`, `layout_structure`, `style_texture`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct()          : nhận dịch vụ Media, guard và bộ xử lý ảnh GD.
 * - resolveForGeneration() : nạp theo lô, kiểm quyền, cắt ảnh và trả danh sách kèm vai trò.
 * - resolveSectionAndRole(): ánh xạ `ingredient_category` sang nhóm DNA và vai trò ảnh.
 * - buildDedupeKey()       : tạo khóa chống trùng theo `media_asset_id` và vùng cắt hiệu lực.
 * - readAttachment()       : đọc stream ảnh, cắt JPEG hoặc giữ byte gốc trong giới hạn byte.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách ID `VisualReference`, `channelGroupId`, `maxImages`.
 * - OUTPUT: Danh sách ảnh base64 đã cắt sạch kèm `role` và `instruction`.
 * =====================================================================
 */
class VisualReferenceGenerationResolver implements VisualReferenceImageResolverContract
{
    /** CHỨC NĂNG: Nhận phụ thuộc DI. INPUT: Media, guard và bộ xử lý ảnh. OUTPUT: resolver. */
    public function __construct(
        private readonly MediaUsageServiceContract $mediaUsage,
        private readonly VisualStyleMixGuard $mixGuard,
        private readonly ?VisualReferenceImageProcessor $imageProcessor = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân giải danh sách ID `VisualReference` hợp lệ thành ảnh
     *            tham chiếu đã cắt `crop_rect` và gắn vai trò cho model sinh ảnh.
     * =====================================================================
     * INPUT : list<int> $referenceIds, ?int $channelGroupId, int $maxImages.
     * OUTPUT: list<array{
     *     reference_id: int,
     *     media_asset_id: int,
     *     has_effective_crop: bool,
     *     mime: string,
     *     data: string,
     *     role: string,
     *     instruction: string
     * }>.
     * SIDE EFFECT: Đọc DB theo lô và mở stream Media; ghi Log::warning nếu stream lỗi.
     * =====================================================================
     */
    public function resolveForGeneration(
        array $referenceIds,
        ?int $channelGroupId = null,
        int $maxImages = 3,
    ): array {
        $limit = max(0, $maxImages);
        $cleanIds = [];
        foreach ($referenceIds as $rawId) {
            if (is_int($rawId) && $rawId > 0 && ! in_array($rawId, $cleanIds, true)) {
                $cleanIds[] = $rawId;
            }
        }

        if ($limit === 0 || $cleanIds === []) {
            return [];
        }

        $maxBytes = max(1, (int) config('visualstyle.analysis.max_reference_bytes', 8 * 1024 * 1024));
        $references = VisualReference::query()
            ->with(['mediaAsset.media'])
            ->whereIn('id', $cleanIds)
            ->get()
            ->keyBy('id');

        $processor = $this->imageProcessor ?? app(VisualReferenceImageProcessor::class);
        $resolved = [];
        $seenKeys = [];

        foreach ($cleanIds as $refId) {
            if (count($resolved) >= $limit) {
                break;
            }

            /** @var VisualReference|null $ref */
            $ref = $references->get($refId);
            if ($ref === null || $ref->ingredient_category === VisualIngredientCategory::ColorPalette->value) {
                continue;
            }

            [$section, $role] = $this->resolveSectionAndRole($ref->ingredient_category);
            $permission = $this->mixGuard->inspectReferencePermission($ref, $section);
            if (($permission['allow_image_gen'] ?? false) !== true) {
                continue;
            }

            $asset = $ref->mediaAsset;
            $mediaAssetId = (int) ($ref->media_asset_id ?? 0);
            if ($mediaAssetId <= 0 || $asset === null || ! $asset->isImage()) {
                continue;
            }

            if ($channelGroupId !== null && $asset->channel_group_id !== null && (int) $asset->channel_group_id !== $channelGroupId) {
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

            $dedupeKey = $this->buildDedupeKey($mediaAssetId, $effectiveCrop);
            if (isset($seenKeys[$dedupeKey])) {
                continue;
            }

            $attachment = $this->readAttachment($ref, $mediaAssetId, $maxBytes, $effectiveCrop, $processor);
            if ($attachment === null) {
                continue;
            }

            $seenKeys[$dedupeKey] = true;
            $resolved[] = [
                'reference_id'       => (int) $ref->id,
                'media_asset_id'     => $mediaAssetId,
                'has_effective_crop' => $effectiveCrop !== null,
                'mime'               => $attachment['mime'],
                'data'               => $attachment['data'],
                'role'               => $role,
                'instruction'        => match ($role) {
                    'typography_style' => 'lettering stroke and typography feel only; render the new EXACT TEXT instead of sample text',
                    'layout_structure' => 'framing and zone balance only; adapt cleanly to the new LAYOUT MAP',
                    default            => 'brush style, surface texture and motif rendering only; do not copy sample objects, logos or text',
                },
            ];
        }

        return $resolved;
    }

    /**
     * CHỨC NĂNG: Ánh xạ ngăn chất liệu sang nhóm DNA kiểm quyền và vai trò ảnh.
     * INPUT: ?string $category. OUTPUT: array{0: string, 1: string}.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveSectionAndRole(?string $category): array
    {
        return match ($category) {
            VisualIngredientCategory::Typography->value        => ['typography', 'typography_style'],
            VisualIngredientCategory::LayoutFrame->value       => ['composition', 'layout_structure'],
            VisualIngredientCategory::BackgroundTexture->value => ['environment', 'style_texture'],
            VisualIngredientCategory::DecorationMotif->value   => ['decoration', 'style_texture'],
            default                                            => ['reference', 'style_texture'],
        };
    }

    /**
     * CHỨC NĂNG: Tạo khóa chống trùng gồm `media_asset_id` và vùng cắt hiệu lực.
     * INPUT: int $mediaAssetId, ?array $effectiveCrop. OUTPUT: string.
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
     * CHỨC NĂNG: Mở stream đọc ảnh, cắt sang JPEG nếu có `effectiveCrop` hoặc giữ byte gốc.
     * INPUT: VisualReference, ID media, trần byte, crop hiệu lực, processor. OUTPUT: ?array{mime: string, data: string}.
     * SIDE EFFECT: Đọc stream Media; luôn đóng stream và ghi Log::warning khi lỗi.
     *
     * @param  array<string, mixed>|null  $effectiveCrop
     * @return array{mime: string, data: string}|null
     */
    private function readAttachment(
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
            Log::warning('VisualStyle skipped unreadable visual reference for media.generate_image', [
                'reference_id'   => $ref->id,
                'media_asset_id' => $mediaAssetId,
                'error'          => $e->getMessage(),
            ]);

            return null;
        }
    }
}
