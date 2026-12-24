<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_workflow_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workflow_id')->constrained('ai_workflows')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('name', 191);
            $table->string('trigger_type', 50)->default('inbox_message');
            $table->json('trigger_config_json')->nullable();
            $table->json('graph_json')->nullable();
            $table->json('variables_schema_json')->nullable();
            $table->json('settings_json')->nullable();
            $table->string('checksum', 64);
            $table->string('change_note', 255)->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['workflow_id', 'version'], 'ai_wf_versions_wf_ver_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_workflow_versions');
    }
};
