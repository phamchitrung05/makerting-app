<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualReferenceSource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_references` — Ảnh tham chiếu độc lập
 * tách khỏi Visual Style để tái sử dụng cho nhiều Style, lưu vùng crop,
 * revision, hash chống trùng lặp và số đo Python.
 * =====================================================================
 */
class VisualReference extends Model
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_ANALYZING = 'analyzing';
    public const STATUS_READY     = 'ready';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_REVOKED   = 'revoked';

    protected $table = 'visual_references';

    protected $fillable = [
        'media_asset_id',
        'title',
        'ingredient_category',
        'source_type',
        'source_url',
        'external_source_id',
        'pinterest_board_id',
        'order_id',
        'source_note',
        'search_description',
        'tags_json',
        'usage_scope',
        'allow_image_gen_ref',
        'crop_rect_json',
        'revision',
        'sha256',
        'phash',
        'dhash',
        'duplicate_family_key',
        'python_metrics_json',
        'status',
        'indexed_at',
        'created_by',
    ];

    protected $attributes = [
        'ingredient_category' => 'full_design',
        'source_type'         => 'upload',
        'usage_scope'         => 'library_shared',
        'allow_image_gen_ref' => true,
        'revision'            => 1,
        'status'              => self::STATUS_READY,
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'media_asset_id'      => 'integer',
            'pinterest_board_id'  => 'integer',
            'order_id'            => 'integer',
            'tags_json'           => 'array',
            'allow_image_gen_ref' => 'boolean',
            'crop_rect_json'      => 'array',
            'revision'            => 'integer',
            'python_metrics_json' => 'array',
            'indexed_at'          => 'datetime',
            'created_by'          => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Lọc theo nguồn cho danh sách Kho chất liệu. Ảnh tự chuyển từ Visual Style (`legacy`)
     * bị ẩn mặc định, chỉ hiện khi chọn đúng nguồn đó hoặc khi `$includeStyleImages = true`.
     * INPUT : Builder $query, ?string $sourceType, bool $includeStyleImages. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeForLibrary(Builder $query, ?string $sourceType = null, bool $includeStyleImages = false): Builder
    {
        $legacy = VisualReferenceSource::Legacy->value;

        if ($sourceType === $legacy) {
            return $query->where('source_type', $legacy);
        }

        return $includeStyleImages ? $query : $query->where('source_type', '!=', $legacy);
    }

    /** CHỨC NĂNG: File ảnh trong Media. */
    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_asset_id');
    }

    /** CHỨC NĂNG: Các liên kết từ ảnh tới Style. */
    public function styleLinks(): HasMany
    {
        return $this->hasMany(VisualStyleReference::class, 'visual_reference_id');
    }

    /** CHỨC NĂNG: Các Style đang dùng ảnh này. */
    public function styles(): BelongsToMany
    {
        return $this->belongsToMany(VisualStyle::class, 'visual_style_references', 'visual_reference_id', 'visual_style_id')
            ->withPivot(['role', 'allowed_traits_json', 'is_negative_example', 'review_state', 'sort_order', 'note', 'added_by'])
            ->withTimestamps();
    }

    /** CHỨC NĂNG: Toàn bộ lần phân tích DNA của ảnh. */
    public function analyses(): HasMany
    {
        return $this->hasMany(VisualReferenceAnalysis::class, 'visual_reference_id')
            ->orderByDesc('reference_revision')
            ->orderByDesc('id');
    }

    /**
     * CHỨC NĂNG: Lần phân tích DNA mới nhất còn hiệu lực.
     * Lọc `is_stale` ngay khi chọn ID lớn nhất, để lần giải mã hỏng do đổi vùng cắt
     * giữa chừng không che mất bản còn dùng được trước đó.
     */
    public function latestAnalysis(): HasOne
    {
        return $this->hasOne(VisualReferenceAnalysis::class, 'visual_reference_id')
            ->ofMany(['id' => 'max'], static fn (Builder $query) => $query->where('is_stale', false));
    }

    /** Các bản ghi chỉ mục vector ngữ nghĩa của ảnh tham chiếu này (Task 2.1). */
    public function embeddings(): HasMany
    {
        return $this->hasMany(VisualStyleEmbedding::class, 'visual_reference_id');
    }
}
