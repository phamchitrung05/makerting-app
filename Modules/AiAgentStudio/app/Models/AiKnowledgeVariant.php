<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_knowledge_variants` — Lưu các câu hỏi biến thể
 * (`PARAPHRASE`) cùng trỏ về 1 Q&A chuẩn duy nhất trong `ai_agent_knowledge_items`.
 * =====================================================================
 */
class AiKnowledgeVariant extends Model
{
    protected $table = 'ai_knowledge_variants';

    protected $fillable = [
        'knowledge_item_id',
        'question_variant',
        'normalized_question',
        'source_candidate_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'knowledge_item_id'   => 'integer',
            'source_candidate_id' => 'integer',
            'created_by'          => 'integer',
        ];
    }

    public function knowledgeItem(): BelongsTo
    {
        return $this->belongsTo(AiAgentKnowledgeItem::class, 'knowledge_item_id');
    }
}
