<?php

namespace Modules\AiWorkflow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `ai_workflow_versions`
 * (bản chụp bất biến của `AiWorkflow` khi Publish phục vụ ghim phiên & rollback).
 * =====================================================================
 */
class AiWorkflowVersion extends Model
{
    protected $table = 'ai_workflow_versions';

    protected $fillable = [
        'workflow_id',
        'version',
        'name',
        'trigger_type',
        'trigger_config_json',
        'graph_json',
        'variables_schema_json',
        'settings_json',
        'checksum',
        'change_note',
        'published_by',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'workflow_id'           => 'integer',
            'version'               => 'integer',
            'trigger_config_json'   => 'array',
            'graph_json'            => 'array',
            'variables_schema_json' => 'array',
            'settings_json'         => 'array',
            'published_by'          => 'integer',
            'published_at'          => 'datetime',
        ];
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(AiWorkflow::class, 'workflow_id');
    }
}
