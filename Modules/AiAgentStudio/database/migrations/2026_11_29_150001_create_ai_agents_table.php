<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `ai_agents` — hồ sơ AI Agent động & hệ thống.
 * =====================================================================
 *
 * Lưu định nghĩa từng AI Agent do admin tạo hoặc module Tầng 4 đăng ký:
 * mã `code` duy nhất (vd `writing.article_composer`), `module_scope`,
 * `system_prompt`, cặp `ai_provider_id` / `ai_model_id` (nullable — để
 * null sẽ tự chọn qua `ModelResolver::resolveForAgent()`), tham số LLM
 * (`temperature`, `max_steps`, `max_tokens`), danh sách tool được phép
 * (`enabled_tools_json`), schema JSON đầu ra (`output_schema_json`),
 * cờ `is_system` (chặn xóa cứng Agent mặc định) và `version`.
 *
 * `AiAgent` dùng trait `HasSlug` (`sluggable_type = 'ai_agent'`), nên
 * không lưu cột `slug` trực tiếp trong bảng này.
 *
 * SIDE EFFECT: tạo bảng `ai_agents` + index + FK tới `ai_providers`/`ai_models`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng `ai_agents`.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: CREATE TABLE ai_agents.
     */
    public function up(): void
    {
        Schema::create('ai_agents', function (Blueprint $table) {
            $table->id();

            $table->string('code', 80)->unique()->comment('Mã định danh duy nhất (vd writing.article_composer)');
            $table->string('name', 160);
            $table->string('module_scope', 60)->default('general')->index()
                ->comment('general|writing_style|visual_style|blog|social|video');
            $table->text('description')->nullable();
            $table->longText('system_prompt')->comment('Chỉ dẫn vai trò cốt lõi gửi cho LLM');

            // Để null = ModelResolver::resolveForAgent() tự chọn model tối ưu.
            $table->unsignedBigInteger('ai_provider_id')->nullable()->index();
            $table->unsignedBigInteger('ai_model_id')->nullable()->index();

            $table->decimal('temperature', 3, 2)->default(0.40);
            $table->unsignedTinyInteger('max_steps')->default(6)
                ->comment('Giới hạn vòng lặp gọi tool tối đa');
            $table->unsignedInteger('max_tokens')->default(4096);

            $table->json('enabled_tools_json')->nullable()
                ->comment('Mảng mã tool trong AgentToolRegistry được phép dùng');
            $table->json('output_schema_json')->nullable()
                ->comment('JSON schema khi cần Agent trả dữ liệu có cấu trúc');

            $table->boolean('is_system')->default(false)->index()
                ->comment('true = Agent hệ thống, không cho xóa cứng');
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('version')->default(1);

            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('updated_by')->nullable()->index();

            $table->timestamps();

            $table->index(['module_scope', 'is_active'], 'ai_agents_scope_active_idx');

            $table->foreign('ai_provider_id')
                ->references('id')->on('ai_providers')
                ->nullOnDelete();

            $table->foreign('ai_model_id')
                ->references('id')->on('ai_models')
                ->nullOnDelete();
        });
    }

    /**
     * CHỨC NĂNG: Gỡ bảng `ai_agents` khi rollback.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: DROP TABLE ai_agents.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_agents');
    }
};
