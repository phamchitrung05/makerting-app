<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiScenarioAgentBinding extends Model
{
    protected $table = 'ai_scenario_agent_bindings';

    protected $fillable = [
        'scenario_id',
        'ai_agent_id',
        'is_enabled',
        'priority',
    ];

    protected function casts(): array
    {
        return [
            'scenario_id' => 'integer',
            'ai_agent_id' => 'integer',
            'is_enabled'  => 'boolean',
            'priority'    => 'integer',
        ];
    }

    public function scenario(): BelongsTo
    {
        return $this->belongsTo(AiScenario::class, 'scenario_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(AiAgent::class, 'ai_agent_id');
    }
}
