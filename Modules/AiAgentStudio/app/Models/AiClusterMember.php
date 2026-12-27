<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiClusterMember extends Model
{
    protected $table = 'ai_cluster_members';

    protected $fillable = [
        'cluster_run_id',
        'episode_id',
        'cluster_label',
        'is_noise',
        'membership_prob',
        'is_representative',
        'representative_role',
    ];

    protected function casts(): array
    {
        return [
            'cluster_run_id'    => 'integer',
            'episode_id'        => 'integer',
            'cluster_label'     => 'integer',
            'is_noise'          => 'boolean',
            'membership_prob'   => 'float',
            'is_representative' => 'boolean',
        ];
    }

    public function clusterRun(): BelongsTo
    {
        return $this->belongsTo(AiClusterRun::class, 'cluster_run_id');
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(AiLearningEpisode::class, 'episode_id');
    }
}
