<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\Core\Traits\HasSlug;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model AiAgent — cấu hình một AI Agent trong Studio.
 * =====================================================================
 *
 * Đại diện cho 1 hồ sơ Agent động hoặc Agent hệ thống (`is_system = true`)
 * chạy trên động cơ `laravel/ai` thông qua `LaravelAiProviderBridge` của
 * `CoreAi`. Dùng trait `HasSlug` (`sluggable_type = 'ai_agent'`) sinh slug
 * tự động từ cột `name`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts()              : ép kiểu JSON, boolean, integer, float.
 * - booted()             : giải phóng slug khi xóa AiAgent.
 * - provider()           : quan hệ AiProvider tùy chọn.
 * - model()              : quan hệ AiModel tùy chọn.
 * - executions()         : lịch sử các lượt thực thi của Agent.
 * - scopeActive()        : lọc các Agent đang bật (`is_active = true`).
 * - scopeForModule()     : lọc Agent theo `module_scope`.
 * - enabledTools()            : trả mảng mã Tool hợp lệ đã cấp cho Agent.
 * - enabledSkills()           : trả mảng mã Skill hợp lệ đã gắn cho Agent.
 * - allowedKnowledgeDomains() : trả danh sách nhóm tri thức được phép đọc.
 * - hasStructuredOutput()     : kiểm tra Agent có ép JSON output schema không.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính bảng `ai_agents` và quan hệ Provider/Model.
 * - OUTPUT: Eloquent Model phục vụ CRUD Studio và DynamicStudioAgent.
 * =====================================================================
 */
class AiAgent extends Model
{
    use HasSlug;

    public const SCOPE_GENERAL = 'general';
    public const SCOPE_WRITING_STYLE = 'writing_style';
    public const SCOPE_VISUAL_STYLE = 'visual_style';
    public const SCOPE_YOUTUBE = 'youtube';
    public const SCOPE_BLOG = 'blog';
    public const SCOPE_VIDEO = 'video';
    public const SCOPE_SOCIAL = 'social';
    public const SCOPE_OMNI_INBOX = 'omni_inbox';

    public const MODULE_SCOPES = [
        self::SCOPE_GENERAL,
        self::SCOPE_WRITING_STYLE,
        self::SCOPE_VISUAL_STYLE,
        self::SCOPE_YOUTUBE,
        self::SCOPE_BLOG,
        self::SCOPE_VIDEO,
        self::SCOPE_SOCIAL,
        self::SCOPE_OMNI_INBOX,
    ];

    /** Cột nguồn sinh slug qua `HasSlug`. */
    protected string $slugSource = 'name';

    protected $fillable = [
        'code',
        'name',
        'module_scope',
        'description',
        'system_prompt',
        'ai_provider_id',
        'ai_model_id',
        'writing_profile_id',
        'temperature',
        'max_steps',
        'max_tokens',
        'enabled_tools_json',
        'enabled_skills_json',
        'allowed_knowledge_domains_json',
        'allowed_query_entities_json',
        'output_schema_json',
        'is_system',
        'is_active',
        'scenarios_enabled',
        'version',
        'created_by',
        'updated_by',
    ];

    /**
     * CHỨC NĂNG: Khai báo ép kiểu thuộc tính Eloquent.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'writing_profile_id' => 'integer',
            'temperature' => 'float',
            'max_steps' => 'integer',
            'max_tokens' => 'integer',
            'enabled_tools_json' => 'array',
            'enabled_skills_json' => 'array',
            'allowed_knowledge_domains_json' => 'array',
            'allowed_query_entities_json' => 'array',
            'output_schema_json' => 'array',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'scenarios_enabled' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Dọn sạch bản ghi slugs khi xóa vĩnh viễn AiAgent.
     * INPUT: không. OUTPUT: void.
     */
    protected static function booted(): void
    {
        static::deleted(function (self $agent): void {
            $agent->slugs()->delete();
        });
    }

    /**
     * CHỨC NĂNG: Quan hệ tới AiProvider được gán cố định (nullable).
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới AiModel được gán cố định (nullable).
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function model(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'ai_model_id');
    }

    /**
     * CHỨC NĂNG: Lịch sử thực thi của Agent.
     * INPUT: không. OUTPUT: HasMany.
     */
    public function executions(): HasMany
    {
        return $this->hasMany(AiAgentExecution::class, 'ai_agent_id');
    }

    /**
     * CHỨC NĂNG: Scope lọc các Agent đang hoạt động.
     * INPUT: Builder $query. OUTPUT: Builder.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * CHỨC NĂNG: Scope lọc Agent theo `module_scope`.
     * INPUT: Builder $query, string $scope. OUTPUT: Builder.
     */
    public function scopeForModule(Builder $query, string $scope): Builder
    {
        return $query->where('module_scope', $scope);
    }

    /**
     * CHỨC NĂNG: Trả danh sách mã Tool sạch được phép dùng cho Agent.
     * INPUT: không. OUTPUT: string[].
     */
    public function enabledTools(): array
    {
        return $this->normalizeCodeList($this->enabled_tools_json);
    }

    /**
     * CHỨC NĂNG: Trả danh sách mã Skill sạch được gắn cho Agent.
     * INPUT: không. OUTPUT: string[].
     */
    public function enabledSkills(): array
    {
        return $this->normalizeCodeList($this->enabled_skills_json);
    }

    /**
     * CHỨC NĂNG: Trả danh sách nhóm tri thức Agent được phép đọc (mặc định `['chung_toan_shop']`).
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedKnowledgeDomains(): array
    {
        $domains = $this->normalizeCodeList($this->allowed_knowledge_domains_json);

        return $domains !== [] ? $domains : [KnowledgeDomain::ChungToanShop->value];
    }

    /**
     * CHỨC NĂNG: Trả danh sách mã nguồn dữ liệu (`entity`) Agent được phép tra cứu qua `studio.query_data`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedQueryEntities(): array
    {
        return array_map(
            static fn (string $entity): string => strtolower(trim($entity)),
            $this->normalizeCodeList($this->allowed_query_entities_json),
        );
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng chuỗi mã (loại rỗng và trùng lặp).
     * INPUT: mixed $items. OUTPUT: list<string>.
     */
    protected function normalizeCodeList(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $items,
            static fn ($item): bool => is_string($item) && trim($item) !== ''
        )));
    }

    /**
     * CHỨC NĂNG: Kiểm tra Agent có cấu hình JSON output schema hay không.
     * INPUT: không. OUTPUT: bool.
     */
    public function hasStructuredOutput(): bool
    {
        return is_array($this->output_schema_json) && $this->output_schema_json !== [];
    }
}
