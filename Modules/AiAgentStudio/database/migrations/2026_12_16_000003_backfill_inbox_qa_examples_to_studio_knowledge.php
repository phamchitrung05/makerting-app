<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Data migration zero-downtime sao chép toàn bộ mẫu Q&A
 * từ `inbox_qa_examples` (OmniInbox) sang `ai_agent_knowledge_items` (AiAgentStudio).
 * =====================================================================
 *
 * Đảm bảo an toàn tuyệt đối trên Production/VPS:
 * - Giữ nguyên bảng `inbox_qa_examples` làm bản sao dự phòng (không rename/drop).
 * - Chỉ sao chép khi cả 2 bảng cùng tồn tại (`Schema::hasTable`).
 * - Idempotent: kiểm tra trùng theo nội dung & khóa nguồn trước khi insert
 *   để chạy lại không phát sinh bản ghi lặp.
 * - Bảo toàn nguyên trạng `is_approved`, `usage_count`, `approved_by`,
 *   `approved_at`, `created_at` và liên kết nguồn `source_conversation_id`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up()   : sao chép dữ liệu theo batch 200 dòng sang `ai_agent_knowledge_items`.
 * - down() : xóa các bản ghi được backfill từ `omni_inbox` (`knowledge_type = 'qa'`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng `inbox_qa_examples`.
 * - OUTPUT: Các bản ghi tương ứng trong `ai_agent_knowledge_items`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Backfill toàn bộ dữ liệu Q&A từ `inbox_qa_examples` sang `ai_agent_knowledge_items`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: INSERT vào `ai_agent_knowledge_items`.
     */
    public function up(): void
    {
        if (! Schema::hasTable('inbox_qa_examples') || ! Schema::hasTable('ai_agent_knowledge_items')) {
            return;
        }

        DB::table('inbox_qa_examples')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $question = (string) ($row->customer_question ?? '');
                    $answer = (string) ($row->staff_answer ?? '');
                    $sourceRefType = $row->source_conversation_id !== null ? 'inbox_conversation' : null;
                    $sourceRefId = $row->source_conversation_id !== null ? (int) $row->source_conversation_id : null;
                    $channelScopeId = $row->inbox_channel_id !== null ? (int) $row->inbox_channel_id : null;

                    $existsQuery = DB::table('ai_agent_knowledge_items')
                        ->where('knowledge_domain', 'chung_toan_shop')
                        ->where('knowledge_type', 'qa')
                        ->where('source_module', 'omni_inbox')
                        ->where('title_or_question', $question)
                        ->where('content_or_answer', $answer);

                    if ($sourceRefType === null) {
                        $existsQuery->whereNull('source_ref_type');
                    } else {
                        $existsQuery->where('source_ref_type', $sourceRefType);
                    }

                    if ($sourceRefId === null) {
                        $existsQuery->whereNull('source_ref_id');
                    } else {
                        $existsQuery->where('source_ref_id', $sourceRefId);
                    }

                    if ($channelScopeId === null) {
                        $existsQuery->whereNull('channel_scope_id');
                    } else {
                        $existsQuery->where('channel_scope_id', $channelScopeId);
                    }

                    if ($existsQuery->exists()) {
                        continue;
                    }

                    DB::table('ai_agent_knowledge_items')->insert([
                        'knowledge_domain'  => 'chung_toan_shop',
                        'knowledge_type'    => 'qa',
                        'source_type'       => (string) ($row->source_type ?: 'manual'),
                        'category'          => $row->category,
                        'title_or_question' => $question,
                        'condition_text'    => null,
                        'original_answer'   => $row->ai_original_answer,
                        'content_or_answer' => $answer,
                        'tags_json'         => $row->tags_json,
                        'source_module'     => 'omni_inbox',
                        'source_ref_type'   => $sourceRefType,
                        'source_ref_id'     => $sourceRefId,
                        'channel_scope_id'  => $channelScopeId,
                        'is_approved'       => (bool) $row->is_approved,
                        'usage_count'       => (int) ($row->usage_count ?? 0),
                        'approved_by'       => $row->approved_by,
                        'approved_at'       => $row->approved_at,
                        'created_by'        => null,
                        'created_at'        => $row->created_at ?? now(),
                        'updated_at'        => $row->updated_at ?? ($row->created_at ?? now()),
                    ]);
                }
            });
    }

    /**
     * CHỨC NĂNG: Dọn các dòng đã backfill từ `omni_inbox` khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DELETE khỏi `ai_agent_knowledge_items`.
     */
    public function down(): void
    {
        if (! Schema::hasTable('ai_agent_knowledge_items')) {
            return;
        }

        DB::table('ai_agent_knowledge_items')
            ->where('source_module', 'omni_inbox')
            ->where('knowledge_type', 'qa')
            ->delete();
    }
};
