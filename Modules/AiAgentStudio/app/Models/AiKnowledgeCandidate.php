<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\AiAgentStudio\Enums\CandidateRelationType;
use Modules\AiAgentStudio\Enums\CandidateStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_knowledge_candidates` — Phòng chờ duyệt Q&A
 * đứng chặn trước Kho Tri thức chung `ai_agent_knowledge_items`.
 * =====================================================================
 */
class AiKnowledgeCandidate extends Model
{
    protected $table = 'ai_knowledge_candidates';

    protected $fillable = [
        'knowledge_domain',
        'knowledge_type',
        'source_type',
        'category',
        'question',
        'normalized_question',
        'condition_text',
        'answer',
        'tags_json',
        'conditions_json',
        'relation_type',
        'matched_knowledge_id',
        'matched_candidate_id',
        'similarity_score',
        'relation_reason',
        'dynamic_price_risk',
        'price_risk_reasons_json',
        'source_module',
        'source_conversation_id',
        'source_message_ids_json',
        'answer_actor',
        'channel_scope_id',
        'evidence_count',
        'status',
        'published_knowledge_id',
        'reviewed_by',
        'reviewed_at',
        'review_note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'tags_json'               => 'array',
            'conditions_json'         => 'array',
            'price_risk_reasons_json' => 'array',
            'source_message_ids_json' => 'array',
            'matched_knowledge_id'    => 'integer',
            'matched_candidate_id'    => 'integer',
            'published_knowledge_id'  => 'integer',
            'source_conversation_id'  => 'integer',
            'channel_scope_id'        => 'integer',
            'evidence_count'          => 'integer',
            'similarity_score'        => 'float',
            'dynamic_price_risk'      => 'boolean',
            'reviewed_by'             => 'integer',
            'reviewed_at'             => 'datetime',
            'created_by'              => 'integer',
            'relation_type'           => CandidateRelationType::class,
            'status'                  => CandidateStatus::class,
        ];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', CandidateStatus::Pending->value);
    }

    public function matchedKnowledge(): BelongsTo
    {
        return $this->belongsTo(AiAgentKnowledgeItem::class, 'matched_knowledge_id');
    }

    public function publishedKnowledge(): BelongsTo
    {
        return $this->belongsTo(AiAgentKnowledgeItem::class, 'published_knowledge_id');
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(AiKnowledgeEvidence::class, 'subject_id')
            ->where('subject_type', 'candidate');
    }
}
