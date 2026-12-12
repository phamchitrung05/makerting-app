<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `inbox_qa_examples` lưu kho mẫu Hỏi–Đáp đã
 * ẩn danh PII để AI Agent OmniInbox tự học và tra cứu khi tư vấn.
 * =====================================================================
 *
 * Khớp trực tiếp với các cột (`is_approved`, `category`, `customer_question`,
 * `staff_answer`) mà `SearchApprovedQaTool` đã chuẩn bị sẵn, đồng thời mở rộng
 * thêm `ai_original_answer`, `tags_json`, `source_type`, `usage_count` và
 * liên kết hội thoại/tin nhắn nguồn phục vụ tab duyệt `AI Học`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): tạo bảng `inbox_qa_examples` cùng các FK và index tra cứu nhanh.
 * - down(): xóa bảng `inbox_qa_examples` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `inbox_qa_examples`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng `inbox_qa_examples` với đầy đủ chỉ mục lọc/duyệt mẫu Q&A.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL CREATE TABLE `inbox_qa_examples`.
     */
    public function up(): void
    {
        Schema::create('inbox_qa_examples', function (Blueprint $table) {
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
            $table->string('source_type', 32)->default('manual'); // draft_edit | won_conversation | owner_shadow | manual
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

    /**
     * CHỨC NĂNG: Xóa bảng `inbox_qa_examples` khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL DROP TABLE `inbox_qa_examples`.
     */
    public function down(): void
    {
        Schema::dropIfExists('inbox_qa_examples');
    }
};
