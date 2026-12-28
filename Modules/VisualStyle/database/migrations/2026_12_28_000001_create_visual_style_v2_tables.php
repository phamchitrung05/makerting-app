<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Migration nền tảng Visual Style V2 (Task 1.1):
 * - Bổ sung cột mở rộng an toàn vào `visual_styles` (giữ nguyên dữ liệu v1).
 * - Tạo 4 bảng mới:
 *   1. `visual_references`         — Ảnh tham chiếu độc lập (crop, hash, metrics).
 *   2. `visual_style_references`   — Liên kết nhiều-nhiều Style ↔ Reference kèm vai trò.
 *   3. `visual_reference_analyses` — Lịch sử phân tích 8 DNA + ngoại lệ nội dung.
 *   4. `visual_style_versions`     — Phiên bản bất biến phục vụ duyệt/diff/rollback.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('visual_styles')) {
            Schema::table('visual_styles', function (Blueprint $table): void {
                if (! Schema::hasColumn('visual_styles', 'design_type')) {
                    $table->string('design_type', 32)
                        ->default('product_photo')
                        ->index()
                        ->after('schema_version');
                }
                if (! Schema::hasColumn('visual_styles', 'active_version_number')) {
                    $table->unsignedInteger('active_version_number')
                        ->default(1)
                        ->after('version');
                }
                if (! Schema::hasColumn('visual_styles', 'draft_dna_json')) {
                    $table->json('draft_dna_json')
                        ->nullable()
                        ->after('dna_json');
                }
                if (! Schema::hasColumn('visual_styles', 'field_locks_json')) {
                    $table->json('field_locks_json')
                        ->nullable()
                        ->after('draft_dna_json');
                }
            });
        }

        if (! Schema::hasTable('visual_references')) {
            Schema::create('visual_references', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('media_asset_id')
                    ->nullable()
                    ->constrained('media_assets')
                    ->nullOnDelete();
                $table->string('source_type', 32)->default('upload')->index();
                $table->string('source_url', 1000)->nullable();
                $table->text('source_note')->nullable();
                $table->string('usage_scope', 32)->default('library_shared')->index();
                $table->boolean('allow_image_gen_ref')->default(true);
                $table->json('crop_rect_json')->nullable();
                $table->unsignedInteger('revision')->default(1);
                $table->string('sha256', 64)->nullable()->index();
                $table->string('phash', 64)->nullable()->index();
                $table->string('dhash', 64)->nullable()->index();
                $table->string('duplicate_family_key', 80)->nullable()->index();
                $table->json('python_metrics_json')->nullable();
                $table->string('status', 24)->default('ready')->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('visual_style_references')) {
            Schema::create('visual_style_references', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('visual_style_id')
                    ->constrained('visual_styles')
                    ->cascadeOnDelete();
                $table->foreignId('visual_reference_id')
                    ->constrained('visual_references')
                    ->cascadeOnDelete();
                $table->string('role', 32)->default('overall')->index();
                $table->json('allowed_traits_json')->nullable();
                $table->boolean('is_negative_example')->default(false);
                $table->string('review_state', 24)->default('approved')->index();
                $table->unsignedInteger('sort_order')->default(0);
                $table->text('note')->nullable();
                $table->unsignedBigInteger('added_by')->nullable();
                $table->timestamps();

                $table->unique(['visual_style_id', 'visual_reference_id'], 'vs_refs_style_ref_unique');
            });
        }

        if (! Schema::hasTable('visual_reference_analyses')) {
            Schema::create('visual_reference_analyses', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('visual_reference_id')
                    ->constrained('visual_references')
                    ->cascadeOnDelete();
                $table->unsignedInteger('reference_revision')->default(1);
                $table->string('schema_version', 16)->default('2.0');
                $table->json('raw_dna_json')->nullable();
                $table->json('section_states_json')->nullable();
                $table->json('normalized_traits_json')->nullable();
                $table->json('content_exclusions_json')->nullable();
                $table->json('metrics_json')->nullable();
                $table->decimal('confidence', 4, 3)->nullable();
                $table->string('model_name', 120)->nullable();
                $table->string('provider_key', 64)->nullable();
                $table->string('prompt_version', 32)->nullable();
                $table->unsignedBigInteger('ai_run_id')->nullable()->index();
                $table->boolean('is_stale')->default(false)->index();
                $table->json('diagnostics_json')->nullable();
                $table->timestamps();

                $table->index(['visual_reference_id', 'reference_revision'], 'vra_ref_rev_idx');
            });
        }

        if (! Schema::hasTable('visual_style_versions')) {
            Schema::create('visual_style_versions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('visual_style_id')
                    ->constrained('visual_styles')
                    ->cascadeOnDelete();
                $table->unsignedInteger('version_number');
                $table->string('schema_version', 16)->default('1.0');
                $table->string('design_type', 32)->default('product_photo');
                $table->json('dna_json')->nullable();
                $table->json('subject_rules_json')->nullable();
                $table->json('field_locks_json')->nullable();
                $table->json('source_reference_ids_json')->nullable();
                $table->text('negative_prompt')->nullable();
                $table->string('status', 24)->default('published')->index();
                $table->text('change_note')->nullable();
                $table->unsignedBigInteger('published_by')->nullable();
                $table->timestamp('published_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['visual_style_id', 'version_number'], 'vsv_style_ver_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('visual_style_versions');
        Schema::dropIfExists('visual_reference_analyses');
        Schema::dropIfExists('visual_style_references');
        Schema::dropIfExists('visual_references');

        if (Schema::hasTable('visual_styles')) {
            Schema::table('visual_styles', function (Blueprint $table): void {
                $drops = array_values(array_filter([
                    Schema::hasColumn('visual_styles', 'design_type') ? 'design_type' : null,
                    Schema::hasColumn('visual_styles', 'active_version_number') ? 'active_version_number' : null,
                    Schema::hasColumn('visual_styles', 'draft_dna_json') ? 'draft_dna_json' : null,
                    Schema::hasColumn('visual_styles', 'field_locks_json') ? 'field_locks_json' : null,
                ]));
                if ($drops !== []) {
                    $table->dropColumn($drops);
                }
            });
        }
    }
};
