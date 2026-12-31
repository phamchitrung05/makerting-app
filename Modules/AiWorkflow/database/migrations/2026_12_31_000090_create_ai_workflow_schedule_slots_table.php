<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CHỨC NĂNG FILE: Tạo bảng `ai_workflow_schedule_slots`, mỗi dòng là một lượt hẹn
 * giờ của một quy trình. Khóa unique là chốt để một lượt không bao giờ chạy hai lần.
 */
return new class extends Migration
{
    /** CHỨC NĂNG: Tạo bảng và index. */
    public function up(): void
    {
        Schema::create('ai_workflow_schedule_slots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workflow_id')->constrained('ai_workflows')->cascadeOnDelete();
            // Dùng dateTime: MariaDB tự gắn ON UPDATE cho cột timestamp đầu tiên, sẽ làm đổi giờ của lượt.
            $table->dateTime('slot_at');
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('run_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['workflow_id', 'slot_at'], 'ai_wf_slots_workflow_slot_unq');
            $table->index(['status', 'updated_at'], 'ai_wf_slots_status_updated_idx');
        });
    }

    /** CHỨC NĂNG: Gỡ bảng. */
    public function down(): void
    {
        Schema::dropIfExists('ai_workflow_schedule_slots');
    }
};
