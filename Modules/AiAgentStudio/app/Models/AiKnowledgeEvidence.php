<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_knowledge_evidences` — Sổ bằng chứng nguồn
 * gắn tin nhắn Zalo gốc cho từng ứng viên hoặc Q&A chuẩn (chống đếm trùng).
 * =====================================================================
 */
class AiKnowledgeEvidence extends Model
{
    protected $table = 'ai_knowledge_evidences';

    protected $fillable = [
        'subject_type',
        'subject_id',
        'source_module',
        'conversation_id',
        'message_ids_json',
        'actor_type',
        'evidence_hash',
        'is_revoked',
    ];

    protected function casts(): array
    {
        return [
            'subject_id'       => 'integer',
            'conversation_id'  => 'integer',
            'message_ids_json' => 'array',
            'is_revoked'       => 'boolean',
        ];
    }
}
