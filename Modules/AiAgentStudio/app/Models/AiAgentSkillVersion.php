<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `AiAgentSkillVersion` — bản chụp snapshot của
 * `AiAgentSkill` tại một phiên bản cụ thể phục vụ lịch sử & rollback.
 * =====================================================================
 */
class AiAgentSkillVersion extends Model
{
    protected $table = 'ai_agent_skill_versions';

    protected $fillable = [
        'skill_id',
        'version',
        'name',
        'module_scope',
        'description',
        'instructions',
        'files_json',
        'dependencies_json',
        'checksum',
        'change_note',
        'created_by',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'skill_id'          => 'integer',
            'version'           => 'integer',
            'files_json'        => 'array',
            'dependencies_json' => 'array',
            'created_by'        => 'integer',
            'published_at'      => 'datetime',
        ];
    }

    public function skill(): BelongsTo
    {
        return $this->belongsTo(AiAgentSkill::class, 'skill_id');
    }
}
