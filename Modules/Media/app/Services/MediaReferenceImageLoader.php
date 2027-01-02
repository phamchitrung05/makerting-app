<?php

namespace Modules\Media\Services;

use InvalidArgumentException;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Contracts\VisualReferenceImageResolverContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ nạp và chuẩn hóa ảnh tham chiếu cho `media.generate_image`
 * (`MediaReferenceImageLoader`), kết hợp cả `visual_reference_ids` (đa ảnh cắt
 * `crop_rect` kèm vai trò qua `VisualReferenceImageResolverContract`) và
 * `reference_media_id` đơn lẻ (tương thích ngược).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct()          : nhận `MediaUsageServiceContract` và resolver tùy chọn.
 * - parseReferenceIds()    : chuẩn hóa `visual_reference_ids` (mảng / JSON / chuỗi phẩy).
 * - load()                 : nạp tối đa 3 ảnh tham chiếu, chống trùng và giữ chỉ dẫn vai trò.
 * - appendRoleNotice()     : nối khối `ATTACHED IMAGES` kèm vai trò đúng vị trí ảnh vào prompt.
 * - loadSingleMediaAsset() : đọc 1 `MediaAsset` trực tiếp, kiểm quyền nhóm kênh và giới hạn 8MB.
 * - resolveVisualResolver(): lấy `VisualReferenceImageResolverContract` từ container nếu có.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `reference_media_id`, `visual_reference_ids` và `channelGroupId`.
 * - OUTPUT: Danh sách ảnh gửi `AiImageRequest`, danh sách vai trò theo chỉ số ảnh và ID đã nạp.
 * =====================================================================
 */
class MediaReferenceImageLoader
{
    public const MAX_REFERENCE_IMAGES = 3;

    private const MAX_REFERENCE_BYTES = 8 * 1024 * 1024;

    private const REFERENCE_NOTICE = 'ATTACHED IMAGES: style references only. Create a new design; do not reproduce their text, logos, people or full layout.';

    /** CHỨC NĂNG: Khởi tạo bộ nạp ảnh tham chiếu. INPUT: dịch vụ Media và resolver tùy chọn. OUTPUT: service. */
    public function __construct(
        private readonly MediaUsageServiceContract $mediaUsage,
        private readonly ?VisualReferenceImageResolverContract $visualResolver = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa tham số `visual_reference_ids` từ mảng, chuỗi JSON
     *            hoặc chuỗi số phân tách dấu phẩy thành danh sách ID dương duy nhất.
     * =====================================================================
     * INPUT : mixed $raw.
     * OUTPUT: list<int>. SIDE EFFECT: không.
     * EXCEPTION: InvalidArgumentException khi định dạng sai hoặc chứa phần tử không hợp lệ.
     * =====================================================================
     *
     * @return list<int>
     */
    public function parseReferenceIds(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        if (is_int($raw)) {
            if ($raw <= 0) {
                throw new InvalidArgumentException('Tham số visual_reference_ids chỉ chấp nhận các ID nguyên dương.');
            }

            return [$raw];
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }

            if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
                $decoded = json_decode($trimmed, true);
                if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || ! array_is_list($decoded)) {
                    throw new InvalidArgumentException('Tham số visual_reference_ids phải là mảng JSON hợp lệ chứa các ID số nguyên dương (vd: [11, 25]).');
                }
                $items = $decoded;
            } else {
                $items = array_map('trim', explode(',', $trimmed));
            }
        } elseif (is_array($raw) && array_is_list($raw)) {
            $items = $raw;
        } else {
            throw new InvalidArgumentException('Tham số visual_reference_ids không hợp lệ; hãy truyền mảng JSON chứa 1–3 ID mẫu (vd: [11, 25]).');
        }

        $ids = [];
        foreach ($items as $item) {
            if ($item === '' || $item === null) {
                continue;
            }
            if (is_bool($item) || (! is_int($item) && ! (is_string($item) && preg_match('/^\d+$/', $item) === 1))) {
                throw new InvalidArgumentException('Tham số visual_reference_ids chỉ chấp nhận các ID số nguyên dương.');
            }
            $id = (int) $item;
            if ($id <= 0) {
                throw new InvalidArgumentException('Tham số visual_reference_ids chỉ chấp nhận các ID lớn hơn 0.');
            }
            if (! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp danh sách ảnh tham chiếu từ `visual_reference_ids` và/hoặc
     *            `reference_media_id` (tối đa 3 ảnh, chống trùng ảnh nguyên khung).
     * =====================================================================
     * INPUT : ?int $referenceMediaId, list<int> $visualReferenceIds, ?int $channelGroupId.
     * OUTPUT: array{
     *     images: list<array<string, string>>,
     *     role_directives: list<array{image_number: int, role: string, instruction: string}>,
     *     resolved_visual_reference_ids: list<int>
     * }.
     * SIDE EFFECT: Đọc DB và stream Media.
     * EXCEPTION: InvalidArgumentException nếu `reference_media_id` không tồn tại, sai nhóm kênh hoặc > 8MB.
     * =====================================================================
     *
     * @param  list<int>  $visualReferenceIds
     * @return array{
     *     images: list<array<string, string>>,
     *     role_directives: list<array{image_number: int, role: string, instruction: string}>,
     *     resolved_visual_reference_ids: list<int>
     * }
     */
    public function load(?int $referenceMediaId, array $visualReferenceIds, ?int $channelGroupId): array
    {
        $images = [];
        $roleDirectives = [];
        $resolvedVisualIds = [];
        $fullAssetIds = [];

        if ($visualReferenceIds !== []) {
            $resolver = $this->resolveVisualResolver();
            if ($resolver !== null) {
                $resolvedItems = $resolver->resolveForGeneration(
                    $visualReferenceIds,
                    $channelGroupId,
                    self::MAX_REFERENCE_IMAGES,
                );
                foreach ($resolvedItems as $item) {
                    if (count($images) >= self::MAX_REFERENCE_IMAGES) {
                        break;
                    }
                    $images[] = [
                        'mime' => $item['mime'],
                        'data' => $item['data'],
                    ];
                    $resolvedVisualIds[] = (int) $item['reference_id'];
                    if (! ($item['has_effective_crop'] ?? false) && (int) ($item['media_asset_id'] ?? 0) > 0) {
                        $fullAssetIds[(int) $item['media_asset_id']] = true;
                    }
                    $roleDirectives[] = [
                        'image_number' => count($images),
                        'role'         => $item['role'],
                        'instruction'  => $item['instruction'],
                    ];
                }
            }
        }

        if ($referenceMediaId !== null) {
            // Luôn xác thực quyền và sự tồn tại của reference_media_id để giữ đúng hợp đồng bảo mật cũ.
            $singleAttachment = $this->loadSingleMediaAsset($referenceMediaId, $channelGroupId);
            if (! isset($fullAssetIds[$referenceMediaId]) && count($images) < self::MAX_REFERENCE_IMAGES) {
                $images[] = $singleAttachment;
            }
        }

        return [
            'images'                        => $images,
            'role_directives'               => $roleDirectives,
            'resolved_visual_reference_ids' => $resolvedVisualIds,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nối khối `ATTACHED IMAGES` và chỉ dẫn vai trò từng ảnh vào
     *            cuối prompt gửi model tạo ảnh (giữ nguyên prompt nếu không có vai trò).
     * =====================================================================
     * INPUT : string $prompt, list<array{image_number: int, role: string, instruction: string}> $roleDirectives.
     * OUTPUT: string. SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  list<array{image_number: int, role: string, instruction: string}>  $roleDirectives
     */
    public function appendRoleNotice(string $prompt, array $roleDirectives): string
    {
        if ($roleDirectives === []) {
            return $prompt;
        }

        $out = $prompt . "\n\n" . self::REFERENCE_NOTICE;
        foreach ($roleDirectives as $directive) {
            $out .= sprintf(
                "\n- Image %d [%s]: %s",
                $directive['image_number'],
                $directive['role'],
                $directive['instruction'],
            );
        }

        return $out;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc 1 `MediaAsset` trực tiếp theo `reference_media_id`, kiểm tra
     *            định dạng ảnh, cô lập `channel_group_id` và giới hạn 8MB.
     * =====================================================================
     * INPUT : int $mediaAssetId, ?int $channelGroupId.
     * OUTPUT: array<string, string>. SIDE EFFECT: đọc stream Media.
     * EXCEPTION: InvalidArgumentException khi ảnh không hợp lệ, sai nhóm kênh hoặc > 8MB.
     * =====================================================================
     *
     * @return array<string, string>
     */
    private function loadSingleMediaAsset(int $mediaAssetId, ?int $channelGroupId): array
    {
        $asset = MediaAsset::query()->find($mediaAssetId);
        if ($asset === null || ! $asset->isImage()) {
            throw new InvalidArgumentException("Ảnh tham chiếu #{$mediaAssetId} không tồn tại hoặc không phải định dạng ảnh.");
        }

        if ($channelGroupId !== null && $asset->channel_group_id !== null && (int) $asset->channel_group_id !== $channelGroupId) {
            throw new InvalidArgumentException("Không có quyền sử dụng ảnh tham chiếu #{$mediaAssetId} thuộc nhóm kênh khác.");
        }

        $stream = $this->mediaUsage->openReadStream($asset->id);

        try {
            $binary = (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        if ($binary === '' || strlen($binary) > self::MAX_REFERENCE_BYTES) {
            throw new InvalidArgumentException("Ảnh tham chiếu #{$mediaAssetId} rỗng hoặc vượt quá giới hạn 8MB.");
        }

        $mediaFile = $asset->mediaFile();
        $mime = ($mediaFile !== null && ! empty($mediaFile->mime_type)) ? $mediaFile->mime_type : 'image/png';

        $item = [
            'mime' => $mime,
            'data' => base64_encode($binary),
        ];

        $url = MediaItemDto::fromModel($asset)->url;
        if (is_string($url) && $url !== '') {
            $item['url'] = $url;
        }

        return $item;
    }

    /** CHỨC NĂNG: Lấy resolver VisualReference từ thuộc tính tiêm hoặc Container. INPUT: không. OUTPUT: ?VisualReferenceImageResolverContract. */
    private function resolveVisualResolver(): ?VisualReferenceImageResolverContract
    {
        if ($this->visualResolver !== null) {
            return $this->visualResolver;
        }

        return app()->bound(VisualReferenceImageResolverContract::class)
            ? app(VisualReferenceImageResolverContract::class)
            : null;
    }
}
