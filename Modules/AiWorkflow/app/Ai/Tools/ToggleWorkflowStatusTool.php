<?php

namespace Modules\AiWorkflow\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `workflow.toggle_status` cho Center Agent (Mai)
 * bật hoặc tạm dừng nhanh một quy trình AI Workflow theo lệnh Chủ shop.
 * =====================================================================
 */
class ToggleWorkflowStatusTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'workflow.toggle_status';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'aiworkflow';
    }

    public function label(): string
    {
        return 'Bật / Tạm dừng quy trình AI Workflow';
    }

    public function description(): string
    {
        return 'Bật lại hoặc tạm dừng nhanh một quy trình AI Workflow theo `workflow_id` hoặc `workflow_code`. Khi tạm dừng, các kênh đang gắn quy trình sẽ tự rơi an toàn về chế độ Agent tự do.';
    }

    public function requiredPermission(): ?string
    {
        return 'workflow.update';
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected ToggleWorkflowStatusTool $owner,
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
                    'workflow_id' => $schema->integer()
                        ->min(1)
                        ->description('ID quy trình Workflow cần bật/tạm dừng.'),
                    'workflow_code' => $schema->string()
                        ->description('Mã quy trình Workflow (dùng khi không truyền `workflow_id`).'),
                    'is_active' => $schema->boolean()
                        ->required()
                        ->description('true = bật chạy quy trình, false = tạm dừng quy trình.'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $workflowId = isset($args['workflow_id']) && is_numeric($args['workflow_id']) ? (int) $args['workflow_id'] : 0;
        $workflowCode = trim((string) ($args['workflow_code'] ?? ''));

        $workflow = null;
        if ($workflowId > 0) {
            $workflow = AiWorkflow::query()->find($workflowId);
        } elseif ($workflowCode !== '') {
            $workflow = AiWorkflow::query()->where('code', $workflowCode)->first();
        }

        if ($workflow === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'workflow_not_found',
                'message' => 'Không tìm thấy quy trình AI Workflow cần bật/tạm dừng.',
            ]);
        }

        if (! array_key_exists('is_active', $args)) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'validation_error',
                'message' => 'Thiếu tham số `is_active` (true/false).',
            ]);
        }

        $targetActive = filter_var($args['is_active'], FILTER_VALIDATE_BOOLEAN);

        if ($targetActive && ($workflow->status !== WorkflowStatus::Published->value || $workflow->published_version === null)) {
            return $this->encodeJson([
                'ok'                => false,
                'error'             => 'workflow_not_published',
                'workflow_id'       => (int) $workflow->id,
                'workflow_code'     => $workflow->code,
                'status'            => $workflow->status,
                'published_version' => $workflow->published_version,
                'message'           => "Quy trình `{$workflow->name}` chưa được Xuất bản (Publish) nên chưa thể bật chạy thật. Vui lòng xuất bản trên màn hình Canvas trước.",
            ]);
        }

        $workflow->forceFill([
            'is_active'  => $targetActive,
            'updated_by' => $context->userId() ?? $workflow->updated_by,
        ])->save();

        return $this->encodeJson([
            'ok'                => true,
            'workflow_id'       => (int) $workflow->id,
            'workflow_code'     => $workflow->code,
            'workflow_name'     => $workflow->name,
            'status'            => $workflow->status,
            'published_version' => $workflow->published_version ? (int) $workflow->published_version : null,
            'is_active'         => (bool) $workflow->is_active,
            'message'           => $targetActive
                ? "Đã bật hoạt động cho quy trình `{$workflow->name}` (v{$workflow->published_version})."
                : "Đã tạm dừng quy trình `{$workflow->name}`. Các kênh gắn quy trình này sẽ tạm chạy về chế độ AI Agent tự do.",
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
