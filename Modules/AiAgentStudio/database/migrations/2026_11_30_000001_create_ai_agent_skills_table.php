<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `ai_agent_skills` và thêm `enabled_skills_json`.
 * =====================================================================
 *
 * Cho phép lưu trữ, chỉnh sửa trên Studio UI và đồng bộ từ Registry các
 * gói kiến thức chuyên môn (`ai_agent_skills`) dùng chung giữa nhiều
 * AI Agent qua cột `ai_agents.enabled_skills_json`.
 *
 * SIDE EFFECT:
 * - CREATE TABLE ai_agent_skills.
 * - ALTER TABLE ai_agents ADD enabled_skills_json.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng `ai_agent_skills` và bổ sung cột trên `ai_agents`.
     * INPUT: không. OUTPUT: void.
     */
    public function up(): void
    {
        Schema::create('ai_agent_skills', function (Blueprint $table) {
            $table->id();

            $table->string('code', 100)->unique()->comment('Mã Skill duy nhất (vd visual_style.landscape_photography)');
            $table->string('name', 160)->comment('Tên hiển thị tiếng Việt');
            $table->string('module_scope', 60)->default('general')->index()
                ->comment('general|writing_style|visual_style|youtube|blog|video|social');
            $table->text('description')->comment('Mô tả ngắn để Agent quyết định khi nào cần nạp Skill');
            $table->longText('instructions')->comment('Nội dung kiến thức/quy chuẩn chuyên sâu (Markdown)');
            $table->json('files_json')->nullable()->comment('Tài liệu phụ đính kèm theo Skill (map path => content)');

            $table->boolean('is_system')->default(false)->index()
                ->comment('true = Skill hệ thống đăng ký từ module, không cho xóa cứng');
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('version')->default(1);

            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('updated_by')->nullable()->index();

            $table->timestamps();

            $table->index(['module_scope', 'is_active'], 'ai_agent_skills_scope_active_idx');
        });

        Schema::table('ai_agents', function (Blueprint $table) {
            $table->json('enabled_skills_json')->nullable()
                ->after('enabled_tools_json')
                ->comment('Mảng mã Skill dùng chung được gắn cho Agent');
        });
    }

    /**
     * CHỨC NĂNG: Gỡ cột `enabled_skills_json` và xóa bảng `ai_agent_skills`.
     * INPUT: không. OUTPUT: void.
     */
    public function down(): void
    {
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->dropColumn('enabled_skills_json');
        });

        Schema::dropIfExists('ai_agent_skills');
    }
};
