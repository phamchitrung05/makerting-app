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
 */
class EscalateToStaffTool implements StudioToolContract
{
    public const KEY = 'omni_inbox.escalate_to_staff';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'omniinbox';
    }

    public function label(): string
    {
        return 'Chuyển giao nhân viên (Escalate)';
    }

    public function description(): string
    {
        return 'Gắn cờ cảnh báo needs_human_attention trên hội thoại hiện tại và thông báo nhân viên tiếp quản khi khách yêu cầu gặp người thật, khiếu nại hoặc cần báo giá phức tạp ngoài khả năng AI.';
    }

    public function requiredPermission(): ?string
    {
        return null;
    }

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
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
