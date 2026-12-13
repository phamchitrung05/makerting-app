<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng Kho Tri thức chung `ai_agent_knowledge_items`
 * thuộc Tầng 3 (`Modules/AiAgentStudio`) dùng chung cho nhiều AI Agent.
 * =====================================================================
 *
 * Lưu trữ tập trung 3 loại tri thức (`knowledge_type`: `qa` | `guideline` |
 * `rule`) được phân vùng cứng theo nhóm tri thức (`knowledge_domain`) để
 * các Agent chỉ đọc đúng phạm vi được cấp quyền (`allowed_knowledge_domains_json`).
 *
 * NGUYÊN TẮC PHÂN TẦNG:
 * - Bảng thuộc Tầng 3 (`AiAgentStudio`), tuyệt đối KHÔNG đặt khóa ngoại (FK)
 *   trỏ ngược sang các module Tầng 4 như `OmniInbox`.
 * - Liên kết nguồn gốc lưu dạng liên kết mềm (`source_module`, `source_ref_type`,
 *   `source_ref_id`, `channel_scope_id`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up()   : tạo bảng `ai_agent_knowledge_items` cùng các chỉ mục tra cứu.
 * - down() : xóa bảng `ai_agent_knowledge_items` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `ai_agent_knowledge_items`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng `ai_agent_knowledge_items` và các index phục vụ tra cứu/phân quyền theo domain.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL CREATE TABLE `ai_agent_knowledge_items`.
     */
    public function up(): void
    {
        if (Schema::hasTable('ai_agent_knowledge_items')) {
            return;
        }

        Schema::create('ai_agent_knowledge_items', function (Blueprint $table) {
            $table->id();

            $table->string('knowledge_domain', 64)
                ->default('chung_toan_shop')
                ->index('studio_knowledge_domain_idx')
                ->comment('Nhóm tri thức dùng để khoanh vùng đọc theo từng Agent');
            $table->string('knowledge_type', 24)
                ->default('qa')
                ->index('studio_knowledge_type_idx')
                ->comment('Loại tri thức: qa | guideline | rule');
            $table->string('source_type', 32)
                ->default('manual')
                ->index('studio_knowledge_source_type_idx')
                ->comment('Nguồn tạo: owner_training | studio_lab | draft_edit | won_conversation | owner_shadow | manual');
            $table->string('category', 80)
                ->nullable()
                ->index('studio_knowledge_category_idx')
                ->comment('Danh mục chi tiết (báo giá, chất liệu, file in...)');

            $table->text('title_or_question')
                ->comment('Câu hỏi khách (qa), chủ đề kỹ thuật (guideline) hoặc tiêu đề luật (rule)');
            $table->text('condition_text')
                ->nullable()
                ->comment('Điều kiện kích hoạt (chủ yếu dùng cho loại rule)');
            $table->text('original_answer')
                ->nullable()
                ->comment('Câu AI từng trả lời chưa đạt trước khi được sửa (nếu có)');
            $table->text('content_or_answer')
                ->comment('Câu trả lời chuẩn (qa), hướng dẫn kỹ thuật (guideline) hoặc chỉ dẫn hành vi (rule)');
            $table->json('tags_json')
                ->nullable()
                ->comment('Mảng từ khóa hỗ trợ tra cứu và lọc nhanh');

            // Liên kết mềm tới nguồn gốc ở module Tầng 4 (không tạo FK cứng giữa tầng dưới và tầng trên).
            $table->string('source_module', 48)
                ->nullable()
                ->comment('Mã module nguồn: omni_inbox, ai_agent_studio, visual_style...');
            $table->string('source_ref_type', 48)
                ->nullable()
                ->comment('Loại đối tượng nguồn: inbox_conversation, inbox_message...');
            $table->unsignedBigInteger('source_ref_id')
                ->nullable()
                ->comment('ID bản ghi nguồn tại module phát sinh');
            $table->unsignedBigInteger('channel_scope_id')
                ->nullable()
                ->index('studio_knowledge_channel_scope_idx')
                ->comment('null = áp dụng chung mọi kênh; khác null = phạm vi riêng 1 kênh');

            $table->boolean('is_approved')->default(false);
            $table->unsignedInteger('usage_count')->default(0);
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(
                ['is_approved', 'knowledge_domain', 'knowledge_type'],
                'studio_knowledge_approved_domain_type_idx'
            );
            $table->index(
                ['source_module', 'source_ref_type', 'source_ref_id'],
                'studio_knowledge_source_ref_idx'
            );
            $table->index(
                ['source_type', 'is_approved'],
                'studio_knowledge_source_approved_idx'
            );
        });
    }

    /**
     * CHỨC NĂNG: Xóa bảng `ai_agent_knowledge_items` khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL DROP TABLE `ai_agent_knowledge_items`.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_agent_knowledge_items');
    }
};
