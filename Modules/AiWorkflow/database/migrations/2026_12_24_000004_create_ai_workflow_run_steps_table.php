<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_workflow_run_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('ai_workflow_runs')->cascadeOnDelete();
            $table->unsignedInteger('step_no');
            $table->string('node_id', 64);
            $table->string('node_type', 40);
            $table->string('execution_mode', 20)->default('php');
            $table->string('status', 20)->default('succeeded');
            $table->json('input_json')->nullable();
            $table->json('output_json')->nullable();
            $table->string('edge_handle_taken', 50)->nullable();
            $table->string('ai_execution_id', 64)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['run_id', 'step_no'], 'ai_wf_steps_run_step_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_workflow_run_steps');
    }
};
