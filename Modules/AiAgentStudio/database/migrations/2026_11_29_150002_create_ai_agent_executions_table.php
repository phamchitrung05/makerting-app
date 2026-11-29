<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `ai_agent_executions` — nhật ký thực thi Agent.
 * =====================================================================
 *
 * Cầu nối truy vết trung tâm giữa Tầng 3 (`AiAgentStudio`) với:
 * - `ai_agents` (cấu hình Agent đã chạy)
 * - `agent_conversations` (lịch sử hội thoại của `laravel/ai`)
 * - `ai_runs` (chi phí/token/steps ở `CoreAi`)
 * - `system_task_runs` (tiến trình nền ở `TaskCenter` khi chạy async)
 *
 * Lưu trạng thái vòng đời (`queued|running|completed|failed|cancelled`),
 * kết quả chữ/JSON, `tool_trace_json` (các tool đã gọi & kết quả tóm tắt)
 * cùng thông tin lỗi chuẩn hóa.
 *
 * SIDE EFFECT: tạo bảng `ai_agent_executions` + index + FK tới `ai_agents`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng `ai_agent_executions`.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: CREATE TABLE ai_agent_executions.
     */
    public function up(): void
    {
        Schema::create('ai_agent_executions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->unsignedBigInteger('ai_agent_id')->index();
            $table->string('conversation_id', 36)->nullable()->index()
                ->comment('ID hội thoại trong bảng agent_conversations của laravel/ai');
            $table->uuid('ai_run_id')->nullable()->index()
                ->comment('ID lượt chạy tương ứng trong bảng ai_runs (CoreAi)');
            $table->uuid('task_run_id')->nullable()->index()
                ->comment('ID tiến trình nền trong bảng system_task_runs (TaskCenter)');

            $table->unsignedBigInteger('initiated_by')->nullable()->index();
            $table->unsignedBigInteger('channel_group_id')->nullable()->index();

            $table->string('status', 20)->default('queued')->index()
                ->comment('queued|running|completed|failed|cancelled');

            $table->text('input_summary')->nullable();
            $table->longText('output_text')->nullable();
            $table->json('output_data_json')->nullable();
            $table->json('tool_trace_json')->nullable()
                ->comment('Nhật ký các tool LLM đã gọi trong phiên thực thi');

            $table->string('error_code', 60)->nullable();
            $table->text('error_message')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['ai_agent_id', 'status', 'created_at'], 'ai_agent_exec_agent_status_idx');
            $table->index(['initiated_by', 'created_at'], 'ai_agent_exec_user_created_idx');

            $table->foreign('ai_agent_id')
                ->references('id')->on('ai_agents')
                ->cascadeOnDelete();
        });
    }

    /**
     * CHỨC NĂNG: Gỡ bảng `ai_agent_executions` khi rollback.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: DROP TABLE ai_agent_executions.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_agent_executions');
    }
};
