<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiClusterRun extends Model
{
    protected $table = 'ai_cluster_runs';

    protected $fillable = [
        'knowledge_domain',
        'profile_key',
        'algorithm',
        'params_json',
        'episodes_count',
        'clusters_found',
        'noise_count',
        'draft_scenarios_created',
        'elapsed_ms',
        'status',
        'summary_json',
        'initiated_by',
    ];

    protected function casts(): array
    {
        return [
            'params_json'             => 'array',
            'summary_json'            => 'array',
            'episodes_count'          => 'integer',
            'clusters_found'          => 'integer',
            'noise_count'             => 'integer',
            'draft_scenarios_created' => 'integer',
            'elapsed_ms'              => 'float',
            'initiated_by'            => 'integer',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(AiClusterMember::class, 'cluster_run_id');
    }
}
