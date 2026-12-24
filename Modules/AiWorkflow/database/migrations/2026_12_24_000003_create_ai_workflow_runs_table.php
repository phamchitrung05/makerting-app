<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_workflow_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workflow_id')->constrained('ai_workflows')->cascadeOnDelete();
            $table->unsignedInteger('workflow_version');
            $table->string('correlation_type', 50);
            $table->unsignedBigInteger('correlation_id')->nullable();
            $table->string('status', 30)->default('running');
            $table->string('current_node_id', 64)->nullable();
            $table->json('state_json')->nullable();
            $table->json('missing_slots_json')->nullable();
            $table->unsignedTinyInteger('reminder_count')->default(0);
            $table->timestamp('timeout_at')->nullable();
            $table->string('timeout_handle', 50)->nullable();
            $table->boolean('is_sandbox')->default(false);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['correlation_type', 'correlation_id', 'status'], 'ai_wf_runs_corr_status_idx');
            $table->index(['status', 'timeout_at'], 'ai_wf_runs_timeout_idx');
            $table->index(['workflow_id', 'status'], 'ai_wf_runs_wf_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_workflow_runs');
    }
};
