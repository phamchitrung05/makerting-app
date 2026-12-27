<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiScenarioVersion extends Model
{
    protected $table = 'ai_scenario_versions';

    protected $fillable = [
        'scenario_id',
        'version_number',
        'snapshot_json',
        'change_note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'scenario_id'    => 'integer',
            'version_number' => 'integer',
            'snapshot_json'  => 'array',
            'created_by'     => 'integer',
        ];
    }

    public function scenario(): BelongsTo
    {
        return $this->belongsTo(AiScenario::class, 'scenario_id');
    }
}
