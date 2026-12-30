<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_customer_taste_profiles` — Lưu hồ sơ gu
 * thẩm mỹ tích lũy theo từng `customer_id` (unique) để ưu tiên gợi ý
 * phong cách, nguyên liệu và bảng màu ở các lần thiết kế tiếp theo.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu ID, các mảng JSON gu thẩm mỹ, số lần chốt và thời gian.
 * - lastSelectedPack(): quan hệ `BelongsTo` tới bộ phương án chốt gần nhất.
 * - scopeForCustomer(): lọc hồ sơ gu theo `customer_id`.
 * =====================================================================
 */
class VisualCustomerTasteProfile extends Model
{
    protected $table = 'visual_customer_taste_profiles';

    protected $fillable = [
        'customer_id',
        'preferred_design_types_json',
        'preferred_style_ids_json',
        'preferred_ingredient_ids_json',
        'preferred_palette_hex_json',
        'disliked_traits_json',
        'taste_summary',
        'selection_count',
        'last_selected_pack_id',
        'last_selected_at',
    ];

    protected $attributes = [
        'selection_count' => 0,
    ];

    /**
     * CHỨC NĂNG: Ép kiểu ID, các cột JSON gu thẩm mỹ, bộ đếm và thời gian.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'customer_id'                   => 'integer',
            'preferred_design_types_json'   => 'array',
            'preferred_style_ids_json'      => 'array',
            'preferred_ingredient_ids_json' => 'array',
            'preferred_palette_hex_json'    => 'array',
            'disliked_traits_json'          => 'array',
            'selection_count'               => 'integer',
            'last_selected_pack_id'         => 'integer',
            'last_selected_at'              => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ tới bộ phương án gần nhất mà khách đã chốt mẫu.
     * INPUT : không. OUTPUT: BelongsTo<VisualExplorationPack, VisualCustomerTasteProfile>. SIDE EFFECT: không.
     */
    public function lastSelectedPack(): BelongsTo
    {
        return $this->belongsTo(VisualExplorationPack::class, 'last_selected_pack_id');
    }

    /**
     * CHỨC NĂNG: Lọc hồ sơ gu thẩm mỹ theo `customer_id`.
     * INPUT : Builder $query, int $customerId. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeForCustomer(Builder $query, int $customerId): Builder
    {
        return $query->where('customer_id', $customerId);
    }
}
