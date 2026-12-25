<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_workflow_runs', function (Blueprint $table): void {
            $table->boolean('is_shadow')->default(false)->after('is_sandbox');
            $table->index(['workflow_id', 'is_sandbox', 'is_shadow'], 'ai_wf_runs_wf_mode_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ai_workflow_runs', function (Blueprint $table): void {
            $table->dropIndex('ai_wf_runs_wf_mode_idx');
            $table->dropColumn('is_shadow');
        });
    }
};
