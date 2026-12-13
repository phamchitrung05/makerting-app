<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xóa hẳn bảng dự phòng `inbox_qa_examples` của OmniInbox
 * sau khi toàn bộ Kho Tri thức đã quy hoạch về bảng chung
 * `ai_agent_knowledge_items` của `AiAgentStudio`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Xóa bảng `inbox_qa_examples`.
     */
    public function up(): void
    {
        Schema::dropIfExists('inbox_qa_examples');
    }

    /**
     * CHỨC NĂNG: Tạo lại bảng `inbox_qa_examples` khi rollback migration.
     */
    public function down(): void
    {
        if (Schema::hasTable('inbox_qa_examples')) {
            return;
        }

        Schema::create('inbox_qa_examples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inbox_channel_id')
                ->nullable()
                ->constrained('inbox_channels')
                ->nullOnDelete();
            $table->foreignId('source_conversation_id')
                ->nullable()
                ->constrained('inbox_conversations')
                ->nullOnDelete();
            $table->foreignId('source_message_id')
                ->nullable()
                ->constrained('inbox_messages')
                ->nullOnDelete();
            $table->string('source_type', 32)->default('manual');
            $table->string('category', 80)->nullable();
            $table->text('customer_question');
            $table->text('ai_original_answer')->nullable();
            $table->text('staff_answer');
            $table->json('tags_json')->nullable();
            $table->boolean('is_approved')->default(false);
            $table->unsignedInteger('usage_count')->default(0);
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['is_approved', 'inbox_channel_id'], 'inbox_qa_approved_channel_index');
            $table->index(['source_conversation_id', 'is_approved'], 'inbox_qa_conv_approved_index');
            $table->index(['source_type', 'is_approved'], 'inbox_qa_source_approved_index');
            $table->index('category', 'inbox_qa_category_index');
        });
    }
};
