<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung dấu kẹp mốc đã xem của nhân viên ("watermark")
 * lên bảng `inbox_conversations`.
 * =====================================================================
 *
 * Lưu ID tin nhắn cuối cùng nhân viên thực sự đã xem (`staff_last_seen_message_id`)
 * và thời điểm xác nhận xem (`staff_last_seen_at`), tách biệt hoàn toàn với
 * `unread_count` và hoạt động của `AI Auto` / polling ngầm.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm 2 cột `staff_last_seen_message_id` (có index) và `staff_last_seen_at`.
 * - down(): xóa index và 2 cột đã thêm khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema mở rộng cho bảng `inbox_conversations`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `staff_last_seen_message_id` và `staff_last_seen_at` vào `inbox_conversations`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL ALTER TABLE `inbox_conversations`.
     */
    public function up(): void
    {
        Schema::table('inbox_conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('inbox_conversations', 'staff_last_seen_message_id')) {
                $table->unsignedBigInteger('staff_last_seen_message_id')
                    ->nullable()
                    ->after('last_customer_message_at');
                $table->index('staff_last_seen_message_id', 'inbox_conv_staff_last_seen_msg_index');
            }

            if (! Schema::hasColumn('inbox_conversations', 'staff_last_seen_at')) {
                $table->timestamp('staff_last_seen_at')
                    ->nullable()
                    ->after('staff_last_seen_message_id');
            }
        });
    }

    /**
     * CHỨC NĂNG: Xóa cột `staff_last_seen_message_id` và `staff_last_seen_at` khi rollback.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL ALTER TABLE `inbox_conversations`.
     */
    public function down(): void
    {
        Schema::table('inbox_conversations', function (Blueprint $table) {
            if (Schema::hasColumn('inbox_conversations', 'staff_last_seen_message_id')) {
                $table->dropIndex('inbox_conv_staff_last_seen_msg_index');
                $table->dropColumn('staff_last_seen_message_id');
            }

            if (Schema::hasColumn('inbox_conversations', 'staff_last_seen_at')) {
                $table->dropColumn('staff_last_seen_at');
            }
        });
    }
};
