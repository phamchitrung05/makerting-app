<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo 3 bảng kiểm chứng chất lượng Replay A/B (Pha 3):
 * 1. `ai_learning_eval_cases`   — Bộ ca kiểm thử chuẩn (Q&A & Tình huống).
 * 2. `ai_learning_eval_runs`    — Mỗi lượt chạy kiểm thử so sánh A vs B.
 * 3. `ai_learning_eval_results` — Kết quả từng ca & phiếu chấm điểm mù.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_learning_eval_cases')) {
            Schema::create('ai_learning_eval_cases', function (Blueprint $table): void {
                $table->id();
                $table->string('title', 250);
                $table->string('case_type', 32)->default('scenario_ab')->index(); // scenario_ab | qa_retrieval
                $table->string('knowledge_domain', 64)->default('chuyen_mon_tu_van')->index();
                $table->text('input_context')->nullable();
                $table->text('customer_message');
                $table->text('expected_behavior')->nullable();
                $table->json('forbidden_patterns_json')->nullable();
                $table->unsignedBigInteger('expected_knowledge_id')->nullable()->index();
                $table->unsignedBigInteger('expected_scenario_id')->nullable()->index();
                $table->unsignedBigInteger('source_episode_id')->nullable()->index();
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ai_learning_eval_runs')) {
            Schema::create('ai_learning_eval_runs', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 200);
                $table->unsignedBigInteger('ai_agent_id')->nullable()->index();
                $table->string('knowledge_domain', 64)->default('chuyen_mon_tu_van')->index();
                $table->string('mode', 32)->default('prompt_only'); // prompt_only | llm_ab
                $table->string('status', 32)->default('completed')->index();
                $table->json('scenario_ids_json')->nullable();
                $table->json('config_snapshot_json')->nullable();
                $table->json('metrics_json')->nullable();
                $table->string('recommendation', 32)->default('pending_review'); // pending_review | ready_to_expand | hold_or_rollback
                $table->unsignedBigInteger('initiated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ai_learning_eval_results')) {
            Schema::create('ai_learning_eval_results', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('eval_run_id')
                    ->constrained('ai_learning_eval_runs')
                    ->cascadeOnDelete();
                $table->foreignId('eval_case_id')
                    ->constrained('ai_learning_eval_cases')
                    ->cascadeOnDelete();
                $table->json('matched_qa_ids_json')->nullable();
                $table->json('matched_scenario_ids_json')->nullable();
                $table->boolean('qa_hit_in_top10')->nullable();
                $table->boolean('scenario_hit')->nullable();
                $table->longText('baseline_reply')->nullable();
                $table->longText('candidate_reply')->nullable();
                $table->string('blind_order', 8)->default('ab'); // ab | ba
                $table->string('human_verdict', 32)->nullable()->index(); // prefer_baseline | prefer_candidate | tie | reject_both
                $table->json('human_scores_json')->nullable();
                $table->text('human_note')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->json('safety_flags_json')->nullable();
                $table->unsignedInteger('latency_ms')->default(0);
                $table->timestamps();

                $table->index(['eval_run_id', 'eval_case_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_learning_eval_results');
        Schema::dropIfExists('ai_learning_eval_runs');
        Schema::dropIfExists('ai_learning_eval_cases');
    }
};
