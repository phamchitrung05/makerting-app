<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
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
 * - execute(array $args, AgentExecutionContextContract $context): cập nhật cờ DB,
 *   tạo TaskCenter run (nếu bật) và phát event `ConversationEscalated`.
 * - encodeJson(array $payload): mã hóa JSON UTF-8 an toàn trả về cho LLM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`reason`, `priority`, `inbox_conversation_id`) + execution context.
 * - OUTPUT: JSON kết quả escalate; side effect: UPDATE `inbox_conversations`, tạo TaskRun
 *   và dispatch `ConversationEscalated`.
 * =====================================================================
 */
class EscalateToStaffTool implements StudioToolContract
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
