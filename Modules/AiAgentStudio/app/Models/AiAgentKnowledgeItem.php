<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model Kho Tri thức chung `ai_agent_knowledge_items`
 * thuộc Tầng 3 (`AiAgentStudio`).
 * =====================================================================
 *
 * Lưu trữ 3 dạng tri thức (`qa`, `guideline`, `rule`) phân vùng theo
 * `knowledge_domain` để nhiều AI Agent dùng chung nhưng không bị lộ
 * dữ liệu chéo giữa các nhóm quyền.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts()                 : ép kiểu `tags_json`, `is_approved`, `usage_count`, timestamps.
 * - scopeApproved()         : lọc các mục đã được duyệt (`is_approved = true`).
 * - scopeForDomains()       : khóa cứng truy vấn SQL trong danh sách domain được cấp.
 * - scopeOfType()           : lọc theo `knowledge_type` (`qa`, `guideline`, `rule`).
 * - scopeForChannelScope()  : lọc tri thức chung (`channel_scope_id = null`) hoặc riêng kênh.
 * - scopeForSourceRef()     : lọc theo liên kết mềm nguồn gốc (`source_module`, `source_ref_type`, `source_ref_id`).
 * - normalizedTags()        : chuẩn hóa `tags_json` thành mảng chuỗi sạch.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính bảng `ai_agent_knowledge_items`.
 * - OUTPUT: Eloquent Model phục vụ `StudioKnowledgeRepository` & Admin Studio UI.
 * =====================================================================
 */
class AiAgentKnowledgeItem extends Model
{
    protected $table = 'ai_agent_knowledge_items';

    protected $fillable = [
        'knowledge_domain',
        'knowledge_type',
        'source_type',
        'category',
        'title_or_question',
        'condition_text',
        'original_answer',
        'content_or_answer',
        'tags_json',
        'source_module',
        'source_ref_type',
        'source_ref_id',
        'channel_scope_id',
        'is_approved',
        'usage_count',
        'approved_by',
        'approved_at',
        'created_by',
    ];

    /**
     * CHỨC NĂNG: Khai báo ép kiểu thuộc tính Eloquent.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'tags_json'        => 'array',
            'source_ref_id'    => 'integer',
            'channel_scope_id' => 'integer',
            'is_approved'      => 'boolean',
            'usage_count'      => 'integer',
            'approved_by'      => 'integer',
            'approved_at'      => 'datetime',
            'created_by'       => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Scope chỉ lấy các mục tri thức đã được duyệt chính thức.
     * INPUT: Builder $query. OUTPUT: Builder.
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('is_approved', true);
    }

    /**
     * CHỨC NĂNG: Scope khóa cứng truy vấn SQL trong danh sách nhóm tri thức được cấp.
     * INPUT: Builder $query, list<string> $domains. OUTPUT: Builder.
     *
     * @param  array<int, string>  $domains
     */
    public function scopeForDomains(Builder $query, array $domains): Builder
    {
        $clean = array_values(array_unique(array_filter(
            $domains,
            static fn ($d): bool => is_string($d) && trim($d) !== ''
        )));

        if ($clean === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('knowledge_domain', $clean);
    }

    /**
     * CHỨC NĂNG: Scope lọc theo một hoặc nhiều `knowledge_type` (`qa`, `guideline`, `rule`).
     * INPUT: Builder $query, string|array<int, string> $types. OUTPUT: Builder.
     *
     * @param  string|array<int, string>  $types
     */
    public function scopeOfType(Builder $query, string|array $types): Builder
    {
        $list = is_array($types) ? $types : [$types];
        $clean = array_values(array_unique(array_filter(
            $list,
            static fn ($t): bool => is_string($t) && trim($t) !== ''
        )));

        if ($clean === []) {
            return $query;
        }

        return count($clean) === 1
            ? $query->where('knowledge_type', $clean[0])
            : $query->whereIn('knowledge_type', $clean);
    }

    /**
     * CHỨC NĂNG: Scope lọc tri thức áp dụng toàn hệ thống (`null`) hoặc riêng một kênh cụ thể.
     * INPUT: Builder $query, ?int $channelScopeId. OUTPUT: Builder.
     */
    public function scopeForChannelScope(Builder $query, ?int $channelScopeId): Builder
    {
        if ($channelScopeId === null || $channelScopeId <= 0) {
            return $query;
        }

        return $query->where(static function (Builder $q) use ($channelScopeId): void {
            $q->whereNull('channel_scope_id')
                ->orWhere('channel_scope_id', $channelScopeId);
        });
    }

    /**
     * CHỨC NĂNG: Scope lọc các mục tri thức theo liên kết mềm từ module nguồn.
     * INPUT: Builder $query, string $module, string $refType, int $refId. OUTPUT: Builder.
     */
    public function scopeForSourceRef(Builder $query, string $module, string $refType, int $refId): Builder
    {
        return $query->where('source_module', $module)
            ->where('source_ref_type', $refType)
            ->where('source_ref_id', $refId);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(AiKnowledgeVariant::class, 'knowledge_item_id')->orderBy('id');
    }

    /**
     * CHỨC NĂNG: Trả về danh sách tag sạch đã chuẩn hóa từ `tags_json`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function normalizedTags(): array
    {
        if (! is_array($this->tags_json)) {
            return [];
        }

        $tags = [];
        foreach ($this->tags_json as $tag) {
            $clean = trim((string) $tag);
            if ($clean !== '') {
                $tags[] = $clean;
            }
        }

        return array_values(array_unique($tags));
    }
}
