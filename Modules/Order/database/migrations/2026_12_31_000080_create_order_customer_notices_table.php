<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `order_customer_notices` lưu lịch & nội dung
 * tin thông báo trạng thái đơn hàng chờ nhân viên duyệt gửi cho khách.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng `order_customer_notices` cùng khóa duy nhất và chỉ mục tra cứu.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: Tạo bảng `order_customer_notices` tương thích cả SQLite và MySQL.
     */
    public function up(): void
    {
        Schema::create('order_customer_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id');
            $table->string('type', 30);
            $table->string('status', 30);
            $table->text('content')->nullable();
            $table->json('attachments_json')->nullable();
            $table->string('content_key', 120)->nullable();
            $table->dateTime('scheduled_at');
            $table->dateTime('prepared_at')->nullable();
            $table->dateTime('auto_send_at')->nullable();
            $table->string('hold_reason', 60)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('skip_reason', 60)->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'type'], 'ocn_order_type_uk');
            $table->index(['status', 'scheduled_at'], 'ocn_status_sched_idx');
            $table->index(['status', 'auto_send_at'], 'ocn_status_auto_idx');
            $table->index(['conversation_id', 'status'], 'ocn_conv_status_idx');
        });
    }

    /**
     * CHỨC NĂNG: Xóa bảng `order_customer_notices` khi rollback migration.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: Drop bảng `order_customer_notices`.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_customer_notices');
    }
};
