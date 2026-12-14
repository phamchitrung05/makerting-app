<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `writing_profile_id` vào bảng `ai_agents`.
 * =====================================================================
 *
 * Cho phép gắn trực tiếp 1 Hồ sơ Văn phong mặc định (vd loại `agent` hoặc
 * `sales_consultation` từ `WritingStyle`) cho từng AI Agent trong Studio
 * mà không tạo khóa ngoại cứng liên module.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up()  : thêm cột `writing_profile_id` (unsignedBigInteger nullable + index) sau `ai_model_id`.
 * - down(): xóa index và cột `writing_profile_id` an toàn nếu tồn tại.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Schema bảng `ai_agents`.
 * - OUTPUT: Cột `writing_profile_id` sẵn sàng lưu ID Writing Profile cho từng Agent.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `writing_profile_id` vào bảng `ai_agents`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: ALTER TABLE `ai_agents`.
     */
    public function up(): void
    {
        if (! Schema::hasTable('ai_agents') || Schema::hasColumn('ai_agents', 'writing_profile_id')) {
            return;
        }

        Schema::table('ai_agents', function (Blueprint $table): void {
            $table->unsignedBigInteger('writing_profile_id')
                ->nullable()
                ->after('ai_model_id')
                ->index('ai_agents_writing_profile_id_idx');
        });
    }

    /**
     * CHỨC NĂNG: Gỡ bỏ cột `writing_profile_id` khỏi bảng `ai_agents` khi rollback.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: ALTER TABLE `ai_agents`.
     */
    public function down(): void
    {
        if (! Schema::hasTable('ai_agents') || ! Schema::hasColumn('ai_agents', 'writing_profile_id')) {
            return;
        }

        Schema::table('ai_agents', function (Blueprint $table): void {
            $table->dropIndex('ai_agents_writing_profile_id_idx');
            $table->dropColumn('writing_profile_id');
        });
    }
};
