<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Adapters\InboxEscalationTaskCenterAdapter;
use Modules\OmniInbox\Events\ConversationEscalated;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.escalate_to_staff` gắn cờ cần nhân viên
 * xử lý gấp khi khách khiếu nại, đòi gặp người thật hoặc vượt thẩm quyền AI.
 * =====================================================================
 *
 * Được đăng ký vào `AiAgentStudio` qua `RegisterAiStudio` để `SalesConsultantPreset`
 * gọi khi tình huống vượt quá khả năng tự động trả lời của AI.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): bọc tool theo SDK `Laravel\Ai`.
 * - execute(array $args, AgentExecutionContextContract $context): kiểm tra 2 lớp chặn,
 *   cập nhật cờ DB, tạo TaskCenter run (nếu bật) và phát event `ConversationEscalated`.
 * - shouldBlockByContext(AgentExecutionContextContract $context): chặn cứng khi analysis_only hoặc is_training_room.
 * - isNoOpEscalationReason(string $reason): phát hiện lý do rỗng hoặc phủ định/rác.
 * - normalizeReasonText(string $text): chuẩn hóa lý do về ASCII chữ thường để so khớp.
 * - encodeJson(array $payload): mã hóa JSON UTF-8 an toàn trả về cho LLM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`reason`, `priority`, `inbox_conversation_id`) + execution context.
 * - OUTPUT: JSON kết quả escalate; side effect: UPDATE `inbox_conversations`, tạo TaskRun
 *   và dispatch `ConversationEscalated`.
 * =====================================================================
 */
class EscalateToStaffTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'omni_inbox.escalate_to_staff';

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của tool.
     * INPUT: không. OUTPUT: string ('omni_inbox.escalate_to_staff').
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu tool.
     * INPUT: không. OUTPUT: string ('omniinbox').
     */
    public function module(): string
    {
        return 'omniinbox';
    }

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt hiển thị trong AiAgentStudio.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Chuyển giao nhân viên (Escalate)';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả mục đích tool giúp LLM quyết định thời điểm gọi.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Gắn cờ cảnh báo needs_human_attention trên hội thoại hiện tại và thông báo nhân viên tiếp quản khi khách yêu cầu gặp người thật, khiếu nại hoặc cần báo giá phức tạp ngoài khả năng AI.';
    }

    /**
     * CHỨC NĂNG: Trả về quyền bắt buộc khi thực thi tool (mặc định null trong ngữ cảnh nội bộ).
     * INPUT: không. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return null;
    }

    /** CHỨC NĂNG: Phân loại tool nghiệp vụ riêng module (`specific`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Mức tác động ghi dữ liệu nội bộ (`write`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo instance Tool tương thích Laravel AI SDK cho runner.
     * =====================================================================
     *
     * INPUT:
     * - $context: AgentExecutionContextContract ngữ cảnh phiên chạy Agent.
     *
     * OUTPUT:
     * - Tool: anonymous class cài đặt `description()`, `handle()`, `schema()`.
     * =====================================================================
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected EscalateToStaffTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'reason' => $schema->string()
                        ->required()
                        ->description('Lý do ngắn gọn cần chuyển cho nhân viên (vd: Khách khiếu nại đơn hàng / Cần báo giá đơn in số lượng lớn).'),
                    'priority' => $schema->string()
                        ->enum(['normal', 'high', 'urgent'])
                        ->description('Mức độ ưu tiên cảnh báo.'),
                    'inbox_conversation_id' => $schema->integer()
                        ->min(1)
                        ->description('ID hội thoại (bỏ trống sẽ lấy hội thoại hiện tại).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đánh dấu hội thoại cần nhân viên tiếp quản và phát cảnh báo.
     * =====================================================================
     *
     * INPUT:
     * - $args: array{reason: string, priority?: 'normal'|'high'|'urgent', inbox_conversation_id?: int}
     * - $context: AgentExecutionContextContract (fallback `inbox_conversation_id` và `userId`).
     *
     * OUTPUT:
     * - string: JSON `{ok, conversation_id, needs_human_attention, escalation_reason, priority}` hoặc lỗi.
     *
     * SIDE EFFECT:
     * - UPDATE `needs_human_attention = true`, `escalation_reason` trên `inbox_conversations`.
     * - Tạo & hoàn tất bản ghi `SystemTaskRun` trên `TaskCenter` (nếu cấu hình cho phép).
     * - Dispatch event `ConversationEscalated`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        // Lớp 1: Chặn cứng trong chế độ chạy ngầm (analysis_only) hoặc trong Phòng Train AI.
        if ($this->shouldBlockByContext($context)) {
            return $this->encodeJson([
                'ok'        => false,
                'escalated' => false,
                'skipped'   => true,
                'error'     => 'blocked_by_context',
                'message'   => 'Bỏ qua escalate: phiên hiện tại là analysis_only hoặc phòng train AI.',
            ]);
        }

        $convId = (int) ($args['inbox_conversation_id'] ?? $context->variable('inbox_conversation_id') ?? 0);
        $reason = trim((string) ($args['reason'] ?? ''));
        $priority = in_array($args['priority'] ?? 'normal', ['normal', 'high', 'urgent'], true)
            ? (string) $args['priority']
            : 'normal';

        if ($convId <= 0 || $reason === '') {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'validation_error',
                'message' => 'Thiếu inbox_conversation_id hoặc reason hợp lệ.',
            ]);
        }

        // Lớp 2: Chặn lý do mang nghĩa phủ định/rác (vd: "Không cần escalate", "không có vấn đề").
        if ($this->isNoOpEscalationReason($reason)) {
            return $this->encodeJson([
                'ok'        => false,
                'escalated' => false,
                'skipped'   => true,
                'error'     => 'invalid_negative_reason',
                'message'   => 'Bỏ qua escalate: lý do mang nghĩa không cần nhân viên can thiệp.',
            ]);
        }

        $conversation = InboxConversation::query()->with(['contact', 'channel'])->find($convId);
        if ($conversation === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'not_found',
                'message' => "Không tìm thấy hội thoại #{$convId}.",
            ]);
        }

        $conversation->forceFill([
            'needs_human_attention' => true,
            'escalation_reason'     => Str::limit($reason, 250, ''),
        ])->save();

        if (app(OmniInboxConfigService::class)->escalateNotifyEnabled() && app()->bound(TaskTrackerContract::class)) {
            try {
                /** @var TaskTrackerContract $tracker */
                $tracker = app(TaskTrackerContract::class);
                $customerName = $conversation->contact?->display_name ?? ('Hội thoại #' . $conversation->id);

                $task = $tracker->create(new CreateTaskRunDto(
                    dedupeKey: "omniinbox:escalate:{$conversation->id}:" . now()->format('YmdHi'),
                    module: InboxEscalationTaskCenterAdapter::MODULE,
                    taskType: InboxEscalationTaskCenterAdapter::TASK_TYPE,
                    title: (new InboxEscalationTaskCenterAdapter())->formatTitle([
                        'customer_name' => $customerName,
                        'reason'        => $reason,
                    ]),
                    channelGroupId: $conversation->channel?->channel_group_id
                        ? (string) $conversation->channel->channel_group_id
                        : null,
                    taskableType: InboxConversation::class,
                    taskableId: (string) $conversation->id,
                    initiatedBy: $context->userId(),
                    meta: [
                        'priority' => $priority,
                        'reason'   => $reason,
                        'platform' => $conversation->channel?->platform,
                    ],
                ));
                $tracker->complete($task->id, ['escalated' => true]);
            } catch (Throwable) {
                // Không làm gián đoạn phản hồi của Agent nếu TaskCenter chưa có adapter/migration.
            }
        }

        ConversationEscalated::dispatch($conversation, $reason, $priority);

        return $this->encodeJson([
            'ok'                    => true,
            'conversation_id'       => $conversation->id,
            'needs_human_attention' => true,
            'escalation_reason'     => $conversation->escalation_reason,
            'priority'              => $priority,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra ngữ cảnh thực thi có thuộc diện chặn cứng escalate không.
     * =====================================================================
     *
     * INPUT:
     * - $context: AgentExecutionContextContract hiện tại của phiên chạy AI Agent.
     *
     * OUTPUT:
     * - bool: true nếu đang chạy chế độ `analysis_only` hoặc trong `is_training_room`.
     *
     * SIDE EFFECT:
     * - Không có.
     * =====================================================================
     */
    protected function shouldBlockByContext(AgentExecutionContextContract $context): bool
    {
        return (bool) $context->variable('analysis_only', false) === true
            || (bool) $context->variable('is_training_room', false) === true
            || (bool) $context->variable('is_executive_room', false) === true;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phát hiện lý do escalate rỗng hoặc mang nghĩa phủ định/rác.
     * =====================================================================
     *
     * INPUT:
     * - $reason: Chuỗi lý do do LLM truyền vào tham số `reason`.
     *
     * OUTPUT:
     * - bool: true nếu lý do rỗng hoặc mang nghĩa không cần escalate.
     *
     * SIDE EFFECT:
     * - Không có.
     * =====================================================================
     */
    protected function isNoOpEscalationReason(string $reason): bool
    {
        $normalized = $this->normalizeReasonText($reason);
        if ($normalized === '') {
            return true;
        }

        $exactNoOpValues = [
            'none',
            'null',
            'n/a',
            'na',
            'false',
            'ok',
            'normal',
            'khong',
            'khong co',
            'khong can',
            'chua can',
            'binh thuong',
            'no',
            'not needed',
            'no need',
            'no issue',
            'no issues',
        ];

        if (in_array($normalized, $exactNoOpValues, true)) {
            return true;
        }

        $negativePhrases = [
            'khong can escalate',
            'chua can escalate',
            'khong can chuyen',
            'chua can chuyen',
            'khong can nhan vien',
            'chua can nhan vien',
            'khong can nguoi that',
            'khong can can thiep',
            'khong can bao nhan vien',
            'khong can ho tro tu nhan vien',
            'khong can ho tro',
            'khong co van de',
            'khong phat sinh van de',
            'khong co gi bat thuong',
            'khong can xu ly',
            'no escalation',
            'do not escalate',
            'dont escalate',
            'no need to escalate',
            'not need to escalate',
            'escalation not needed',
            'no human needed',
            'no staff needed',
            'no action needed',
        ];

        foreach ($negativePhrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa chuỗi lý do về ASCII chữ thường, gọn khoảng trắng.
     * =====================================================================
     *
     * INPUT:
     * - $text: Chuỗi lý do gốc.
     *
     * OUTPUT:
     * - string: Chuỗi chữ thường không dấu để đối chiếu từ khóa phủ định.
     *
     * SIDE EFFECT:
     * - Không có.
     * =====================================================================
     */
    protected function normalizeReasonText(string $text): string
    {
        $ascii = Str::ascii(mb_strtolower(trim($text), 'UTF-8'));
        $ascii = str_replace(["'", '"', '.', ',', ';', ':', '!', '?'], ' ', $ascii);

        return trim((string) preg_replace('/\s+/', ' ', $ascii));
    }

    /**
     * CHỨC NĂNG: Mã hóa mảng kết quả thành JSON UTF-8 giữ nguyên dấu tiếng Việt/URL.
     * INPUT: array<string, mixed> $payload. OUTPUT: string JSON.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
