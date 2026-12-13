<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `allowed_knowledge_domains_json` vào bảng
 * `ai_agents` để phân quyền nhóm tri thức cho từng Agent.
 * =====================================================================
 *
 * Khi cột này nhận giá trị `null`, Agent mặc định chỉ được đọc nhóm
 * `['chung_toan_shop']`. Khi được cấu hình (vd `['chung_toan_shop',
 * 'chuyen_mon_thiet_ke']`), truy vấn SQL tại Kho Tri thức chung sẽ khóa
 * cứng đúng danh sách domain này.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up()   : thêm cột `allowed_knowledge_domains_json` (idempotent).
 * - down() : gỡ cột `allowed_knowledge_domains_json` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Cột `allowed_knowledge_domains_json` trên bảng `ai_agents`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `allowed_knowledge_domains_json` vào bảng `ai_agents`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: ALTER TABLE `ai_agents`.
     */
    public function up(): void
    {
        if (! Schema::hasTable('ai_agents') || Schema::hasColumn('ai_agents', 'allowed_knowledge_domains_json')) {
            return;
        }

        $afterColumn = Schema::hasColumn('ai_agents', 'enabled_skills_json')
            ? 'enabled_skills_json'
            : 'enabled_tools_json';

        Schema::table('ai_agents', function (Blueprint $table) use ($afterColumn) {
            $table->json('allowed_knowledge_domains_json')
                ->nullable()
                ->after($afterColumn)
                ->comment('Danh sách nhóm tri thức được phép đọc từ ai_agent_knowledge_items');
        });
    }

    /**
     * CHỨC NĂNG: Gỡ cột `allowed_knowledge_domains_json` khỏi bảng `ai_agents`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: ALTER TABLE `ai_agents`.
     */
    public function down(): void
    {
        if (! Schema::hasTable('ai_agents') || ! Schema::hasColumn('ai_agents', 'allowed_knowledge_domains_json')) {
            return;
        }

        Schema::table('ai_agents', function (Blueprint $table) {
            $table->dropColumn('allowed_knowledge_domains_json');
        });
    }
};
