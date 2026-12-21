<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột nullable `dependencies_json` vào bảng
 * `ai_agent_skills` để lưu phụ thuộc Tool/Resource/Knowledge/Skill.
 * =====================================================================
 *
 * Thiết kế tương thích ngược:
 * - Bản ghi cũ giữ `dependencies_json = null` (`legacy_unmapped`).
 * - Skill thuần hướng dẫn lưu mảng rỗng tường minh (`pure_instruction`).
 * - Skill có phụ thuộc lưu cấu trúc chuẩn `SkillDependencySetDto::toArray()`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_agent_skills') || Schema::hasColumn('ai_agent_skills', 'dependencies_json')) {
            return;
        }

        Schema::table('ai_agent_skills', function (Blueprint $table): void {
            $table->json('dependencies_json')
                ->nullable()
                ->after('files_json')
                ->comment('Phụ thuộc tường minh (tools, resources, knowledge_domains, skills); null = legacy chưa khai báo');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_agent_skills') || ! Schema::hasColumn('ai_agent_skills', 'dependencies_json')) {
            return;
        }

        Schema::table('ai_agent_skills', function (Blueprint $table): void {
            $table->dropColumn('dependencies_json');
        });
    }
};
