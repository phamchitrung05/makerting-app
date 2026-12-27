<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_knowledge_candidates', function (Blueprint $table): void {
            $table->id();
            $table->string('knowledge_domain', 64)->default('chuyen_mon_tu_van')->index();
            $table->string('knowledge_type', 24)->default('qa');
            $table->string('source_type', 40)->default('owner_shadow');
            $table->string('category', 80)->nullable();
            $table->text('question');
            $table->text('normalized_question')->nullable();
            $table->text('condition_text')->nullable();
            $table->text('answer');
            $table->json('tags_json')->nullable();
            $table->json('conditions_json')->nullable();

            // Kết quả đối chiếu 6 quan hệ + cờ chặn giá động
            $table->string('relation_type', 24)->default('new')->index();
            $table->unsignedBigInteger('matched_knowledge_id')->nullable()->index();
            $table->unsignedBigInteger('matched_candidate_id')->nullable()->index();
            $table->float('similarity_score')->default(0.0);
            $table->text('relation_reason')->nullable();
            $table->boolean('dynamic_price_risk')->default(false)->index();
            $table->json('price_risk_reasons_json')->nullable();

            // Nguồn gốc & bằng chứng chống trùng cuốn chiếu
            $table->string('source_module', 40)->default('omni_inbox');
            $table->unsignedBigInteger('source_conversation_id')->nullable()->index();
            $table->json('source_message_ids_json')->nullable();
            $table->string('answer_actor', 32)->default('staff');
            $table->unsignedBigInteger('channel_scope_id')->nullable()->index();
            $table->unsignedInteger('evidence_count')->default(1);

            // Trạng thái duyệt & kết quả phát hành
            $table->string('status', 24)->default('pending')->index();
            $table->unsignedBigInteger('published_knowledge_id')->nullable()->index();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['knowledge_domain', 'status', 'relation_type'], 'akc_domain_status_rel_idx');
        });

        Schema::create('ai_knowledge_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('knowledge_item_id')
                ->constrained('ai_agent_knowledge_items')
                ->cascadeOnDelete();
            $table->text('question_variant');
            $table->text('normalized_question')->nullable();
            $table->unsignedBigInteger('source_candidate_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_knowledge_evidences', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type', 24); // 'candidate' | 'knowledge'
            $table->unsignedBigInteger('subject_id');
            $table->string('source_module', 40)->default('omni_inbox');
            $table->unsignedBigInteger('conversation_id')->nullable()->index();
            $table->json('message_ids_json')->nullable();
            $table->string('actor_type', 32)->default('staff');
            $table->string('evidence_hash', 64);
            $table->boolean('is_revoked')->default(false);
            $table->timestamps();

            $table->unique(['subject_type', 'subject_id', 'evidence_hash'], 'ake_subject_hash_uniq');
            $table->index(['subject_type', 'subject_id'], 'ake_subject_idx');
        });

        Schema::create('ai_learning_vectors', function (Blueprint $table): void {
            $table->id();
            $table->string('entity_type', 32); // 'knowledge_q' | 'knowledge_a' | 'variant' | 'candidate_q' | 'episode' | 'scenario'
            $table->unsignedBigInteger('entity_id');
            $table->string('knowledge_domain', 64)->nullable()->index();
            $table->unsignedBigInteger('channel_scope_id')->nullable()->index();
            $table->string('profile_key', 80)->default('default');
            $table->unsignedSmallInteger('dimensions')->default(0);
            $table->string('content_hash', 64);
            $table->binary('vector_blob');
            $table->timestamps();

            $table->unique(['entity_type', 'entity_id', 'profile_key'], 'alv_entity_profile_uniq');
            $table->index(['entity_type', 'profile_key', 'knowledge_domain'], 'alv_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_learning_vectors');
        Schema::dropIfExists('ai_knowledge_evidences');
        Schema::dropIfExists('ai_knowledge_variants');
        Schema::dropIfExists('ai_knowledge_candidates');
    }
};
