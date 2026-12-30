<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_style_embeddings` — Lưu chỉ mục vector
 * ngữ nghĩa 8 DNA (dạng nhị phân float32 `pack('g*')`) cô lập hoàn toàn
 * khỏi bảng Q&A (`ai_learning_vectors`), đảm bảo không chứa `content_exclusions`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu số nguyên và `metadata_json`.
 * - style() / reference(): quan hệ `BelongsTo` về Style và Ảnh tham chiếu.
 * - scopeForEntityTypes() / scopeForDesignType() / scopeForProfile()
 *   / scopeForIngredientCategories() / scopeRequireStyle(): bộ lọc truy vấn.
 * - packVector() / unpackVector(): nén/giải nén mảng số thực sang float32 little-endian.
 * =====================================================================
 */
class VisualStyleEmbedding extends Model
{
    public const TYPE_STYLE_DNA = 'visual_style_dna';
    public const TYPE_REFERENCE_DNA = 'visual_reference_dna';

    protected $table = 'visual_style_embeddings';

    protected $fillable = [
        'entity_type',
        'entity_id',
        'visual_style_id',
        'visual_reference_id',
        'style_version_number',
        'design_type',
        'profile_key',
        'dimensions',
        'content_hash',
        'indexed_text',
        'metadata_json',
        'vector_blob',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu cột số học và JSON metadata cho bản ghi vector.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'entity_id'            => 'integer',
            'visual_style_id'      => 'integer',
            'visual_reference_id'  => 'integer',
            'style_version_number' => 'integer',
            'dimensions'           => 'integer',
            'metadata_json'        => 'array',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ về hồ sơ `VisualStyle` tương ứng (nullable với vector chỉ gắn reference).
     * INPUT : không. OUTPUT: BelongsTo<VisualStyle, VisualStyleEmbedding>. SIDE EFFECT: không.
     */
    public function style(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'visual_style_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ về ảnh tham chiếu `VisualReference` tương ứng (nullable với vector cấp Style).
     * INPUT : không. OUTPUT: BelongsTo<VisualReference, VisualStyleEmbedding>. SIDE EFFECT: không.
     */
    public function reference(): BelongsTo
    {
        return $this->belongsTo(VisualReference::class, 'visual_reference_id');
    }

    /**
     * CHỨC NĂNG: Lọc theo danh sách `entity_type` (`visual_style_dna`, `visual_reference_dna`).
     * INPUT : Builder $query, list<string> $entityTypes. OUTPUT: Builder. SIDE EFFECT: không.
     *
     * @param  list<string>  $entityTypes
     */
    public function scopeForEntityTypes(Builder $query, array $entityTypes): Builder
    {
        return $query->whereIn('entity_type', $entityTypes);
    }

    /**
     * CHỨC NĂNG: Lọc theo loại thiết kế (`design_type`) nếu được truyền.
     * INPUT : Builder $query, ?string $designType. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeForDesignType(Builder $query, ?string $designType): Builder
    {
        if ($designType === null || trim($designType) === '') {
            return $query;
        }

        return $query->where('design_type', trim($designType));
    }

    /**
     * CHỨC NĂNG: Lọc theo khóa hồ sơ model embedding (`profile_key`).
     * INPUT : Builder $query, ?string $profileKey. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeForProfile(Builder $query, ?string $profileKey): Builder
    {
        if ($profileKey === null || trim($profileKey) === '') {
            return $query;
        }

        return $query->where('profile_key', trim($profileKey));
    }

    /**
     * CHỨC NĂNG: Lọc vector của ảnh tham chiếu thuộc danh sách ngăn chất liệu (`library_shared`, chưa `revoked`).
     * INPUT : Builder $query, ?array<int, string> $ingredientCategories. OUTPUT: Builder. SIDE EFFECT: không.
     *
     * @param  array<int, string>|null  $ingredientCategories
     */
    public function scopeForIngredientCategories(Builder $query, ?array $ingredientCategories): Builder
    {
        if ($ingredientCategories === null) {
            return $query;
        }

        $categories = array_values(array_unique(array_filter(
            array_map(static fn ($c): string => trim((string) $c), $ingredientCategories),
            static fn (string $c): bool => $c !== '',
        )));

        if ($categories === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('reference', static function (Builder $refQuery) use ($categories): void {
            $refQuery
                ->whereIn('ingredient_category', $categories)
                ->where('usage_scope', VisualReferenceUsageScope::LibraryShared->value)
                ->where('status', '!=', VisualReference::STATUS_REVOKED);
        });
    }

    /**
     * CHỨC NĂNG: Chỉ lấy các bản ghi vector có gắn `visual_style_id` khi `$requireStyle = true`.
     * INPUT : Builder $query, bool $requireStyle. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeRequireStyle(Builder $query, bool $requireStyle = true): Builder
    {
        return $requireStyle ? $query->whereNotNull('visual_style_id') : $query;
    }

    /**
     * CHỨC NĂNG: Nén mảng float thành nhị phân IEEE-754 float32 little-endian (4 byte / chiều).
     * INPUT : list<float> $vector. OUTPUT: string. SIDE EFFECT: không.
     *
     * @param  list<float>  $vector
     */
    public static function packVector(array $vector): string
    {
        if ($vector === []) {
            return '';
        }

        return pack('g*', ...array_map(static fn ($v): float => (float) $v, $vector));
    }

    /**
     * CHỨC NĂNG: Giải nén cột `vector_blob` thành mảng số thực float chuẩn.
     * INPUT : không. OUTPUT: list<float>. SIDE EFFECT: không.
     *
     * @return list<float>
     */
    public function unpackVector(): array
    {
        $raw = $this->vector_blob;
        if (is_resource($raw)) {
            $raw = stream_get_contents($raw) ?: '';
        }
        if (! is_string($raw) || $raw === '' || strlen($raw) % 4 !== 0) {
            return [];
        }

        $unpacked = unpack('g*', $raw);

        return is_array($unpacked) ? array_values(array_map('floatval', $unpacked)) : [];
    }
}
