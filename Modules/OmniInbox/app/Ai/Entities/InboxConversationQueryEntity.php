<?php

namespace Modules\OmniInbox\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `inbox_conversation` cho
 * Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Cho phép Center Agent / Agent quản trị được cấp quyền (`omni_inbox.view`)
 * tra cứu toàn bộ các ô chat / hội thoại trên mọi kênh kết nối (Facebook
 * Messenger, Zalo OA, Zalo cá nhân), lọc ca cần nhân viên hỗ trợ, tin chưa đọc,
 * bản nháp AI và đọc kèm tin nhắn gần nhất mà không lộ token bí mật của kênh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `omni_inbox.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): schema đọc.
 * - executeQuery(QueryEntityRequestDto): thực thi truy vấn an toàn, mặc định bỏ qua Phòng Train (`is_training`).
 * - applyFilters() / applySort() / mapRow(): lọc, sắp xếp và ánh xạ dữ liệu sạch cho LLM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách hội thoại OmniInbox (kèm `recent_messages`/`contact`/`channel` nếu include).
 * =====================================================================
 */
class InboxConversationQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'inbox_conversation';

    private const MAX_MESSAGES_PER_CONVERSATION = 12;

    /** CHỨC NĂNG: Trả khóa entity 'inbox_conversation'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'omniinbox'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'omniinbox';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt trên AI Agent Studio. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Hội thoại OmniInbox (Tất cả ô chat)';
    }

    /** CHỨC NĂNG: Trả mô tả phạm vi đọc toàn bộ ô chat đa kênh. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu tất cả cuộc hội thoại trên mọi kênh Zalo/Messenger: lọc khách đang cần nhân viên hỗ trợ, tin chưa đọc, trạng thái chốt đơn, tóm tắt AI và tin nhắn gần nhất.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`omni_inbox.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'omni_inbox.view';
    }

    /**
     * CHỨC NĂNG: Khai báo tập trường an toàn của hội thoại (không bao giờ lộ credentials/tokens).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                       => 'ID cuộc hội thoại',
            'inbox_channel_id'         => 'ID kênh kết nối',
            'channel_name'             => 'Tên kênh / Fanpage / Zalo phụ trách',
            'platform'                 => 'Nền tảng (facebook_messenger, zalo_oa, zalo_personal)',
            'thread_type'              => 'Loại luồng chat (user hoặc group)',
            'status'                   => 'Mã trạng thái (open, pending, resolved, archived)',
            'status_label'             => 'Nhãn trạng thái tiếng Việt',
            'ai_mode'                  => 'Chế độ AI (ai_draft, ai_auto, human_takeover)',
            'ai_mode_label'            => 'Nhãn chế độ AI tiếng Việt',
            'outcome'                  => 'Kết quả chốt đơn (unknown, won, lost)',
            'outcome_label'            => 'Nhãn kết quả chốt đơn tiếng Việt',
            'unread_count'             => 'Số tin nhắn chưa đọc',
            'needs_human_attention'    => 'Cờ cần nhân viên vào hỗ trợ gấp (true/false)',
            'escalation_reason'        => 'Lý do AI chuyển nhân viên xử lý',
            'is_ai_paused'             => 'AI đang tạm dừng do nhân viên mới chat hay không',
            'ai_paused_until'          => 'Thời điểm AI hết tạm dừng (ISO 8601)',
            'assigned_user_id'         => 'ID nhân viên được phân công phụ trách',
            'assigned_user_name'       => 'Tên nhân viên phụ trách',
            'customer_name'            => 'Tên hiển thị khách hàng / nhóm chat',
            'customer_phone'           => 'Số điện thoại khách hàng',
            'customer_email'           => 'Email khách hàng',
            'last_message_preview'     => 'Nội dung xem trước tin nhắn cuối',
            'last_message_at'          => 'Thời điểm tin nhắn cuối (ISO 8601)',
            'last_customer_message_at' => 'Thời điểm khách nhắn cuối (ISO 8601)',
            'has_pending_draft'        => 'Có bản nháp AI đang chờ duyệt gửi hay không',
            'pending_ai_draft_text'    => 'Nội dung bản nháp AI đang chờ duyệt',
            'ai_summary'               => 'Tóm tắt ngữ cảnh & nhu cầu khách do AI ghi nhận',
            'customer_intent'          => 'Ý định / phân loại nhu cầu khách từ AI insights',
            'is_training'              => 'Cờ đánh dấu Phòng Train AI nội bộ',
            'created_at'               => 'Thời điểm tạo hội thoại (ISO 8601)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ trường mặc định khi AI không chỉ định `fields`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'channel_name',
            'platform',
            'customer_name',
            'customer_phone',
            'status',
            'status_label',
            'ai_mode',
            'outcome',
            'unread_count',
            'needs_human_attention',
            'escalation_reason',
            'last_message_preview',
            'last_message_at',
            'ai_summary',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ lọc hợp lệ giúp Center Agent quét đúng ô chat cần xem.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'channel_id'            => 'Lọc theo ID kênh kết nối (`inbox_channel_id`)',
            'platform'              => 'Lọc theo nền tảng: facebook_messenger, zalo_oa, zalo_personal',
            'status'                => 'Lọc theo trạng thái: open, pending, resolved, archived',
            'ai_mode'               => 'Lọc theo chế độ AI: ai_draft, ai_auto, human_takeover',
            'outcome'               => 'Lọc theo kết quả chốt đơn: unknown, won, lost',
            'thread_type'           => 'Lọc theo loại chat: user hoặc group',
            'needs_human_attention' => 'true = chỉ lấy ô chat đang báo cần nhân viên hỗ trợ',
            'has_unread'            => 'true = chỉ lấy ô chat có unread_count > 0',
            'has_pending_draft'     => 'true = chỉ lấy ô chat đang có bản nháp AI chờ duyệt',
            'assigned_user_id'      => 'ID nhân viên phụ trách (truyền 0 để lọc ô chat chưa gán ai)',
            'customer_phone'        => 'Lọc theo số điện thoại khách hàng',
            'include_training'      => 'true = bao gồm cả Phòng Train AI (mặc định false)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo quan hệ đính kèm qua `includes`.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'recent_messages' => 'Danh sách tối đa 12 tin nhắn gần nhất theo thứ tự thời gian',
            'contact'         => 'Thông tin hồ sơ khách hàng (tên, SĐT, email, địa chỉ, ghi chú CRM)',
            'channel'         => 'Thông tin kênh kết nối (tên, mã kênh, nền tảng, trạng thái)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột được phép sắp xếp.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'last_message_at', 'last_customer_message_at', 'unread_count', 'created_at'];
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn danh sách hoặc chi tiết 1 cuộc hội thoại trên toàn bộ kênh.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = InboxConversation::query()->with(['channel', 'contact', 'assignedUser']);

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } else {
            $this->applyFilters($query, $request);
        }

        $this->applySort($query, $request->sort);

        $conversations = $query
            ->limit(max(1, $request->limit))
            ->get();

        $messagesByConvId = $request->hasInclude('recent_messages')
            ? $this->loadRecentMessagesMap($conversations->pluck('id')->all())
            : [];

        return $conversations
            ->map(fn (InboxConversation $conv): array => $this->mapRow(
                $conv,
                $request,
                $messagesByConvId[$conv->id] ?? [],
            ))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng từ khóa tìm kiếm và toàn bộ điều kiện lọc hội thoại.
     * INPUT: Builder $query, QueryEntityRequestDto $request. OUTPUT: void.
     */
    protected function applyFilters(Builder $query, QueryEntityRequestDto $request): void
    {
        if (! $this->toBool($request->filter('include_training', false))) {
            $query->nonTraining();
        }

        if ($request->keyword !== null && trim($request->keyword) !== '') {
            $query->search($request->keyword);
        }

        if (($channelId = (int) $request->filter('channel_id', 0)) > 0) {
            $query->where('inbox_channel_id', $channelId);
        }

        if (($platform = trim((string) $request->filter('platform', ''))) !== '') {
            $query->whereHas('channel', static fn (Builder $q) => $q->where('platform', $platform));
        }

        foreach (['status', 'ai_mode', 'outcome', 'thread_type'] as $exactField) {
            if (($val = trim((string) $request->filter($exactField, ''))) !== '') {
                $query->where($exactField, $val);
            }
        }

        if ($request->filter('needs_human_attention') !== null) {
            $query->where('needs_human_attention', $this->toBool($request->filter('needs_human_attention')));
        }

        if ($this->toBool($request->filter('has_unread', false))) {
            $query->where('unread_count', '>', 0);
        }

        if ($this->toBool($request->filter('has_pending_draft', false))) {
            $query->whereNotNull('pending_ai_draft_text')->where('pending_ai_draft_text', '!=', '');
        }

        $assignedFilter = $request->filter('assigned_user_id');
        if ($assignedFilter !== null && $assignedFilter !== '') {
            $assignedId = (int) $assignedFilter;
            if ($assignedId === 0) {
                $query->whereNull('assigned_user_id');
            } else {
                $query->where('assigned_user_id', $assignedId);
            }
        }

        if (($phone = trim((string) $request->filter('customer_phone', ''))) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $phone);
            $query->whereHas('contact', static function (Builder $contactQuery) use ($escaped): void {
                $contactQuery->where('phone', 'like', "%{$escaped}%")
                    ->orWhere('phone_normalized', 'like', "%{$escaped}%");
            });
        }
    }

    /**
     * CHỨC NĂNG: Sắp xếp kết quả hội thoại (mặc định `-last_message_at` để ưu tiên cuộc chat mới nhất).
     * INPUT: Builder $query, ?string $sort. OUTPUT: void.
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->orderByDesc('last_message_at')->orderByDesc('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }

    /**
     * CHỨC NĂNG: Nạp tối đa N tin nhắn gần nhất cho từng hội thoại theo thứ tự tăng dần thời gian.
     *
     * @param  list<int|string>  $conversationIds
     * @return array<int, list<array<string, mixed>>>
     */
    protected function loadRecentMessagesMap(array $conversationIds): array
    {
        $map = [];
        foreach ($conversationIds as $rawId) {
            $convId = (int) $rawId;
            if ($convId <= 0) {
                continue;
            }

            $messages = InboxMessage::query()
                ->where('conversation_id', $convId)
                ->orderByDesc('id')
                ->limit(self::MAX_MESSAGES_PER_CONVERSATION)
                ->get(['id', 'conversation_id', 'direction', 'sender_type', 'message_type', 'content', 'attachments_json', 'sent_at'])
                ->reverse()
                ->values();

            $map[$convId] = $messages->map(static function (InboxMessage $msg): array {
                $content = trim((string) ($msg->content ?? ''));
                $visionSummaries = [];
                foreach ((array) ($msg->attachments_json ?? []) as $att) {
                    $summary = trim((string) ($att['ai_vision_summary'] ?? ''));
                    if ($summary !== '') {
                        $visionSummaries[] = $summary;
                    }
                }

                return array_filter([
                    'id'              => (int) $msg->id,
                    'direction'       => $msg->direction,
                    'sender_type'     => $msg->sender_type,
                    'message_type'    => $msg->message_type,
                    'content'         => $content !== '' ? Str::limit($content, 600, '...') : null,
                    'vision_summary'  => $visionSummaries !== [] ? Str::limit(implode(' | ', $visionSummaries), 400, '...') : null,
                    'sent_at'         => $msg->sent_at?->toIso8601String(),
                ], static fn ($val): bool => $val !== null);
            })->all();
        }

        return $map;
    }

    /**
     * CHỨC NĂNG: Ánh xạ bản ghi `InboxConversation` sang mảng chuẩn theo `$request->fields` và `includes`.
     *
     * @param  list<array<string, mixed>>  $recentMessages
     * @return array<string, mixed>
     */
    protected function mapRow(InboxConversation $conv, QueryEntityRequestDto $request, array $recentMessages = []): array
    {
        $fields = array_flip($request->fields);
        $statusEnum = ConversationStatus::tryFrom((string) $conv->status);
        $aiModeEnum = ConversationAiMode::tryFrom((string) $conv->ai_mode);
        $outcomeEnum = ConversationOutcome::tryFrom((string) $conv->outcome);
        $insights = is_array($conv->ai_insights_json) ? $conv->ai_insights_json : [];

        $all = [
            'id'                       => (int) $conv->id,
            'inbox_channel_id'         => (int) $conv->inbox_channel_id,
            'channel_name'             => $conv->channel?->name,
            'platform'                 => $conv->channel?->platform,
            'thread_type'              => $conv->thread_type ?? 'user',
            'status'                   => (string) $conv->status,
            'status_label'             => $statusEnum?->label() ?? (string) $conv->status,
            'ai_mode'                  => (string) $conv->ai_mode,
            'ai_mode_label'            => $aiModeEnum?->label() ?? (string) $conv->ai_mode,
            'outcome'                  => (string) ($conv->outcome ?? ConversationOutcome::Unknown->value),
            'outcome_label'            => $outcomeEnum?->label() ?? (string) ($conv->outcome ?? ''),
            'unread_count'             => (int) ($conv->unread_count ?? 0),
            'needs_human_attention'    => (bool) $conv->needs_human_attention,
            'escalation_reason'        => $conv->escalation_reason,
            'is_ai_paused'             => $conv->ai_paused_until !== null && $conv->ai_paused_until->isFuture(),
            'ai_paused_until'          => $conv->ai_paused_until?->toIso8601String(),
            'assigned_user_id'         => $conv->assigned_user_id ? (int) $conv->assigned_user_id : null,
            'assigned_user_name'       => $conv->assignedUser?->name,
            'customer_name'            => $conv->contact?->display_name,
            'customer_phone'           => $conv->contact?->phone,
            'customer_email'           => $conv->contact?->email,
            'last_message_preview'     => $conv->last_message_preview,
            'last_message_at'          => $conv->last_message_at?->toIso8601String(),
            'last_customer_message_at' => $conv->last_customer_message_at?->toIso8601String(),
            'has_pending_draft'        => trim((string) ($conv->pending_ai_draft_text ?? '')) !== '',
            'pending_ai_draft_text'    => $conv->pending_ai_draft_text,
            'ai_summary'               => $insights['summary'] ?? null,
            'customer_intent'          => $insights['customer_intent'] ?? ($insights['intent'] ?? null),
            'is_training'              => (bool) ($conv->is_training ?? false),
            'created_at'               => $conv->created_at?->toIso8601String(),
        ];

        $row = [];
        foreach ($all as $key => $val) {
            if (isset($fields[$key])) {
                $row[$key] = $val;
            }
        }

        if ($request->hasInclude('recent_messages')) {
            $row['recent_messages'] = $recentMessages;
        }

        if ($request->hasInclude('contact') && $conv->contact !== null) {
            $row['contact'] = [
                'id'               => (int) $conv->contact->id,
                'display_name'     => $conv->contact->display_name,
                'phone'            => $conv->contact->phone,
                'email'            => $conv->contact->email,
                'address'          => $conv->contact->address,
                'notes'            => $conv->contact->notes,
                'external_user_id' => $conv->contact->external_user_id,
            ];
        }

        if ($request->hasInclude('channel') && $conv->channel !== null) {
            $row['channel'] = [
                'id'       => (int) $conv->channel->id,
                'code'     => $conv->channel->code,
                'name'     => $conv->channel->name,
                'platform' => $conv->channel->platform,
                'status'   => $conv->channel->status,
            ];
        }

        return $row;
    }

    /**
     * CHỨC NĂNG: Ép giá trị boolean linh hoạt từ filter JSON/string (`true`, `'true'`, `1`, `'1'`).
     * INPUT: mixed $value. OUTPUT: bool.
     */
    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['true', 'yes', 'on', '1'], true);
    }
}
