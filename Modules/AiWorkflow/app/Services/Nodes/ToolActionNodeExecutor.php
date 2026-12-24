<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Laravel\Ai\Tools\Request as SdkToolRequest;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Tool Action Node` (Thuần PHP — `0 token`).
 * =====================================================================
 *
 * Chủ động gọi bất kỳ `StudioToolContract` nào đã đăng ký trong
 * `AgentToolRegistryContract` với tham số được nội suy từ `state_json`
 * mà không phụ thuộc vào việc LLM có nhớ gọi Tool hay không.
 * =====================================================================
 */
class ToolActionNodeExecutor extends AbstractWorkflowNodeExecutor
{
    public function __construct(
        private readonly WorkflowStateInterpolator $interpolator,
    ) {}

    public function type(): string
    {
        return WorkflowNodeType::ToolAction->value;
    }

    public function executionMode(): string
    {
        return 'php';
    }

    public function defaultData(): array
    {
        return [
            'tool_key'           => '',
            'output_key'         => 'last_tool',
            'extract_first_item' => false,
            'arguments'          => [],
        ];
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'tool_key', 'type' => 'tool_picker', 'label' => 'Công cụ hệ thống', 'required' => true],
            ['key' => 'output_key', 'type' => 'text', 'label' => 'Tên biến lưu kết quả', 'required' => true],
            ['key' => 'arguments', 'type' => 'key_value', 'label' => 'Tham số đầu vào'],
            ['key' => 'extract_first_item', 'type' => 'boolean', 'label' => 'Tách nhanh phần tử đầu tiên'],
        ];
    }

    public function validateData(array $data, bool $strict): array
    {
        if (! $strict) {
            return [];
        }

        $toolKey = trim((string) ($data['tool_key'] ?? ''));
        if ($toolKey === '') {
            return [['code' => 'missing_tool_key', 'message' => 'Node Tool chưa chọn công cụ (`tool_key`).']];
        }

        if (interface_exists(AgentToolRegistryContract::class) && app()->bound(AgentToolRegistryContract::class)) {
            if (! app(AgentToolRegistryContract::class)->has($toolKey)) {
                return [['code' => 'unknown_tool_key', 'message' => "Công cụ `{$toolKey}` chưa được đăng ký trong hệ thống."]];
            }
        }

        return [];
    }

    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $toolKey = trim((string) ($data['tool_key'] ?? ''));
        $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];

        if ($toolKey === '') {
            return WorkflowStepResultDto::failed('Node Tool chưa khai báo `tool_key`.');
        }

        if (! app()->bound(AgentToolRegistryContract::class)) {
            return WorkflowStepResultDto::failed('AgentToolRegistryContract chưa được khởi tạo.');
        }

        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $studioTool = $registry->get($toolKey);
        if ($studioTool === null) {
            return WorkflowStepResultDto::failed("Công cụ `{$toolKey}` không tồn tại trong hệ thống.");
        }

        $effectiveUserId = $input->userId ?? (isset($context['workflow_owner_id']) ? (int) $context['workflow_owner_id'] : null);
        $requiredPerm = $studioTool->requiredPermission();
        if ($effectiveUserId !== null && $requiredPerm !== null && $requiredPerm !== '' && ! $this->isUserAuthorized($effectiveUserId, $requiredPerm)) {
            return $this->routeErrorOrFail(
                "Người dùng #{$effectiveUserId} không có quyền `{$requiredPerm}` để chạy công cụ `{$toolKey}`.",
                $wiredHandles,
                ['tool' => $toolKey, 'error' => 'permission_denied'],
            );
        }

        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);
        $rawArgs = is_array($data['arguments'] ?? null) ? $data['arguments'] : [];
        $resolvedArgs = $this->interpolator->interpolate($rawArgs, $vars);
        if (! is_array($resolvedArgs)) {
            $resolvedArgs = [];
        }

        $outputKey = trim((string) ($data['output_key'] ?? '')) ?: 'last_tool';
        $execContext = new AgentExecutionContext(
            userId: $effectiveUserId,
            channelGroupId: isset($input->payload['channel_group_id']) ? (int) $input->payload['channel_group_id'] : null,
            conversationId: $input->correlationId !== null ? (string) $input->correlationId : null,
            variables: $this->buildContextVars($data, $input),
        );

        try {
            $rawResult = (string) $studioTool->toSdkTool($execContext)->handle(new SdkToolRequest($resolvedArgs));
            $decoded = json_decode($rawResult, true);
            $parsed = is_array($decoded) ? $decoded : ['raw' => $rawResult];

            if (is_array($decoded) && array_key_exists('ok', $decoded) && $decoded['ok'] === false) {
                $errMsg = (string) ($decoded['message'] ?? $decoded['error'] ?? "Công cụ `{$toolKey}` trả về lỗi.");

                return $this->routeErrorOrFail($errMsg, $wiredHandles, $parsed, [$outputKey => $parsed]);
            }

            $patch = [$outputKey => $parsed];
            if ((bool) ($data['extract_first_item'] ?? false) && is_array($parsed['items'] ?? null)) {
                $patch[$outputKey . '_first'] = $parsed['items'][0] ?? null;
            }

            $attachments = [];
            if (is_array($parsed['attachment'] ?? null)) {
                $attachments[] = $parsed['attachment'];
            } elseif (is_array($parsed['attachments'] ?? null)) {
                $attachments = $parsed['attachments'];
            }

            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success',
                statePatch: $patch,
                output: [
                    'tool'      => $toolKey,
                    'arguments' => $resolvedArgs,
                    'result'    => $parsed,
                ],
                attachments: $attachments,
            );
        } catch (Throwable $e) {
            return $this->routeErrorOrFail($e->getMessage(), $wiredHandles, ['tool' => $toolKey, 'exception' => get_class($e)]);
        }
    }

    /**
     * @param  list<string>  $wiredHandles
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $statePatch
     */
    private function routeErrorOrFail(string $message, array $wiredHandles, array $output = [], array $statePatch = []): WorkflowStepResultDto
    {
        if (in_array('error', $wiredHandles, true)) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'error',
                statePatch: array_merge($statePatch, ['last_tool_error' => $message]),
                output: array_merge($output, ['routed_to_error_handle' => true, 'message' => $message]),
            );
        }

        return WorkflowStepResultDto::failed($message, 'error', $output);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function buildContextVars(array $data, WorkflowDispatchInputDto $input): array
    {
        $allowedEntities = is_array($data['allowed_query_entities'] ?? null)
            ? $data['allowed_query_entities']
            : (app()->bound(QueryableEntityRegistryContract::class)
                ? array_keys(app(QueryableEntityRegistryContract::class)->all())
                : ['product', 'order', 'customer', 'media', 'writing_style', 'visual_style']);

        $vars = [
            'allowed_query_entities' => $allowedEntities,
            'sandbox_mode'           => $input->isSandbox,
        ];

        if ($input->correlationType === 'inbox_conversation' && $input->correlationId !== null) {
            $vars['inbox_conversation_id'] = $input->correlationId;
            $vars['conversation_id'] = $input->correlationId;
        }

        return array_merge($vars, is_array($input->payload['context_variables'] ?? null) ? $input->payload['context_variables'] : []);
    }

    private function isUserAuthorized(int $userId, string $permission): bool
    {
        $user = User::query()->find($userId);
        if ($user === null) {
            return false;
        }

        if ($user->hasRole('super-admin', 'admin') || $user->isSuperAdmin()) {
            return true;
        }

        try {
            return $user->hasPermissionTo($permission, 'admin');
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }
}
