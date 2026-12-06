<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `inbox_messages` lưu lịch sử tin nhắn 2 chiều
 * và dấu vết chỉnh sửa bản nháp AI để phục vụ học lại.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): tạo bảng `inbox_messages` kèm unique chống trùng webhook `(conversation_id, external_message_id)`.
 * - down(): xóa bảng `inbox_messages` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `inbox_messages`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Khởi tạo bảng `inbox_messages` và các index truy vấn lịch sử/đối chiếu AI.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL CREATE TABLE `inbox_messages`.
     */
    public function up(): void
    {
        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')
                ->constrained('inbox_conversations')
                ->cascadeOnDelete();
            $table->string('direction', 16); // inbound | outbound
            $table->string('sender_type', 16); // customer | staff | ai_auto | system
            $table->unsignedBigInteger('sender_user_id')->nullable();
            $table->string('external_message_id', 160)->nullable();
            $table->string('message_type', 24)->default('text'); // text | image | file | template | sticker
            $table->text('content')->nullable();
            $table->json('attachments_json')->nullable();
            $table->text('ai_suggested_content')->nullable();
            $table->boolean('was_ai_edited')->default(false);
            $table->uuid('ai_execution_id')->nullable();
            $table->string('delivery_status', 24)->default('sent'); // pending | sent | delivered | failed
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->json('platform_payload_json')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'external_message_id'], 'inbox_messages_conv_external_unique');
            $table->index(['conversation_id', 'id'], 'inbox_messages_conv_id_index');
            $table->index(['sender_type', 'was_ai_edited'], 'inbox_messages_sender_edited_index');
        });
    }

    /**
     * CHỨC NĂNG: Xóa bảng `inbox_messages` khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL DROP TABLE `inbox_messages`.
     */
    public function down(): void
    {
        Schema::dropIfExists('inbox_messages');
    }
};
