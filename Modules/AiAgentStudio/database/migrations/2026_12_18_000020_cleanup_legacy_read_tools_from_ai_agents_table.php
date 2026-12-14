<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển đổi tự động các bản ghi `ai_agents` đang lưu
 * mã tool đọc cũ (9 tool của Product/Order/Media/VisualStyle/WritingStyle)
 * sang Universal Data Query Tool (`studio.query_data`) + `allowed_query_entities_json`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * Bản đồ quy đổi từ key tool đọc cũ sang entity key tương ứng trong `studio.query_data`.
     *
     * @var array<string, string>
     */
    private const LEGACY_TOOL_TO_ENTITY = [
        'product.search'              => 'product',
        'product.get_detail'          => 'product',
        'order.search'                => 'order',
        'order.get_detail'            => 'order',
        'media.search'                => 'media',
        'visual_style.list_active'    => 'visual_style',
        'visual_style.get_dna'        => 'visual_style',
        'writing_style.list_profiles' => 'writing_style',
        'writing_style.get_dna'       => 'writing_style',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('ai_agents') || ! Schema::hasColumn('ai_agents', 'enabled_tools_json')) {
            return;
        }

        $hasEntitiesCol = Schema::hasColumn('ai_agents', 'allowed_query_entities_json');

        $rows = DB::table('ai_agents')->select([
            'id',
            'enabled_tools_json',
            ...($hasEntitiesCol ? ['allowed_query_entities_json'] : []),
        ])->get();

        foreach ($rows as $row) {
            $tools = is_string($row->enabled_tools_json)
                ? json_decode($row->enabled_tools_json, true)
                : $row->enabled_tools_json;

            if (! is_array($tools) || $tools === []) {
                continue;
            }

            $matchedEntities = [];
            $cleanedTools = [];
            $changed = false;

            foreach ($tools as $toolKey) {
                $key = trim((string) $toolKey);
                if ($key === '') {
                    continue;
                }

                if (isset(self::LEGACY_TOOL_TO_ENTITY[$key])) {
                    $matchedEntities[] = self::LEGACY_TOOL_TO_ENTITY[$key];
                    $changed = true;
                    continue;
                }

                $cleanedTools[] = $key;
            }

            if (! $changed) {
                continue;
            }

            if (! in_array('studio.query_data', $cleanedTools, true)) {
                array_unshift($cleanedTools, 'studio.query_data');
            }

            $update = [
                'enabled_tools_json' => json_encode(array_values(array_unique($cleanedTools))),
            ];

            if ($hasEntitiesCol) {
                $existingEntities = is_string($row->allowed_query_entities_json)
                    ? json_decode($row->allowed_query_entities_json, true)
                    : $row->allowed_query_entities_json;
                $mergedEntities = array_values(array_unique(array_merge(
                    is_array($existingEntities) ? $existingEntities : [],
                    $matchedEntities,
                )));
                $update['allowed_query_entities_json'] = json_encode($mergedEntities);
            }

            DB::table('ai_agents')->where('id', $row->id)->update($update);
        }
    }

    public function down(): void
    {
        // Data migration một chiều: không khôi phục các key tool đọc cũ đã bị gỡ bỏ khỏi hệ thống.
    }
};
