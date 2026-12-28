<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Migration Giai đoạn 3 (Task 3.4) cho `Modules/VisualStyle`:
 * - `visual_style_agent_policies`: Công tắc tự chọn Style độc lập theo từng
 *   `agent_code` (mặc định tắt, lưu ngưỡng điểm Top-1 & khoảng cách sát điểm).
 * - `visual_style_variant_proposals`: Phiếu đề xuất tách biến thể Style mới
 *   dựa trên bằng chứng phản hồi lặp lại, luôn chờ người duyệt tạo Nháp.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('visual_style_agent_policies')) {
            Schema::create('visual_style_agent_policies', function (Blueprint $table) {
                $table->id();
                $table->string('agent_code', 120)->unique();
                $table->string('agent_label', 160)->nullable();
                $table->boolean('auto_select_enabled')->default(false)->index();
                $table->decimal('min_top1_score', 5, 4)->default(0.7500);
                $table->decimal('min_score_gap', 5, 4)->default(0.1500);
                $table->boolean('require_zero_conflicts')->default(true);
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('visual_style_variant_proposals')) {
            Schema::create('visual_style_variant_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('base_style_id')->constrained('visual_styles')->cascadeOnDelete();
                $table->string('proposed_name', 160);
                $table->string('proposed_design_type', 40)->default('print_label');
                $table->string('status', 24)->default('pending')->index();
                $table->unsignedInteger('evidence_count')->default(0);
                $table->unsignedInteger('distinct_case_count')->default(0);
                $table->json('evidence_match_ids_json')->nullable();
                $table->json('evidence_mix_ids_json')->nullable();
                $table->json('detected_patterns_json')->nullable();
                $table->json('proposed_dna_diff_json')->nullable();
                $table->text('summary_note')->nullable();
                $table->foreignId('created_style_id')->nullable()->constrained('visual_styles')->nullOnDelete();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_note')->nullable();
                $table->timestamps();

                $table->index(['base_style_id', 'status'], 'vs_variant_proposals_base_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('visual_style_variant_proposals');
        Schema::dropIfExists('visual_style_agent_policies');
    }
};
