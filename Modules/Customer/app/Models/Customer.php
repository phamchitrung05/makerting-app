<?php

namespace Modules\Customer\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasAuditTrail;
use Modules\Customer\Database\Factories\CustomerFactory;
use Modules\Identity\Models\ChannelGroup;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Traits\HasMediaSlots;
use Modules\Taxonomy\Traits\HasTaxonomy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model hồ sơ khách hàng CRM (`customers`).
 * =====================================================================
 *
 * Đại diện 1 khách hàng cá nhân hoặc doanh nghiệp trong hệ thống CRM nội bộ,
 * tích hợp phân loại đa hình `HasTaxonomy` (`scope = 'customer'`), ảnh đại diện
 * qua `HasMediaSlots` (`customer.avatar`), truy vết người tạo/sửa (`HasAuditTrail`)
 * và hỗ trợ xóa mềm (`SoftDeletes`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - newFactory(): liên kết `CustomerFactory` cho testing/seeding.
 * - casts(): cast ngày sinh, thời điểm liên hệ, metadata JSON và FK số nguyên.
 * - assignedUser() / channelGroup() / avatarMedia() / customerNotes() / creator() / updater(): quan hệ Eloquent.
 * - scopeSearch() / scopeStatus() / scopeCustomerType() / scopeSource(): bộ lọc truy vấn danh sách.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính bảng `customers` và các quan hệ/scope lọc.
 * - OUTPUT: Bản ghi `Customer` phục vụ CRUD, CRM và báo cáo nhanh.
 * =====================================================================
 */
class Customer extends Model
{
    use HasAuditTrail, HasFactory, HasMediaSlots, HasTaxonomy, SoftDeletes;

    /** Scope taxonomy riêng của module khách hàng. */
    protected $taxonomyScope = 'customer';

    /** Map alias slot media gắn ảnh đại diện khách hàng. */
    protected array $mediaSlots = [
        'avatar' => 'customer.avatar',
    ];

    protected $table = 'customers';

    protected $fillable = [
        'code',
        'customer_type',
        'name',
        'company_name',
        'tax_code',
        'phone',
        'email',
        'address',
        'city',
        'source',
        'status',
        'gender',
        'birthday',
        'assigned_user_id',
        'channel_group_id',
        'avatar_media_id',
        'notes',
        'metadata_json',
        'last_contacted_at',
        'created_by',
        'updated_by',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Trỏ factory chính thức của model `Customer`.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: CustomerFactory. SIDE EFFECT: không.
     * =====================================================================
     */
    protected static function newFactory(): CustomerFactory
    {
        return CustomerFactory::new();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo ép kiểu thuộc tính khi đọc/ghi Eloquent.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     * =====================================================================
     */
    protected function casts(): array
    {
        return [
            'birthday'          => 'date',
            'metadata_json'     => 'array',
            'last_contacted_at' => 'datetime',
            'assigned_user_id'  => 'integer',
            'channel_group_id'  => 'integer',
            'avatar_media_id'   => 'integer',
            'created_by'        => 'integer',
            'updated_by'        => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quan hệ tới nhân viên phụ trách khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     * =====================================================================
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quan hệ tới nhóm kênh/ngách sở hữu khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     * =====================================================================
     */
    public function channelGroup(): BelongsTo
    {
        return $this->belongsTo(ChannelGroup::class, 'channel_group_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quan hệ tới MediaAsset ảnh đại diện khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     * =====================================================================
     */
    public function avatarMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'avatar_media_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách nhật ký chăm sóc của khách hàng (ghim lên đầu).
     * =====================================================================
     *
     * INPUT: không. OUTPUT: HasMany. SIDE EFFECT: không.
     * =====================================================================
     */
    public function customerNotes(): HasMany
    {
        return $this->hasMany(CustomerNote::class, 'customer_id')
            ->orderByDesc('is_pinned')
            ->orderByDesc('id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quan hệ tới nhân sự tạo bản ghi khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     * =====================================================================
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quan hệ tới nhân sự cập nhật gần nhất.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     * =====================================================================
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Scope tìm kiếm khách hàng theo mã, tên, công ty, SĐT, email, MST.
     * =====================================================================
     *
     * INPUT:
     * - $query: Eloquent Builder.
     * - $term: ?string từ khóa tìm kiếm (bỏ qua nếu rỗng).
     *
     * OUTPUT:
     * - Builder đã áp dụng điều kiện LIKE an toàn.
     * =====================================================================
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($keyword): void {
            $sub->where('code', 'like', "%{$keyword}%")
                ->orWhere('name', 'like', "%{$keyword}%")
                ->orWhere('company_name', 'like', "%{$keyword}%")
                ->orWhere('phone', 'like', "%{$keyword}%")
                ->orWhere('email', 'like', "%{$keyword}%")
                ->orWhere('tax_code', 'like', "%{$keyword}%");
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Scope lọc theo trạng thái khách hàng CRM.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $status.
     * OUTPUT: Builder.
     * =====================================================================
     */
    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        $value = trim((string) $status);

        return $value === '' ? $query : $query->where('status', $value);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Scope lọc theo loại khách hàng (`individual` | `business`).
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $type.
     * OUTPUT: Builder.
     * =====================================================================
     */
    public function scopeCustomerType(Builder $query, ?string $type): Builder
    {
        $value = trim((string) $type);

        return $value === '' ? $query : $query->where('customer_type', $value);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Scope lọc theo nguồn tiếp nhận khách hàng.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $source.
     * OUTPUT: Builder.
     * =====================================================================
     */
    public function scopeSource(Builder $query, ?string $source): Builder
    {
        $value = trim((string) $source);

        return $value === '' ? $query : $query->where('source', $value);
    }
}
