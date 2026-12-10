<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `thread_type` (có index) vào bảng
 * `inbox_conversations` để phân biệt hội thoại 1-1 (`user`) và Nhóm (`group`).
 * =====================================================================
 *
 * Phục vụ luồng Zalo Cá nhân (Trợ lý AI trong Nhóm 3 bên) và các nền tảng
 * hỗ trợ group chat trong tương lai mà không ảnh hưởng hội thoại 1-1 sẵn có.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm cột `thread_type` mặc định `'user'` và tạo index.
 * - down(): xóa index và cột `thread_type` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Cột `thread_type` trên bảng `inbox_conversations`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `thread_type` mặc định `'user'` và đánh index.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL ALTER TABLE `inbox_conversations`.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('inbox_conversations', 'thread_type')) {
            Schema::table('inbox_conversations', static function (Blueprint $table): void {
                $table->string('thread_type', 16)->default('user')->after('inbox_contact_id');
                $table->index('thread_type', 'inbox_conv_thread_type_index');
            });
        }
    }

    /**
     * CHỨC NĂNG: Xóa index và cột `thread_type` khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL ALTER TABLE `inbox_conversations`.
     */
    public function down(): void
    {
        if (Schema::hasColumn('inbox_conversations', 'thread_type')) {
            Schema::table('inbox_conversations', static function (Blueprint $table): void {
                $table->dropIndex('inbox_conv_thread_type_index');
                $table->dropColumn('thread_type');
            });
        }
    }
};
