<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `is_executive_room` (có index) vào bảng
 * `inbox_conversations` để cô lập Phòng Điều hành Center Agent qua Zalo.
 * =====================================================================
 *
 * Khi `is_executive_room = true`:
 * - Hội thoại được loại khỏi thống kê khách hàng (`unread_total`, `attention_total`),
 *   bỏ qua AI Tự học thụ động và luồng tư vấn khách hàng thông thường.
 * - Chỉ tiếp nhận tin nhắn từ `owner_zalo_uids` để điều phối thẳng sang
 *   `studio.central_assistant` (hỗ trợ cả Group trên kênh thường lẫn kênh Zalo phụ 1-1).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm cột `is_executive_room` (boolean, default false, index) nếu chưa tồn tại.
 * - down(): gỡ index và cột `is_executive_room` an toàn khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bảng `inbox_conversations`.
 * - OUTPUT: void (SIDE EFFECT: cập nhật schema bảng `inbox_conversations`).
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `is_executive_room` mặc định false kèm index.
     */
    public function up(): void
    {
        if (! Schema::hasTable('inbox_conversations') || Schema::hasColumn('inbox_conversations', 'is_executive_room')) {
            return;
        }

        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $column = $table->boolean('is_executive_room')->default(false)->index();
            if (Schema::hasColumn('inbox_conversations', 'is_training')) {
                $column->after('is_training');
            }
        });
    }

    /**
     * CHỨC NĂNG: Gỡ cột `is_executive_room` khi rollback migration.
     */
    public function down(): void
    {
        if (! Schema::hasTable('inbox_conversations') || ! Schema::hasColumn('inbox_conversations', 'is_executive_room')) {
            return;
        }

        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $table->dropIndex(['is_executive_room']);
            $table->dropColumn('is_executive_room');
        });
    }
};
