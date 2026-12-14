<?php

namespace Modules\OmniInbox\Ai\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp số liệu tổng hợp `COUNT` / `SUM` cho toàn bộ
 * hộp thư OmniInbox (`omni_inbox`) phục vụ Tool `studio.executive_summary`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description() / requiredPermission(): metadata & quyền `omni_inbox.view`.
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to): tính snapshot ô chat đa kênh & hoạt động tin nhắn.
 * - applyDateRange(Builder, string, ?CarbonInterface, ?CarbonInterface): lọc mốc thời gian tùy chọn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to`.
 * - OUTPUT: Mảng `{inbox_snapshot, activity_summary}` đã loại trừ phòng nội bộ.
 * =====================================================================
 */
class OmniInboxReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'omni_inbox';

    /** CHỨC NĂNG: Trả khóa domain 'omni_inbox'. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt của section báo cáo hộp thư. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Hộp thư Đa kênh (OmniInbox)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi chỉ số hội thoại. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tổng hợp số ô chat đang mở, khách chờ nhân viên (escalate), tin nhắn chưa đọc, bản nháp AI và kết quả chốt đơn trên mọi kênh.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`omni_inbox.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'omni_inbox.view';
    }

    /**
     * CHỨC NĂNG: Tính snapshot hộp thư (luôn loại trừ Phòng Train `is_training = true`)
     * và thống kê phát sinh theo khoảng ngày nếu truyền `$from` / `$to`.
     *
     * @return array<string, mixed>
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $baseConv = InboxConversation::query()->nonTraining();

        $totalConversations = (int) (clone $baseConv)->count();
        $openConversations = (int) (clone $baseConv)->whereIn('status', [
            ConversationStatus::Open->value,
            ConversationStatus::Pending->value,
        ])->count();
        $needsAttentionCount = (int) (clone $baseConv)->where('needs_human_attention', true)->count();

        $unreadAgg = (clone $baseConv)
            ->where('unread_count', '>', 0)
            ->selectRaw('COUNT(*) as conv_cnt, COALESCE(SUM(unread_count), 0) as msg_sum')
            ->first();

        $pendingDraftsCount = (int) (clone $baseConv)
            ->whereNotNull('pending_ai_draft_text')
            ->where('pending_ai_draft_text', '!=', '')
            ->count();

        $channelRows = (clone $baseConv)
            ->selectRaw('inbox_channel_id, COUNT(*) as total_cnt, SUM(CASE WHEN needs_human_attention = 1 THEN 1 ELSE 0 END) as attn_cnt, SUM(CASE WHEN unread_count > 0 THEN 1 ELSE 0 END) as unread_cnt')
            ->groupBy('inbox_channel_id')
            ->get();

        $channelsById = InboxChannel::query()
            ->whereIn('id', $channelRows->pluck('inbox_channel_id')->all())
            ->get(['id', 'name', 'platform'])
            ->keyBy('id');

        $byChannel = $channelRows->map(static function ($row) use ($channelsById): array {
            $ch = $channelsById->get((int) $row->inbox_channel_id);

            return [
                'channel_id'                  => (int) $row->inbox_channel_id,
                'channel_name'                => $ch?->name ?? "Kênh #{$row->inbox_channel_id}",
                'platform'                    => $ch?->platform,
                'conversations_count'         => (int) $row->total_cnt,
                'needs_human_attention_count' => (int) $row->attn_cnt,
                'unread_conversations_count'  => (int) $row->unread_cnt,
            ];
        })->values()->all();

        $rangeConv = InboxConversation::query()->nonTraining();
        $this->applyDateRange($rangeConv, 'created_at', $from, $to);
        $newConversations = (int) (clone $rangeConv)->count();
        $wonCount = (int) (clone $rangeConv)->where('outcome', ConversationOutcome::Won->value)->count();
        $lostCount = (int) (clone $rangeConv)->where('outcome', ConversationOutcome::Lost->value)->count();

        $msgQuery = InboxMessage::query()
            ->whereHas('conversation', static fn (Builder $q) => $q->where('is_training', false));
        $this->applyDateRange($msgQuery, 'sent_at', $from, $to);

        $msgAgg = $msgQuery->selectRaw(
            'SUM(CASE WHEN direction = ? THEN 1 ELSE 0 END) as customer_cnt, SUM(CASE WHEN sender_type = ? THEN 1 ELSE 0 END) as ai_auto_cnt, SUM(CASE WHEN sender_type = ? THEN 1 ELSE 0 END) as staff_cnt',
            [MessageDirection::Inbound->value, MessageSenderType::AiAuto->value, MessageSenderType::Staff->value]
        )->first();

        return [
            'inbox_snapshot' => [
                'total_conversations'         => $totalConversations,
                'open_conversations'          => $openConversations,
                'needs_human_attention_count' => $needsAttentionCount,
                'unread_conversations_count'  => (int) ($unreadAgg->conv_cnt ?? 0),
                'total_unread_messages'       => (int) ($unreadAgg->msg_sum ?? 0),
                'pending_ai_drafts_count'     => $pendingDraftsCount,
                'by_channel'                  => $byChannel,
            ],
            'activity_summary' => [
                'new_conversations_count' => $newConversations,
                'outcome_won_count'       => $wonCount,
                'outcome_lost_count'      => $lostCount,
                'customer_messages_count' => (int) ($msgAgg->customer_cnt ?? 0),
                'ai_auto_messages_count'  => (int) ($msgAgg->ai_auto_cnt ?? 0),
                'staff_messages_count'    => (int) ($msgAgg->staff_cnt ?? 0),
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Áp dụng điều kiện khoảng ngày tùy chọn lên cột thời gian của Query Builder.
     * INPUT: Builder $query, string $column, ?CarbonInterface $from, ?CarbonInterface $to. OUTPUT: void.
     */
    protected function applyDateRange(Builder $query, string $column, ?CarbonInterface $from, ?CarbonInterface $to): void
    {
        if ($from !== null) {
            $query->where($column, '>=', $from);
        }

        if ($to !== null) {
            $query->where($column, '<=', $to);
        }
    }
}
