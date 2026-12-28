<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Migration Giai đoạn 2 Visual Style V2 (Task 2.1):
 * Tạo 3 bảng nền tảng tách biệt hoàn toàn với Q&A (`AiAgentStudio`) nhằm
 * tuân thủ phân tầng 1 chiều Tầng 2 (`VisualStyle`) -> Tầng 1 (`CoreAi`):
 * 1. `visual_style_embeddings` — Chỉ mục vector float32 8 DNA (loại 100% `content_exclusions`).
 * 2. `visual_style_mixes`      — Lưu bản phối 3 lớp (Style + Brief + Print Profile) theo `case_id` & `brief_version`.
 * 3. `visual_matches`          — Lịch sử đề xuất Top 3, điểm từng kênh, lựa chọn cuối & phản hồi nhân viên.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('visual_style_embeddings')) {
            Schema::create('visual_style_embeddings', function (Blueprint $table): void {
                $table->id();
                $table->string('entity_type', 32)->index();
                $table->unsignedBigInteger('entity_id')->index();
                $table->foreignId('visual_style_id')
                    ->nullable()
                    ->constrained('visual_styles')
                    ->cascadeOnDelete();
                $table->foreignId('visual_reference_id')
                    ->nullable()
                    ->constrained('visual_references')
                    ->cascadeOnDelete();
                $table->unsignedInteger('style_version_number')->nullable();
                $table->string('design_type', 32)->nullable()->index();
                $table->string('profile_key', 120)->default('default')->index();
                $table->unsignedSmallInteger('dimensions')->default(0);
                $table->string('content_hash', 64)->index();
                $table->text('indexed_text')->nullable();
                $table->json('metadata_json')->nullable();
                $table->binary('vector_blob');
                $table->timestamps();

                $table->unique(['entity_type', 'entity_id', 'profile_key'], 'vse_entity_profile_unique');
                $table->index(['entity_type', 'design_type', 'profile_key'], 'vse_type_design_profile_idx');
            });
        }

        if (! Schema::hasTable('visual_style_mixes')) {
            Schema::create('visual_style_mixes', function (Blueprint $table): void {
                $table->id();
                $table->string('case_id', 120)->index();
                $table->unsignedInteger('brief_version')->default(1);
                $table->foreignId('style_id')
                    ->nullable()
                    ->constrained('visual_styles')
                    ->nullOnDelete();
                $table->unsignedInteger('style_version')->nullable();
                $table->string('design_type', 32)->nullable()->index();
                $table->json('brief_json')->nullable();
                $table->json('dna_sources_json')->nullable();
                $table->json('overrides_json')->nullable();
                $table->json('print_profile_json')->nullable();
                $table->json('resolved_dna_json')->nullable();
                $table->json('warnings_json')->nullable();
                $table->string('status', 24)->default('draft')->index();
                $table->boolean('locked_by_user')->default(false)->index();
                $table->unsignedBigInteger('locked_by')->nullable();
                $table->timestamp('locked_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['case_id', 'brief_version'], 'vsm_case_brief_ver_unique');
                $table->index(['style_id', 'style_version'], 'vsm_style_ver_idx');
            });
        }

        if (! Schema::hasTable('visual_matches')) {
            Schema::create('visual_matches', function (Blueprint $table): void {
                $table->id();
                $table->string('case_id', 120)->nullable()->index();
                $table->string('query_mode', 24)->default('text')->index();
                $table->string('design_type', 32)->nullable()->index();
                $table->text('query_text')->nullable();
                $table->foreignId('query_reference_id')
                    ->nullable()
                    ->constrained('visual_references')
                    ->nullOnDelete();
                $table->json('query_constraints_json')->nullable();
                $table->string('decision', 32)->default('matched')->index();
                $table->json('candidates_json')->nullable();
                $table->foreignId('selected_style_id')
                    ->nullable()
                    ->constrained('visual_styles')
                    ->nullOnDelete();
                $table->unsignedInteger('selected_style_version')->nullable();
                $table->unsignedBigInteger('selected_by')->nullable();
                $table->timestamp('selected_at')->nullable();
                $table->string('feedback_reason', 40)->nullable()->index();
                $table->text('feedback_note')->nullable();
                $table->unsignedBigInteger('feedback_by')->nullable();
                $table->timestamp('feedback_at')->nullable();
                $table->decimal('elapsed_ms', 8, 2)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('visual_matches');
        Schema::dropIfExists('visual_style_mixes');
        Schema::dropIfExists('visual_style_embeddings');
    }
};
