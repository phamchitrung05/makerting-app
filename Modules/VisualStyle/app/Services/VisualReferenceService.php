<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý vòng đời Ảnh tham chiếu (`VisualReference`):
 * nhập ảnh (bảo vệ riêng tư ảnh khách), đổi vùng crop (tăng revision &
 * đánh dấu stale), phát hiện ảnh trùng/gần trùng qua Python và gắn/gỡ
 * nhiều ảnh vào Style kèm vai trò học riêng biệt.
 * =====================================================================
 */
class VisualReferenceService
{
    public function __construct(
        private readonly VisualStylePythonClient $pythonClient,
    ) {}

    /**
     * CHỨC NĂNG: Tạo mới 1 bản ghi `VisualReference`.
     * Ảnh từ khách hàng (`source_type = customer`) tự mặc định `usage_scope = case_only`
     * và `allow_image_gen_ref = false` trừ khi nhân viên chủ động cấp quyền lại.
     *
     * @param  array<string, mixed>  $data
     */
    public function createReference(array $data, ?int $userId = null): VisualReference
    {
        $sourceType = in_array((string) ($data['source_type'] ?? ''), VisualReferenceSource::values(), true)
            ? (string) $data['source_type']
            : VisualReferenceSource::Upload->value;

        $defaultScope = $sourceType === VisualReferenceSource::Customer->value
            ? VisualReferenceUsageScope::CaseOnly->value
            : VisualReferenceUsageScope::LibraryShared->value;

        $usageScope = in_array((string) ($data['usage_scope'] ?? ''), VisualReferenceUsageScope::values(), true)
            ? (string) $data['usage_scope']
            : $defaultScope;

        $allowImageGen = array_key_exists('allow_image_gen_ref', $data)
            ? (bool) $data['allow_image_gen_ref']
            : ($usageScope === VisualReferenceUsageScope::LibraryShared->value);

        $cropRect = $this->normalizeCropRect($data['crop_rect'] ?? $data['crop_rect_json'] ?? null);

        return VisualReference::query()->create([
            'media_asset_id'       => isset($data['media_asset_id']) ? (int) $data['media_asset_id'] : null,
            'source_type'          => $sourceType,
            'source_url'           => isset($data['source_url']) ? trim((string) $data['source_url']) ?: null : null,
            'source_note'          => isset($data['source_note']) ? trim((string) $data['source_note']) ?: null : null,
            'usage_scope'          => $usageScope,
            'allow_image_gen_ref'  => $allowImageGen,
            'crop_rect_json'       => $cropRect,
            'duplicate_family_key' => isset($data['duplicate_family_key']) ? trim((string) $data['duplicate_family_key']) ?: null : null,
            'revision'             => 1,
            'status'               => VisualReference::STATUS_PENDING,
            'created_by'           => $userId,
        ]);
    }

    /**
     * CHỨC NĂNG: Cập nhật vùng crop của ảnh tham chiếu -> tăng `revision`
     * và đánh dấu các kết quả phân tích cũ là `is_stale = true` để job cũ về
     * muộn không ghi đè bản mới.
     *
     * @param  array{x: float, y: float, width: float, height: float}|null  $cropRect
     */
    public function updateCrop(VisualReference $reference, ?array $cropRect): VisualReference
    {
        $normalized = $this->normalizeCropRect($cropRect);

        return DB::transaction(static function () use ($reference, $normalized): VisualReference {
            $nextRevision = ((int) $reference->revision) + 1;

            VisualReferenceAnalysis::query()
                ->where('visual_reference_id', $reference->id)
                ->update(['is_stale' => true]);

            $reference->update([
                'crop_rect_json' => $normalized,
                'revision'       => $nextRevision,
                'status'         => VisualReference::STATUS_PENDING,
            ]);

            return $reference->fresh();
        });
    }

    /**
     * CHỨC NĂNG: Tìm ảnh trùng chính xác / gần trùng với `$reference` trong kho hiện có.
     *
     * @return array{exact_duplicates: list<array<string, mixed>>, near_duplicates: list<array<string, mixed>>, elapsed_ms: float}
     */
    public function findDuplicatesFor(VisualReference $reference, int $maxHammingDistance = 8): array
    {
        if (! $reference->sha256 && ! $reference->phash && ! $reference->dhash) {
            return ['exact_duplicates' => [], 'near_duplicates' => [], 'elapsed_ms' => 0.0];
        }

        $others = VisualReference::query()
            ->where('id', '!=', $reference->id)
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->where(static function ($q): void {
                $q->whereNotNull('sha256')->orWhereNotNull('phash')->orWhereNotNull('dhash');
            })
            ->limit(1000)
            ->get(['id', 'sha256', 'phash', 'dhash']);

        $candidates = $others->map(static fn (VisualReference $r): array => [
            'id'     => (int) $r->id,
            'sha256' => $r->sha256,
            'phash'  => $r->phash,
            'dhash'  => $r->dhash,
        ])->values()->all();

        return $this->pythonClient->checkDuplicates(
            [
                'sha256' => $reference->sha256,
                'phash'  => $reference->phash,
                'dhash'  => $reference->dhash,
            ],
            $candidates,
            $maxHammingDistance,
        );
    }

    /**
     * CHỨC NĂNG: Gắn (hoặc cập nhật vai trò) 1 ảnh tham chiếu vào 1 Visual Style.
     *
     * @param  array<string, mixed>  $options
     */
    public function attachToStyle(
        VisualStyle $style,
        VisualReference $reference,
        array $options = [],
        ?int $userId = null,
    ): VisualStyleReference {
        $roleValue = (string) ($options['role'] ?? VisualReferenceRole::Overall->value);
        $role = VisualReferenceRole::tryFrom($roleValue)
            ?? throw new InvalidArgumentException("Vai trò ảnh tham chiếu '{$roleValue}' không hợp lệ.");

        $isNegative = $role === VisualReferenceRole::NegativeExample
            || (bool) ($options['is_negative_example'] ?? false);

        $allowedTraits = is_array($options['allowed_traits'] ?? $options['allowed_traits_json'] ?? null)
            ? array_values(array_unique(array_filter(
                array_map('strval', $options['allowed_traits'] ?? $options['allowed_traits_json']),
                static fn (string $v): bool => $v !== '',
            )))
            : ($isNegative ? [] : $role->defaultAllowedTraits());

        $reviewState = in_array((string) ($options['review_state'] ?? ''), [
            VisualStyleReference::REVIEW_PENDING,
            VisualStyleReference::REVIEW_APPROVED,
            VisualStyleReference::REVIEW_REJECTED,
        ], true)
            ? (string) $options['review_state']
            : VisualStyleReference::REVIEW_APPROVED;

        $nextOrder = isset($options['sort_order'])
            ? (int) $options['sort_order']
            : ((int) (VisualStyleReference::query()->where('visual_style_id', $style->id)->max('sort_order') ?? -1)) + 1;

        return VisualStyleReference::query()->updateOrCreate(
            [
                'visual_style_id'     => (int) $style->id,
                'visual_reference_id' => (int) $reference->id,
            ],
            [
                'role'                => $role->value,
                'allowed_traits_json' => $allowedTraits,
                'is_negative_example' => $isNegative,
                'review_state'        => $reviewState,
                'sort_order'          => $nextOrder,
                'note'                => isset($options['note']) ? trim((string) $options['note']) ?: null : null,
                'added_by'            => $userId,
            ],
        );
    }

    /**
     * CHỨC NĂNG: Gỡ liên kết ảnh khỏi Style (giữ nguyên bản ghi ảnh gốc `visual_references`).
     */
    public function detachFromStyle(VisualStyle $style, VisualReference $reference): bool
    {
        return VisualStyleReference::query()
            ->where('visual_style_id', $style->id)
            ->where('visual_reference_id', $reference->id)
            ->delete() > 0;
    }

    /**
     * @param  array<string, mixed>|null  $rect
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    public function normalizeCropRect(?array $rect): ?array
    {
        if (! is_array($rect)) {
            return null;
        }
        if (! isset($rect['x'], $rect['y'], $rect['width'], $rect['height'])) {
            return null;
        }

        $x = max(0.0, min(1.0, (float) $rect['x']));
        $y = max(0.0, min(1.0, (float) $rect['y']));
        $w = max(0.01, min(1.0 - $x, (float) $rect['width']));
        $h = max(0.01, min(1.0 - $y, (float) $rect['height']));

        return [
            'x'      => round($x, 4),
            'y'      => round($y, 4),
            'width'  => round($w, 4),
            'height' => round($h, 4),
        ];
    }
}
