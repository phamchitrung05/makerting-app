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
 * - __construct()        : nhận dịch vụ Media, guard và bộ xử lý ảnh.
 * - collect()            : trả danh sách `['mime' => ..., 'data' => base64]`.
 * - collectWithRoles()   : gắn vai trò và chỉ dẫn riêng cho ảnh hợp lệ.
 * - referenceRole()      : xác định vai trò theo nhóm DNA/ngăn chất liệu.
 * - shouldSkipLayoutReference(): bỏ bố cục mẫu lệch mật độ chữ của brief mới.
 * - countPrintableLines(): đếm dòng chữ thật theo danh sách khóa của compiler.
 * - extractRefSections() : trích map `refId => section` không trùng.
 * - buildDedupeKey()     : tạo khóa chống trùng gồm `media_asset_id` và vùng cắt hiệu lực.
 * - readImageAttachment(): đọc stream ảnh, cắt sang JPEG nếu có vùng cắt hoặc giữ nguyên byte gốc.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: variant. OUTPUT: ảnh base64 có/không kèm vai trò; đọc DB và stream Media.
 * =====================================================================
 */
class VisualExplorationReferenceImageCollector
{
    /** CHỨC NĂNG: Nhận phụ thuộc DI. INPUT: Media, guard, processor. OUTPUT: collector. */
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
        return array_map(static fn (array $image): array => [
            'mime' => $image['mime'], 'data' => $image['data'],
        ], $this->collectWithRoles($variant));
    }

    /**
     * CHỨC NĂNG: Thu ảnh hợp lệ, loại bố cục lệch mật độ chữ và gắn chỉ dẫn học mẫu.
     * INPUT: variant. OUTPUT: danh sách ảnh kèm role, section và instruction.
     * SIDE EFFECT: nạp quan hệ theo lô, đọc Media; ghi log nếu stream lỗi.
     * @return list<array{mime: string, data: string, role: string, section: string, instruction: string}>
     */
    public function collectWithRoles(VisualExplorationVariant $variant): array
    {
        $maxImages = max(0, (int) config('visualstyle.exploration.max_reference_images', 3));
        $maxBytes = max(1, (int) config('visualstyle.analysis.max_reference_bytes', 8 * 1024 * 1024));
        $refSectionMap = $this->extractRefSections($variant->dna_sources_json);

        if ($maxImages === 0 || $refSectionMap === []) {
            return [];
        }

        $references = VisualReference::query()
            ->with(['mediaAsset.media', 'latestAnalysis'])
            ->whereIn('id', array_keys($refSectionMap))
            ->get()
            ->keyBy('id');
        $variant->loadMissing(['pack', 'mix']);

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
            $role = $this->referenceRole($section, $ref);
            if ($role === 'layout_structure' && $this->shouldSkipLayoutReference($ref, $variant)) {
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
                $images[] = $attachment + [
                    'role' => $role,
                    'section' => $section,
                    'instruction' => match ($role) {
                        'typography_style' => 'lettering stroke and typography feel only; render the new EXACT TEXT instead of sample text',
                        'layout_structure' => 'framing and zone balance only; adapt cleanly to the new LAYOUT MAP',
                        default => 'brush style, surface texture and motif rendering only; do not copy sample objects, logos or text',
                    },
                ];
            }
        }

        return $images;
    }

    /** CHỨC NĂNG: Gán vai trò ảnh. INPUT: section, reference. OUTPUT: một trong ba vai trò. */
    private function referenceRole(string $section, VisualReference $ref): string
    {
        if (in_array($section, ['composition', 'layout_frame'], true) || $ref->ingredient_category === 'layout_frame') {
            return 'layout_structure';
        }

        return $section === 'typography' || $ref->ingredient_category === 'typography'
            ? 'typography_style' : 'style_texture';
    }

    /**
     * CHỨC NĂNG: Chặn ảnh bố cục mẫu có mật độ chữ đối nghịch yêu cầu mới.
     * INPUT: reference và variant đã nạp quan hệ. OUTPUT: bool; không truy vấn thêm.
     */
    private function shouldSkipLayoutReference(VisualReference $ref, VisualExplorationVariant $variant): bool
    {
        $analysis = $ref->latestAnalysis;
        $sampleDensity = $analysis?->ingredient_dna_json['fields']['text_density']
            ?? $analysis?->raw_dna_json['composition']['text_density'] ?? null;
        $targetDensity = $variant->mix?->resolved_dna_json['composition']['text_density'] ?? null;
        $brief = $variant->mix?->brief_json ?? $variant->pack?->brief_json ?? [];

        return ($sampleDensity === 'minimal' && ($targetDensity === 'dense' || $this->countPrintableLines($brief) >= 4))
            || ($sampleDensity === 'dense' && $targetDensity === 'minimal');
    }

    /** CHỨC NĂNG: Đếm dòng in, bỏ hướng dẫn và boolean. INPUT: brief. OUTPUT: số dòng không rỗng. */
    private function countPrintableLines(mixed $brief): int
    {
        $count = 0;
        foreach (is_array($brief) ? $brief : [] as $key => $value) {
            $key = is_string($key) ? strtolower(trim($key)) : '';
            if (! in_array($key, VisualExplorationPromptCompiler::PRINTABLE_BRIEF_KEYS, true)) {
                continue;
            }
            $items = $key === 'extra_texts' && is_array($value) ? $value : [$value];
            foreach ($items as $item) {
                if (is_scalar($item) && ! is_bool($item)) {
                    $count += count(array_filter(preg_split('/\R/u', (string) $item) ?: [],
                        static fn (string $line): bool => trim($line) !== ''));
                }
            }
        }

        return $count;
    }

    /** CHỨC NĂNG: Trích map refId => section theo thứ tự. INPUT: dnaSources. OUTPUT: map duy nhất. */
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
     * INPUT: ID media, crop hiệu lực. OUTPUT: khóa chuỗi duy nhất theo ảnh/vùng.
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
     * INPUT: variant/reference, ID media, giới hạn byte, crop, processor. OUTPUT: ảnh hoặc null.
     * SIDE EFFECT: đọc stream, ghi log khi lỗi; luôn đóng stream đã mở.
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
