<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_workflows', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 80)->unique();
            $table->string('name', 191);
            $table->text('description')->nullable();
            $table->string('module_scope', 50)->default('general');
            $table->string('trigger_type', 50)->default('inbox_message');
            $table->json('trigger_config_json')->nullable();
            $table->json('graph_json')->nullable();
            $table->json('variables_schema_json')->nullable();
            $table->json('settings_json')->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('published_version')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['module_scope', 'status', 'is_active'], 'ai_wf_scope_status_active_idx');
            $table->index(['trigger_type', 'status', 'is_active'], 'ai_wf_trigger_status_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_workflows');
    }
};
