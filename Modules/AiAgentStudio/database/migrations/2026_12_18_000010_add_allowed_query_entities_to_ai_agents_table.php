<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `allowed_query_entities_json` vào bảng
 * `ai_agents` để phân quyền các nguồn dữ liệu đọc qua `studio.query_data`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_agents') || Schema::hasColumn('ai_agents', 'allowed_query_entities_json')) {
            return;
        }

        $afterColumn = Schema::hasColumn('ai_agents', 'allowed_knowledge_domains_json')
            ? 'allowed_knowledge_domains_json'
            : 'enabled_tools_json';

        Schema::table('ai_agents', function (Blueprint $table) use ($afterColumn): void {
            $table->json('allowed_query_entities_json')
                ->nullable()
                ->after($afterColumn)
                ->comment('Danh sách mã entity được phép tra cứu qua studio.query_data');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_agents') || ! Schema::hasColumn('ai_agents', 'allowed_query_entities_json')) {
            return;
        }

        Schema::table('ai_agents', function (Blueprint $table): void {
            $table->dropColumn('allowed_query_entities_json');
        });
    }
};
