<?php

namespace Modules\AiWorkflow\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\AiWorkflow\Enums\WorkflowStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `ai_workflows` (định nghĩa quy trình).
 * =====================================================================
 */
class AiWorkflow extends Model
{
    use SoftDeletes;

    protected $table = 'ai_workflows';

    protected $fillable = [
        'code',
        'name',
        'description',
        'module_scope',
        'trigger_type',
        'trigger_config_json',
        'graph_json',
        'variables_schema_json',
        'settings_json',
        'status',
        'published_version',
        'is_system',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'trigger_config_json'   => 'array',
            'graph_json'            => 'array',
            'variables_schema_json' => 'array',
            'settings_json'         => 'array',
            'published_version'     => 'integer',
            'is_system'             => 'boolean',
            'is_active'             => 'boolean',
            'created_by'            => 'integer',
            'updated_by'            => 'integer',
        ];
    }

    public function statusEnum(): WorkflowStatus
    {
        return WorkflowStatus::tryFrom((string) $this->status) ?? WorkflowStatus::Draft;
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AiWorkflowVersion::class, 'workflow_id')->orderByDesc('version');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiWorkflowRun::class, 'workflow_id')->latest('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', WorkflowStatus::Published->value)
            ->where('is_active', true)
            ->whereNotNull('published_version');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        $like = '%' . $keyword . '%';

        return $query->where(static function (Builder $sub) use ($like): void {
            $sub->where('code', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('description', 'like', $like);
        });
    }
}
