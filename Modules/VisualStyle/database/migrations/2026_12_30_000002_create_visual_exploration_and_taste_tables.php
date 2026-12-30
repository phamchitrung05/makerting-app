<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo 3 bảng dữ liệu nền cho Giai đoạn 2 — Phối nhiều
 * phương án song song (Exploration Pack) & Hồ sơ Gu Khách hàng:
 * - `visual_exploration_packs`: lưu 1 bộ phương án cho 1 `case_id` gốc.
 * - `visual_exploration_variants`: lưu 3–7 biến thể (slot A..G) gắn với
 *   `branch_case_id` riêng và bản phối DNA (`visual_style_mix_id`).
 * - `visual_customer_taste_profiles`: lưu hồ sơ gu thẩm mỹ tích lũy theo
 *   từng `customer_id` (unique).
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo 3 bảng `visual_exploration_packs`, `visual_exploration_variants`,
     * và `visual_customer_taste_profiles` (tương thích SQLite & MySQL).
     * INPUT : không. OUTPUT: void. SIDE EFFECT: tạo bảng và chỉ mục DB.
     */
    public function up(): void
    {
        if (! Schema::hasTable('visual_exploration_packs')) {
            Schema::create('visual_exploration_packs', function (Blueprint $table): void {
                $table->id();
                $table->string('case_id', 120)->index('vs_exp_pack_case_idx');
                $table->unsignedBigInteger('customer_id')->nullable()->index('vs_exp_pack_customer_idx');
                $table->unsignedBigInteger('conversation_id')->nullable()->index('vs_exp_pack_conv_idx');
                $table->string('design_type', 32);
                $table->text('brief_text');
                $table->json('brief_json')->nullable();
                $table->json('print_profile_json')->nullable();
                $table->string('strategy', 32)->default('balanced_4');
                $table->unsignedTinyInteger('variant_count')->default(4);
                $table->string('aspect_ratio', 16)->default('1:1');
                $table->unsignedBigInteger('image_model_id')->nullable();
                $table->string('status', 32)->default('planned')->index('vs_exp_pack_status_idx');
                $table->unsignedBigInteger('selected_variant_id')->nullable()->index('vs_exp_pack_sel_var_idx');
                $table->unsignedBigInteger('locked_case_mix_id')->nullable();
                $table->text('selected_feedback')->nullable();
                $table->timestamp('selected_at')->nullable();
                $table->unsignedSmallInteger('generation_attempts')->default(0);
                $table->decimal('estimated_cost_usd', 10, 6)->default(0);
                $table->string('task_run_id', 64)->nullable()->index('vs_exp_pack_task_run_idx');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('visual_exploration_variants')) {
            Schema::create('visual_exploration_variants', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('pack_id')
                    ->constrained('visual_exploration_packs')
                    ->cascadeOnDelete();
                $table->string('slot_code', 16);
                $table->string('branch_case_id', 120)->index('vs_exp_var_branch_case_idx');
                $table->string('label', 120);
                $table->string('angle_key', 40);
                $table->foreignId('visual_style_mix_id')
                    ->nullable()
                    ->constrained('visual_style_mixes')
                    ->nullOnDelete();
                $table->unsignedBigInteger('style_id')->nullable();
                $table->json('dna_sources_json')->nullable();
                $table->text('rationale_text')->nullable();
                $table->text('compiled_prompt_text')->nullable();
                $table->text('negative_prompt_text')->nullable();
                $table->unsignedBigInteger('media_asset_id')->nullable()->index('vs_exp_var_media_idx');
                $table->string('ai_run_id', 64)->nullable()->index('vs_exp_var_ai_run_idx');
                $table->string('status', 32)->default('planned')->index('vs_exp_var_status_idx');
                $table->text('error_message')->nullable();
                $table->boolean('is_selected')->default(false);
                $table->unsignedTinyInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['pack_id', 'slot_code'], 'vs_exp_var_pack_slot_uidx');
            });
        }

        if (! Schema::hasTable('visual_customer_taste_profiles')) {
            Schema::create('visual_customer_taste_profiles', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('customer_id')->unique('vs_taste_customer_uidx');
                $table->json('preferred_design_types_json')->nullable();
                $table->json('preferred_style_ids_json')->nullable();
                $table->json('preferred_ingredient_ids_json')->nullable();
                $table->json('preferred_palette_hex_json')->nullable();
                $table->json('disliked_traits_json')->nullable();
                $table->text('taste_summary')->nullable();
                $table->unsignedInteger('selection_count')->default(0);
                $table->unsignedBigInteger('last_selected_pack_id')->nullable();
                $table->timestamp('last_selected_at')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * CHỨC NĂNG: Xóa 3 bảng theo đúng thứ tự phụ thuộc khóa ngoại.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: xóa bảng khỏi DB.
     */
    public function down(): void
    {
        Schema::dropIfExists('visual_customer_taste_profiles');
        Schema::dropIfExists('visual_exploration_variants');
        Schema::dropIfExists('visual_exploration_packs');
    }
};
