<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `inbox_conversations` lưu từng luồng hội thoại
 * giữa 1 kênh và 1 khách hàng.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): tạo bảng `inbox_conversations` kèm chỉ mục tìm kiếm và trạng thái AI.
 * - down(): xóa bảng `inbox_conversations` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `inbox_conversations`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Khởi tạo bảng `inbox_conversations` và các index điều phối Live Chat/AI.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL CREATE TABLE `inbox_conversations`.
     */
    public function up(): void
    {
        Schema::create('inbox_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbox_channel_id')
                ->constrained('inbox_channels')
                ->cascadeOnDelete();
            $table->foreignId('inbox_contact_id')
                ->constrained('inbox_contacts')
                ->cascadeOnDelete();
            $table->string('status', 24)->default('open');
            $table->string('ai_mode', 24)->default('ai_draft');
            $table->timestamp('ai_paused_until')->nullable();
            $table->unsignedBigInteger('writing_profile_id')->nullable();
            $table->unsignedBigInteger('visual_style_id')->nullable();
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->boolean('needs_human_attention')->default(false);
            $table->string('escalation_reason', 255)->nullable();
            $table->string('debounce_token', 64)->nullable();
            $table->string('last_message_preview', 300)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('last_customer_message_at')->nullable();
            $table->text('pending_ai_draft_text')->nullable();
            $table->json('pending_ai_draft_meta_json')->nullable();
            $table->json('context_json')->nullable();
            $table->string('outcome', 24)->default('unknown');
            $table->timestamps();

            $table->unique(['inbox_channel_id', 'inbox_contact_id'], 'inbox_conv_channel_contact_unique');
            $table->index(['status', 'last_message_at'], 'inbox_conv_status_last_msg_index');
            $table->index(['needs_human_attention', 'status'], 'inbox_conv_attention_status_index');
            $table->index('assigned_user_id', 'inbox_conv_assigned_user_index');
        });
    }

    /**
     * CHỨC NĂNG: Xóa bảng `inbox_conversations` khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL DROP TABLE `inbox_conversations`.
     */
    public function down(): void
    {
        Schema::dropIfExists('inbox_conversations');
    }
};
