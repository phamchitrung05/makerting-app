<?php

namespace Modules\WritingStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasSlug;
use Modules\CoreAi\Traits\HasAiProvenance;
use Modules\Taxonomy\Traits\HasTaxonomy;
use Modules\WritingStyle\Enums\WritingProfileStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model hồ sơ DNA Văn phong (`WritingProfile`).
 * =====================================================================
 *
 * Lưu hồ sơ văn phong trích xuất từ 1–5 bài mẫu theo chuẩn 7 trục DNA
 * trong `dna_json`, chỉ số định lượng `metrics_json`, tinh chỉnh thủ công
 * `overrides_json` và System Prompt biên dịch sẵn `compiled_system_prompt`.
 *
 * Traits sử dụng:
 * - HasSlug         : quản lý slug qua bảng `slugs` toàn cục (`name` nguồn).
 * - HasTaxonomy     : gắn danh mục & thẻ thuộc scope `'writing_profile'`.
 * - HasAiProvenance : truy vết `ai_run_id` các lần giải mã AI.
 * - SoftDeletes     : xóa mềm an toàn để bảo toàn lịch sử bài viết đã xuất.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - booted()       : dọn sạch slug khi forceDelete và chặn ghi đè slug lúc update.
 * - samples()      : quan hệ HasMany tới bảng `writing_profile_samples`.
 * - scopeActive()  : lọc hồ sơ status = active & is_active = true.
 * - scopeEnabled() : lọc hồ sơ is_active = true.
 * - scopeUsable()  : lọc hồ sơ status in [analyzed, active] & is_active = true.
 * - scopeSearch()  : tìm kiếm theo tên hoặc mô tả.
 * - markAnalyzing()/markAnalyzed()/markFailed()/markActive(): helper vòng đời.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : thuộc tính bảng `writing_profiles` và quan hệ mẫu/taxonomy/slug.
 * - OUTPUT: Eloquent model, query scopes và trạng thái vòng đời chuẩn hóa.
 * =====================================================================
 */
class WritingProfile extends Model
{
    use HasTaxonomy, HasSlug, HasAiProvenance, SoftDeletes;

    /** Scope taxonomy riêng của module. */
    protected $taxonomyScope = 'writing_profile';

    /** Cột nguồn tự sinh slug lúc tạo mới. */
    protected string $slugSource = 'name';

    protected $fillable = [
        'name',
        'description',
        'content_type',
        'objective',
        'language',
        'status',
        'is_active',
        'is_default',
        'dna_schema_version',
        'dna_json',
        'metrics_json',
        'overrides_json',
        'compiled_system_prompt',
        'analysis_meta_json',
        'version',
        'last_error_code',
        'last_error_message',
        'analyzed_at',
        'created_by',
        'updated_by',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu tự động các cột JSON, boolean, số và timestamp.
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'is_active'          => 'boolean',
            'is_default'         => 'boolean',
            'dna_schema_version' => 'integer',
            'dna_json'           => 'array',
            'metrics_json'       => 'array',
            'overrides_json'     => 'array',
            'analysis_meta_json' => 'array',
            'version'            => 'integer',
            'analyzed_at'        => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Xóa hết slug khi xóa vĩnh viễn (`forceDelete`).
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DELETE bảng slugs khi forceDelete.
     */
    protected static function booted(): void
    {
        static::forceDeleted(function (WritingProfile $model): void {
            $model->slugs()->delete();
        });
    }

    /**
     * CHỨC NĂNG: Chỉ tự sinh slug khi model chưa có primary slug (lúc tạo mới),
     * không tự đổi slug mỗi lần sửa `name` nếu người dùng không yêu cầu.
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: truy vấn EXISTS trên slugs.
     */
    protected function shouldSyncSlug(): bool
    {
        return $this->slugs()->where('is_primary', true)->doesntExist();
    }

    /**
     * CHỨC NĂNG: Quan hệ danh sách bài mẫu nguồn (1–5 mẫu), sắp theo sort_order.
     * INPUT: không. OUTPUT: HasMany. SIDE EFFECT: không.
     */
    public function samples(): HasMany
    {
        return $this->hasMany(WritingProfileSample::class, 'writing_profile_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * CHỨC NĂNG: Scope lọc hồ sơ đang kích hoạt hoàn toàn (`status=active` & `is_active=true`).
     * INPUT: Builder $query. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', WritingProfileStatus::Active->value)
            ->where('is_active', true);
    }

    /**
     * CHỨC NĂNG: Scope lọc hồ sơ đang bật (`is_active=true`).
     * INPUT: Builder $query. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * CHỨC NĂNG: Scope lọc hồ sơ đã có DNA khả dụng (`analyzed` hoặc `active`) và đang bật.
     * INPUT: Builder $query. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereIn('status', [
            WritingProfileStatus::Analyzed->value,
            WritingProfileStatus::Active->value,
        ])->where('is_active', true);
    }

    /**
     * CHỨC NĂNG: Scope tìm kiếm theo tên hoặc mô tả hồ sơ.
     * INPUT: Builder $query, ?string $term. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($keyword): void {
            $sub->where('name', 'like', "%{$keyword}%")
                ->orWhere('description', 'like', "%{$keyword}%");
        });
    }

    /**
     * CHỨC NĂNG: Kiểm tra hồ sơ đang ở trạng thái active và được bật.
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function isActive(): bool
    {
        return $this->status === WritingProfileStatus::Active->value && (bool) $this->is_active;
    }

    /**
     * CHỨC NĂNG: Kiểm tra hồ sơ đã có DNA hợp lệ (`analyzed` hoặc `active`) và đang bật.
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function isUsable(): bool
    {
        return in_array($this->status, [
            WritingProfileStatus::Analyzed->value,
            WritingProfileStatus::Active->value,
        ], true) && (bool) $this->is_active;
    }

    /**
     * CHỨC NĂNG: Đánh dấu hồ sơ đang chạy job phân tích DNA.
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: UPDATE status='analyzing'.
     */
    public function markAnalyzing(): bool
    {
        $this->status = WritingProfileStatus::Analyzing->value;
        $this->last_error_code = null;
        $this->last_error_message = null;

        return $this->save();
    }

    /**
     * CHỨC NĂNG: Đánh dấu hồ sơ đã giải mã xong DNA.
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: UPDATE status='analyzed', analyzed_at.
     */
    public function markAnalyzed(): bool
    {
        $this->status = WritingProfileStatus::Analyzed->value;
        $this->analyzed_at = now();
        $this->last_error_code = null;
        $this->last_error_message = null;

        return $this->save();
    }

    /**
     * CHỨC NĂNG: Ghi nhận trạng thái lỗi khi job phân tích thất bại.
     * INPUT: ?string $errorCode, ?string $errorMessage.
     * OUTPUT: bool. SIDE EFFECT: UPDATE status='failed' và thông tin lỗi.
     */
    public function markFailed(?string $errorCode = null, ?string $errorMessage = null): bool
    {
        $this->status = WritingProfileStatus::Failed->value;
        $this->last_error_code = $errorCode;
        $this->last_error_message = $errorMessage;

        return $this->save();
    }

    /**
     * CHỨC NĂNG: Kích hoạt hồ sơ sang trạng thái sẵn sàng dùng (`active`).
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: UPDATE status='active', is_active=true.
     */
    public function markActive(): bool
    {
        $this->status = WritingProfileStatus::Active->value;
        $this->is_active = true;

        return $this->save();
    }
}
