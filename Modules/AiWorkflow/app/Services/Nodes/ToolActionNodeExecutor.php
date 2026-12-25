<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Laravel\Ai\Tools\Request as SdkToolRequest;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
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
    public const IDEMPOTENCY_NONE = 'none';

    public const IDEMPOTENCY_PER_RUN = 'per_run';

    public const IDEMPOTENCY_PER_BRIEF_VERSION = 'per_brief_version';

    private readonly WorkflowRunStateManager $stateManager;

    public function __construct(
        private readonly WorkflowStateInterpolator $interpolator,
        ?WorkflowRunStateManager $stateManager = null,
    ) {
        $this->stateManager = $stateManager ?? new WorkflowRunStateManager();
    }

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
            'tool_key'                      => '',
            'output_key'                    => 'last_tool',
            'extract_first_item'            => false,
            'idempotency_mode'              => self::IDEMPOTENCY_NONE,
            'queue_attachments_for_channel' => false,
            'arguments'                     => [],
        ];
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'tool_key', 'type' => 'tool_picker', 'label' => 'Công cụ hệ thống', 'required' => true],
            ['key' => 'output_key', 'type' => 'text', 'label' => 'Tên biến lưu kết quả', 'required' => true],
            ['key' => 'idempotency_mode', 'type' => 'select', 'label' => 'Chống chạy trùng (Idempotency)', 'options' => [self::IDEMPOTENCY_NONE, self::IDEMPOTENCY_PER_RUN, self::IDEMPOTENCY_PER_BRIEF_VERSION]],
            ['key' => 'arguments', 'type' => 'key_value', 'label' => 'Tham số đầu vào'],
            ['key' => 'extract_first_item', 'type' => 'boolean', 'label' => 'Tách nhanh phần tử đầu tiên'],
            ['key' => 'queue_attachments_for_channel', 'type' => 'boolean', 'label' => 'Đẩy ảnh/file vào khay bàn giao cho Agent kênh'],
        ];
    }

    public function validateData(array $data, bool $strict): array
    {
        $idempotencyMode = strtolower(trim((string) ($data['idempotency_mode'] ?? self::IDEMPOTENCY_NONE)));
        if ($idempotencyMode !== '' && ! in_array($idempotencyMode, [self::IDEMPOTENCY_NONE, self::IDEMPOTENCY_PER_RUN, self::IDEMPOTENCY_PER_BRIEF_VERSION], true)) {
            return [['code' => 'invalid_idempotency_mode', 'message' => "Chế độ chống chạy trùng `{$idempotencyMode}` không hợp lệ."]];
        }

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

        // Task 6 (Shadow Mode): tuyệt đối chặn thực thi các Tool có khả năng ghi DB / gửi tin ra ngoài.
        if ($input->isShadow && ! $this->isReadOnlyToolKey($toolKey)) {
            $shadowResult = ['ok' => true, 'shadow_skipped' => true, 'tool' => $toolKey];

            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success',
                statePatch: [$outputKey => $shadowResult],
                output: [
                    'tool'                 => $toolKey,
                    'arguments'            => $resolvedArgs,
                    'shadow_blocked_write' => true,
                    'result'               => $shadowResult,
                ],
            );
        }

        $idempotencyMode = strtolower(trim((string) ($data['idempotency_mode'] ?? self::IDEMPOTENCY_NONE)));
        $idempotencyKey = $this->buildIdempotencyKey($node, $toolKey, $idempotencyMode, $state, $resolvedArgs);

        if ($idempotencyKey !== null && $this->stateManager->hasIdempotencyKey($state, $idempotencyKey)) {
            $cachedRecord = $this->stateManager->getIdempotencyRecord($state, $idempotencyKey);
            $cachedResult = is_array($cachedRecord['result'] ?? null) ? $cachedRecord['result'] : ['cached' => true];
            $cachedPatch = [$outputKey => $cachedResult];
            if ((bool) ($data['extract_first_item'] ?? false) && is_array($cachedResult['items'] ?? null)) {
                $cachedPatch[$outputKey . '_first'] = $cachedResult['items'][0] ?? null;
            }

            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success',
                statePatch: $cachedPatch,
                output: [
                    'tool'            => $toolKey,
                    'arguments'       => $resolvedArgs,
                    'result'          => $cachedResult,
                    'idempotent_hit'  => true,
                    'idempotency_key' => $idempotencyKey,
                ],
            );
        }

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
            if ($idempotencyKey !== null) {
                $patch[WorkflowRunStateManager::PATCH_RECORD_IDEMPOTENCY] = [
                    'key'    => $idempotencyKey,
                    'result' => $parsed,
                ];
            }

            $attachments = [];
            if (is_array($parsed['attachment'] ?? null)) {
                $attachments[] = $parsed['attachment'];
            } elseif (is_array($parsed['attachments'] ?? null)) {
                $attachments = $parsed['attachments'];
            }

            $queueForChannel = (bool) ($data['queue_attachments_for_channel'] ?? false);
            if ($attachments !== [] && $queueForChannel) {
                $patch[WorkflowRunStateManager::PATCH_APPEND_ATTACHMENTS] = $attachments;
                $attachments = [];
            }

            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success',
                statePatch: $patch,
                output: [
                    'tool'            => $toolKey,
                    'arguments'       => $resolvedArgs,
                    'result'          => $parsed,
                    'idempotent_hit'  => false,
                    'idempotency_key' => $idempotencyKey,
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

    /**
     * CHỨC NĂNG: Dựng khóa chống chạy trùng (`idempotency_key`) ổn định theo `per_run` hoặc `per_brief_version`.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $resolvedArgs
     */
    private function buildIdempotencyKey(
        array $node,
        string $toolKey,
        string $mode,
        array $state,
        array $resolvedArgs,
    ): ?string {
        if (! in_array($mode, [self::IDEMPOTENCY_PER_RUN, self::IDEMPOTENCY_PER_BRIEF_VERSION], true)) {
            return null;
        }

        $scope = $mode === self::IDEMPOTENCY_PER_BRIEF_VERSION
            ? 'bv' . $this->stateManager->briefVersion($state)
            : 'run';
        $sortedArgs = $this->ksortRecursive($resolvedArgs);
        $argsHash = substr(hash('sha256', (string) json_encode($sortedArgs, JSON_UNESCAPED_UNICODE)), 0, 16);
        $nodeId = trim((string) ($node['id'] ?? 'tool')) ?: 'tool';

        return "{$nodeId}:{$toolKey}:{$scope}:{$argsHash}";
    }

    /**
     * CHỨC NĂNG: Xác định công cụ chỉ đọc (an toàn để chạy đối chiếu trong Shadow Mode).
     */
    private function isReadOnlyToolKey(string $toolKey): bool
    {
        $clean = strtolower(trim($toolKey));
        if (in_array($clean, ['studio.query_data', 'studio.search_knowledge', 'studio.executive_summary', 'workflow.inspect_runs'], true)) {
            return true;
        }

        return preg_match('/\.(?:query|search|list|get|inspect|lookup|read|summary|check)/', $clean) === 1;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function ksortRecursive(array $input): array
    {
        foreach ($input as $k => $v) {
            if (is_array($v)) {
                $input[$k] = $this->ksortRecursive($v);
            }
        }
        ksort($input);

        return $input;
    }
}
