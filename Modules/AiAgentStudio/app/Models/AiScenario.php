<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\AiAgentStudio\Enums\ScenarioStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_scenarios` — Thẻ Kinh nghiệm Tình huống độc lập
 * với Kho Q&A, có phiên bản hoàn tác và gắn bật/tắt riêng theo từng Agent.
 * =====================================================================
 */
class AiScenario extends Model
{
    protected $table = 'ai_scenarios';

    protected $fillable = [
        'code',
        'knowledge_domain',
        'title',
        'trigger_summary',
        'signals_json',
        'exclusions_json',
        'do_guidelines',
        'dont_guidelines',
        'examples_json',
        'counter_examples_json',
        'status',
        'active_version_number',
        'source_cluster_run_id',
        'source_cluster_label',
        'distinct_box_count',
        'dynamic_price_risk',
        'approved_by',
        'approved_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'signals_json'          => 'array',
            'exclusions_json'       => 'array',
            'examples_json'         => 'array',
            'counter_examples_json' => 'array',
            'active_version_number' => 'integer',
            'source_cluster_run_id' => 'integer',
            'source_cluster_label'  => 'integer',
            'distinct_box_count'    => 'integer',
            'dynamic_price_risk'    => 'boolean',
            'approved_by'           => 'integer',
            'approved_at'           => 'datetime',
            'created_by'            => 'integer',
            'status'                => ScenarioStatus::class,
        ];
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', ScenarioStatus::Approved->value);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AiScenarioVersion::class, 'scenario_id')->orderByDesc('version_number');
    }

    public function agentBindings(): HasMany
    {
        return $this->hasMany(AiScenarioAgentBinding::class, 'scenario_id');
    }

    public function episodes(): HasMany
    {
        return $this->hasMany(AiLearningEpisode::class, 'assigned_scenario_id')->orderByDesc('id');
    }

    /** @return array<string, mixed> */
    public function toVersionSnapshot(): array
    {
        return [
            'title'                 => (string) $this->title,
            'trigger_summary'       => (string) $this->trigger_summary,
            'signals_json'          => is_array($this->signals_json) ? array_values($this->signals_json) : [],
            'exclusions_json'       => is_array($this->exclusions_json) ? array_values($this->exclusions_json) : [],
            'do_guidelines'         => (string) $this->do_guidelines,
            'dont_guidelines'       => $this->dont_guidelines,
            'examples_json'         => is_array($this->examples_json) ? array_values($this->examples_json) : [],
            'counter_examples_json' => is_array($this->counter_examples_json) ? array_values($this->counter_examples_json) : [],
        ];
    }
}
