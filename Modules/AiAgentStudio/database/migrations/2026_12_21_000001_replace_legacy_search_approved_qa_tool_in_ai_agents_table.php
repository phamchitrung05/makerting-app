<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển đổi tự động các bản ghi `ai_agents` đang lưu
 * mã tool cũ `omni_inbox.search_approved_qa` sang `studio.search_knowledge`.
 * =====================================================================
 */
return new class extends Migration
{
    private const LEGACY_TOOL_KEY = 'omni_inbox.search_approved_qa';

    private const TARGET_TOOL_KEY = 'studio.search_knowledge';

    public function up(): void
    {
        if (! Schema::hasTable('ai_agents') || ! Schema::hasColumn('ai_agents', 'enabled_tools_json')) {
            return;
        }

        $rows = DB::table('ai_agents')
            ->select(['id', 'enabled_tools_json'])
            ->get();

        foreach ($rows as $row) {
            $tools = is_string($row->enabled_tools_json)
                ? json_decode($row->enabled_tools_json, true)
                : $row->enabled_tools_json;

            if (! is_array($tools) || $tools === []) {
                continue;
            }

            $updatedTools = [];
            $changed = false;

            foreach ($tools as $toolKey) {
                $key = trim((string) $toolKey);
                if ($key === '') {
                    continue;
                }

                if ($key === self::LEGACY_TOOL_KEY) {
                    $updatedTools[] = self::TARGET_TOOL_KEY;
                    $changed = true;
                    continue;
                }

                $updatedTools[] = $key;
            }

            if (! $changed) {
                continue;
            }

            DB::table('ai_agents')
                ->where('id', $row->id)
                ->update([
                    'enabled_tools_json' => json_encode(array_values(array_unique($updatedTools))),
                ]);
        }
    }

    public function down(): void
    {
        // Data migration một chiều: không khôi phục tool cũ `omni_inbox.search_approved_qa` đã bị gộp.
    }
};
