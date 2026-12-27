<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_scenarios', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('knowledge_domain', 64)->default('chuyen_mon_tu_van')->index();
            $table->string('title', 255);
            $table->text('trigger_summary');
            $table->json('signals_json')->nullable();
            $table->json('exclusions_json')->nullable();
            $table->text('do_guidelines');
            $table->text('dont_guidelines')->nullable();
            $table->json('examples_json')->nullable();
            $table->json('counter_examples_json')->nullable();
            $table->string('status', 24)->default('draft')->index(); // draft | approved | disabled
            $table->unsignedInteger('active_version_number')->default(1);
            $table->unsignedBigInteger('source_cluster_run_id')->nullable()->index();
            $table->integer('source_cluster_label')->nullable();
            $table->unsignedInteger('distinct_box_count')->default(0);
            $table->boolean('dynamic_price_risk')->default(false);
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_scenario_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scenario_id')
                ->constrained('ai_scenarios')
                ->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->json('snapshot_json');
            $table->string('change_note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['scenario_id', 'version_number'], 'asv_scenario_ver_uniq');
        });

        Schema::create('ai_scenario_agent_bindings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scenario_id')
                ->constrained('ai_scenarios')
                ->cascadeOnDelete();
            $table->foreignId('ai_agent_id')
                ->constrained('ai_agents')
                ->cascadeOnDelete();
            $table->boolean('is_enabled')->default(true);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->timestamps();

            $table->unique(['scenario_id', 'ai_agent_id'], 'asab_scenario_agent_uniq');
        });

        Schema::create('ai_learning_episodes', function (Blueprint $table): void {
            $table->id();
            $table->string('knowledge_domain', 64)->default('chuyen_mon_tu_van')->index();
            $table->unsignedBigInteger('channel_scope_id')->nullable()->index();
            $table->string('source_module', 40)->default('omni_inbox');
            $table->unsignedBigInteger('conversation_id')->nullable()->index();
            $table->string('case_key', 120)->nullable()->index();
            $table->unsignedBigInteger('decision_message_id')->nullable();
            $table->json('source_message_ids_json')->nullable();
            $table->string('episode_hash', 64);
            $table->text('context_before');
            $table->json('signals_json')->nullable();
            $table->string('observed_action', 255)->nullable();
            $table->text('staff_response_excerpt')->nullable();
            $table->string('outcome', 40)->default('unknown');
            $table->string('actor_type', 32)->default('staff');
            $table->boolean('was_staff_corrected')->default(false)->index();
            $table->foreignId('assigned_scenario_id')
                ->nullable()
                ->constrained('ai_scenarios')
                ->nullOnDelete();
            $table->string('status', 24)->default('unassigned')->index(); // unassigned | clustered | assigned | ignored
            $table->string('extractor_version', 32)->default('v1');
            $table->timestamps();

            $table->unique(['conversation_id', 'episode_hash'], 'ale_conv_hash_uniq');
        });

        Schema::create('ai_cluster_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('knowledge_domain', 64)->default('chuyen_mon_tu_van')->index();
            $table->string('profile_key', 80)->default('default');
            $table->string('algorithm', 40)->default('hdbscan');
            $table->json('params_json')->nullable();
            $table->unsignedInteger('episodes_count')->default(0);
            $table->unsignedInteger('clusters_found')->default(0);
            $table->unsignedInteger('noise_count')->default(0);
            $table->unsignedInteger('draft_scenarios_created')->default(0);
            $table->float('elapsed_ms')->default(0.0);
            $table->string('status', 24)->default('completed');
            $table->json('summary_json')->nullable();
            $table->unsignedBigInteger('initiated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_cluster_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cluster_run_id')
                ->constrained('ai_cluster_runs')
                ->cascadeOnDelete();
            $table->foreignId('episode_id')
                ->constrained('ai_learning_episodes')
                ->cascadeOnDelete();
            $table->integer('cluster_label')->default(-1)->index();
            $table->boolean('is_noise')->default(false);
            $table->float('membership_prob')->default(0.0);
            $table->boolean('is_representative')->default(false);
            $table->string('representative_role', 32)->nullable();
            $table->timestamps();

            $table->unique(['cluster_run_id', 'episode_id'], 'acm_run_ep_uniq');
        });

        if (Schema::hasTable('ai_agents') && ! Schema::hasColumn('ai_agents', 'scenarios_enabled')) {
            Schema::table('ai_agents', function (Blueprint $table): void {
                $table->boolean('scenarios_enabled')->default(false)->after('is_active');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_agents') && Schema::hasColumn('ai_agents', 'scenarios_enabled')) {
            Schema::table('ai_agents', function (Blueprint $table): void {
                $table->dropColumn('scenarios_enabled');
            });
        }

        Schema::dropIfExists('ai_cluster_members');
        Schema::dropIfExists('ai_cluster_runs');
        Schema::dropIfExists('ai_learning_episodes');
        Schema::dropIfExists('ai_scenario_agent_bindings');
        Schema::dropIfExists('ai_scenario_versions');
        Schema::dropIfExists('ai_scenarios');
    }
};
