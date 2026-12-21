<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `ai_agent_skill_versions` lưu snapshot bất biến
 * của mỗi phiên bản Skill phục vụ xem lịch sử và rollback 1 click (`SK15`).
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_agent_skill_versions')) {
            return;
        }

        Schema::create('ai_agent_skill_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('skill_id')
                ->constrained('ai_agent_skills')
                ->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('name', 160);
            $table->string('module_scope', 60)->default('general');
            $table->text('description');
            $table->longText('instructions');
            $table->json('files_json')->nullable();
            $table->json('dependencies_json')->nullable();
            $table->string('checksum', 64)->comment('SHA-256 checksum nội dung snapshot');
            $table->string('change_note', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['skill_id', 'version'], 'ai_skill_versions_skill_version_unique');
            $table->index(['skill_id', 'created_at'], 'ai_skill_versions_skill_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_skill_versions');
    }
};
