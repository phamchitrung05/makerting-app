<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `compiled_prompt_json` vào bảng
 * `ai_agent_executions` để lưu bản chụp trọn vẹn System Instructions,
 * User Prompt, Skills, Tools và tham số Model thực tế gửi lên LLM.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_agent_executions') || Schema::hasColumn('ai_agent_executions', 'compiled_prompt_json')) {
            return;
        }

        Schema::table('ai_agent_executions', function (Blueprint $table): void {
            $table->json('compiled_prompt_json')
                ->nullable()
                ->after('input_summary')
                ->comment('Bản chụp đầy đủ system_instructions, user_prompt, skills, tools thực tế gửi LLM');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_agent_executions') || ! Schema::hasColumn('ai_agent_executions', 'compiled_prompt_json')) {
            return;
        }

        Schema::table('ai_agent_executions', function (Blueprint $table): void {
            $table->dropColumn('compiled_prompt_json');
        });
    }
};
