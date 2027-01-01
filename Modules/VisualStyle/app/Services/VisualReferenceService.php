<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý vòng đời Ảnh tham chiếu (`VisualReference`):
 * nhập ảnh (bảo vệ riêng tư ảnh khách), đổi vùng crop (tăng revision &
 * đánh dấu stale), thu hồi/đổi quyền sử dụng (tự đồng bộ chỉ mục vector),
 * phát hiện ảnh trùng/gần trùng qua Python và gắn/gỡ nhiều ảnh vào Style.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), resolveEmbeddingService(): Nhận dịch vụ đo và đồng bộ chỉ mục.
 * - createReference(), updateCrop(), normalizeCropRect(): Tạo chất liệu và xử lý vùng cắt.
 * - findDuplicatesFor(), attachToStyle(), detachFromStyle(): Kiểm tra trùng và gắn/gỡ ảnh.
 * - updatePermissions(), revokeReference(): Quản lý quyền sử dụng ảnh.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Chất liệu, thuộc tính, quyền và hồ sơ liên quan.
 * - OUTPUT: Bản ghi trong kho hoặc kết quả kiểm tra trùng.
 * =====================================================================
 */
class VisualReferenceService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualStylePythonClient $pythonClient,
        private readonly ?VisualStyleEmbeddingService $embeddingService = null,
    ) {}

    /**
     * CHỨC NĂNG: Tạo chất liệu, luôn khóa ảnh tạo sinh của ngăn Bảng màu.
     * INPUT: Thuộc tính và người tạo. OUTPUT: Chất liệu mới.
     * SIDE EFFECT: Ghi DB. EXCEPTION/TRANSACTION: Dùng giao dịch của bên gọi nếu có.
     * - Ảnh khách gửi (`customer`): mặc định `usage_scope = case_only`, `allow_image_gen_ref = false`.
     * - Mẫu khách đã chốt (`approved_order`) & ảnh sưu tầm (`pinterest` / `web_search`): mặc định
     *   `usage_scope = library_shared`, `allow_image_gen_ref = false` (chỉ học DNA, không đính kèm ảnh gốc).
     *
     * @param  array<string, mixed>  $data
     */
    public function createReference(array $data, ?int $userId = null): VisualReference
    {
        $sourceEnum = VisualReferenceSource::tryFrom((string) ($data['source_type'] ?? ''))
            ?? VisualReferenceSource::Upload;
        $sourceType = $sourceEnum->value;

        $categoryEnum = VisualIngredientCategory::tryFrom((string) ($data['ingredient_category'] ?? ''))
            ?? VisualIngredientCategory::FullDesign;

        $defaultScope = $sourceEnum === VisualReferenceSource::Customer
            ? VisualReferenceUsageScope::CaseOnly->value
            : VisualReferenceUsageScope::LibraryShared->value;

        $usageScope = in_array((string) ($data['usage_scope'] ?? ''), VisualReferenceUsageScope::values(), true)
            ? (string) $data['usage_scope']
            : $defaultScope;

        $allowImageGen = array_key_exists('allow_image_gen_ref', $data) && $data['allow_image_gen_ref'] !== null
            ? (bool) $data['allow_image_gen_ref']
            : ($usageScope === VisualReferenceUsageScope::LibraryShared->value && $sourceEnum->defaultAllowImageGenRef());

        $cropRect = $this->normalizeCropRect($data['crop_rect'] ?? $data['crop_rect_json'] ?? null);
        $tags = is_array($data['tags_json'] ?? $data['tags'] ?? null)
            ? array_values(array_unique(array_filter(
                array_map(static fn ($t): string => trim((string) $t), $data['tags_json'] ?? $data['tags']),
                static fn (string $t): bool => $t !== '',
            )))
            : null;

        return VisualReference::query()->create([
            'media_asset_id'       => isset($data['media_asset_id']) ? (int) $data['media_asset_id'] : null,
            'title'                => isset($data['title']) ? (mb_substr(trim((string) $data['title']), 0, 180) ?: null) : null,
            'ingredient_category'  => $categoryEnum->value,
            'source_type'          => $sourceType,
            'source_url'           => isset($data['source_url']) ? trim((string) $data['source_url']) ?: null : null,
            'external_source_id'   => isset($data['external_source_id']) ? trim((string) $data['external_source_id']) ?: null : null,
            'pinterest_board_id'   => isset($data['pinterest_board_id']) ? (int) $data['pinterest_board_id'] : null,
            'order_id'             => isset($data['order_id']) ? (int) $data['order_id'] : null,
            'source_note'          => isset($data['source_note']) ? trim((string) $data['source_note']) ?: null : null,
            'tags_json'            => $tags !== [] ? $tags : null,
            'usage_scope'          => $usageScope,
            'allow_image_gen_ref'  => $categoryEnum !== VisualIngredientCategory::ColorPalette && $allowImageGen,
            'crop_rect_json'       => $cropRect,
            'sha256'               => isset($data['sha256']) ? trim((string) $data['sha256']) ?: null : null,
            'phash'                => isset($data['phash']) ? trim((string) $data['phash']) ?: null : null,
            'dhash'                => isset($data['dhash']) ? trim((string) $data['dhash']) ?: null : null,
            'duplicate_family_key' => isset($data['duplicate_family_key']) ? trim((string) $data['duplicate_family_key']) ?: null : null,
            'python_metrics_json'  => is_array($data['python_metrics_json'] ?? null) ? $data['python_metrics_json'] : null,
            'revision'             => 1,
            'status'               => isset($data['status']) && is_string($data['status']) ? $data['status'] : VisualReference::STATUS_PENDING,
            'created_by'           => $userId,
        ]);
    }

    /**
     * CHỨC NĂNG: Cập nhật vùng crop của ảnh tham chiếu -> tăng `revision`,
     * đánh dấu các kết quả phân tích cũ là `is_stale = true` và xóa `indexed_at`
     * để job cũ về muộn không ghi đè bản mới.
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

            $payload = [
                'crop_rect_json' => $normalized,
                'revision'       => $nextRevision,
                'status'         => VisualReference::STATUS_PENDING,
            ];
            if (Schema::hasColumn('visual_references', 'indexed_at')) {
                $payload['indexed_at'] = null;
            }

            $reference->update($payload);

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
        $defaultRole = VisualIngredientCategory::tryFrom((string) ($reference->ingredient_category ?? ''))
            ?->defaultRole()
            ?? VisualReferenceRole::Overall;
        $roleValue = isset($options['role']) && trim((string) $options['role']) !== ''
            ? (string) $options['role']
            : $defaultRole->value;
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
        $deleted = VisualStyleReference::query()
            ->where('visual_style_id', $style->id)
            ->where('visual_reference_id', $reference->id)
            ->delete() > 0;

        if ($deleted) {
            $this->resolveEmbeddingService()?->syncStyle($style->fresh(), includeReferences: false);
        }

        return $deleted;
    }

    /**
     * CHỨC NĂNG: Cập nhật quyền sử dụng (`usage_scope`, `allow_image_gen_ref`) hoặc thu hồi
     *            ảnh tham chiếu, giữ khóa ảnh tạo sinh cho bảng màu và đồng bộ chỉ mục.
     * EXCEPTION/TRANSACTION: Cập nhật quyền trước khi đồng bộ vector.
     * INPUT : VisualReference $reference, array<string, mixed> $data.
     * OUTPUT: VisualReference. SIDE EFFECT: cập nhật DB & xóa/đồng bộ `visual_style_embeddings`.
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePermissions(VisualReference $reference, array $data): VisualReference
    {
        $revoke = (bool) ($data['revoke'] ?? false);
        $patch = [];

        if ($revoke) {
            $patch['status'] = VisualReference::STATUS_REVOKED;
            $patch['usage_scope'] = VisualReferenceUsageScope::CaseOnly->value;
            $patch['allow_image_gen_ref'] = false;
        } else {
            if (isset($data['usage_scope']) && in_array((string) $data['usage_scope'], VisualReferenceUsageScope::values(), true)) {
                $patch['usage_scope'] = (string) $data['usage_scope'];
                if ($patch['usage_scope'] !== VisualReferenceUsageScope::LibraryShared->value && ! array_key_exists('allow_image_gen_ref', $data)) {
                    $patch['allow_image_gen_ref'] = false;
                }
            }
            if (array_key_exists('allow_image_gen_ref', $data)) {
                $patch['allow_image_gen_ref'] = $reference->ingredient_category !== VisualIngredientCategory::ColorPalette->value
                    && (bool) $data['allow_image_gen_ref'];
            }
        }

        if (array_key_exists('source_note', $data)) {
            $patch['source_note'] = $data['source_note'] !== null ? (trim((string) $data['source_note']) ?: null) : null;
        }

        if ($patch !== []) {
            $reference->update($patch);
        }

        $fresh = $reference->fresh();
        if ($fresh !== null) {
            $this->resolveEmbeddingService()?->handleReferencePermissionChanged($fresh);
        }

        return $fresh ?? $reference;
    }

    /**
     * CHỨC NĂNG: Thu hồi quyền sử dụng 1 ảnh tham chiếu (đặt `status = revoked`, `case_only`,
     *            `allow_image_gen_ref = false`) và xóa ngay vector của ảnh khỏi chỉ mục tìm kiếm.
     * INPUT : VisualReference $reference, ?string $reason. OUTPUT: VisualReference. SIDE EFFECT: ghi DB & xóa vector.
     */
    public function revokeReference(VisualReference $reference, ?string $reason = null): VisualReference
    {
        $payload = ['revoke' => true];
        if ($reason !== null && trim($reason) !== '') {
            $payload['source_note'] = trim($reason);
        }

        return $this->updatePermissions($reference, $payload);
    }

    /**
     * CHỨC NĂNG: Lấy `VisualStyleEmbeddingService` từ DI hoặc container (an toàn khi chưa bind).
     * INPUT : không. OUTPUT: ?VisualStyleEmbeddingService. SIDE EFFECT: không.
     */
    private function resolveEmbeddingService(): ?VisualStyleEmbeddingService
    {
        if ($this->embeddingService !== null) {
            return $this->embeddingService;
        }

        return app()->bound(VisualStyleEmbeddingService::class)
            ? app(VisualStyleEmbeddingService::class)
            : null;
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
