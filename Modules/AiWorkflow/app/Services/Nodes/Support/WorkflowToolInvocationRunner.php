<?php

namespace Modules\AiWorkflow\Services\Nodes\Support;

use Laravel\Ai\Tools\Request as SdkToolRequest;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\Identity\Models\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhân gọi Tool dùng chung cho node PHP và AI, độc lập Agent kênh.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ nội suy và quản lý state.
 * - defaultData(), configSchema(), validateData(): cấu hình và kiểm định Tool.
 * - execute(): kiểm quyền/loại Tool, cô lập Shadow/Sandbox, chống trùng và gom ảnh.
 * - routeErrorOrFail(), buildContextVars(), isUserAuthorized(): xử lý lỗi/ngữ cảnh/quyền.
 * - buildIdempotencyKey(), ksortRecursive(): tạo khóa ổn định tương thích phiên cũ.
 * - isReadOnlyTool(), gatewayLastRunId(): kiểm mức tác động và theo dõi lượt AI.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): node/state/sự kiện → DTO kết quả và patch.
 * SIDE EFFECT: Tool có thể ghi dữ liệu/gọi AI; không tự mở transaction.
 * EXCEPTION: Ném lại lỗi được callback cho phép để Queue retry.
 * =====================================================================
 */
class WorkflowToolInvocationRunner
{
    public const IDEMPOTENCY_NONE = 'none';
    public const IDEMPOTENCY_PER_RUN = 'per_run';
    public const IDEMPOTENCY_PER_BRIEF_VERSION = 'per_brief_version';

    /** INPUT: Bộ nội suy và quản lý state tùy chọn. OUTPUT: Runner dùng chung. */
    public function __construct(
        private readonly WorkflowStateInterpolator $interpolator,
        private readonly WorkflowRunStateManager $stateManager = new WorkflowRunStateManager(),
    ) {}

    /** INPUT: Không có. OUTPUT: Cấu hình tương thích tool_action cũ. */
    public function defaultData(): array
    {
        return [
            'tool_key' => '', 'output_key' => 'last_tool', 'extract_first_item' => false,
            'idempotency_mode' => self::IDEMPOTENCY_NONE,
            'queue_attachments_for_channel' => false, 'arguments' => [],
        ];
    }

    /** INPUT: Loại PHP/AI được phép chọn. OUTPUT: Schema cấu hình cho Canvas. */
    public function configSchema(string $expectedKind): array
    {
        return [
            ['key' => 'tool_key', 'type' => 'tool_picker', 'label' => 'Công cụ hệ thống', 'required' => true, 'execution_kind' => $expectedKind],
            ['key' => 'output_key', 'type' => 'text', 'label' => 'Tên biến lưu kết quả', 'required' => true],
            ['key' => 'idempotency_mode', 'type' => 'select', 'label' => 'Chống chạy trùng (Idempotency)', 'options' => [self::IDEMPOTENCY_NONE, self::IDEMPOTENCY_PER_RUN, self::IDEMPOTENCY_PER_BRIEF_VERSION]],
            ['key' => 'arguments', 'type' => 'key_value', 'label' => 'Tham số đầu vào'],
            ['key' => 'extract_first_item', 'type' => 'boolean', 'label' => 'Tách nhanh phần tử đầu tiên'],
            ['key' => 'queue_attachments_for_channel', 'type' => 'boolean', 'label' => 'Đẩy ảnh/file vào khay bàn giao cho Agent kênh'],
        ];
    }

    /** INPUT: Cấu hình, mức kiểm định và loại Tool. OUTPUT: Lỗi; PHP vẫn chấp nhận Tool legacy. */
    public function validateData(array $data, bool $strict, string $expectedKind): array
    {
        $mode = strtolower(trim((string) ($data['idempotency_mode'] ?? self::IDEMPOTENCY_NONE)));
        if ($mode !== '' && ! in_array($mode, [self::IDEMPOTENCY_NONE, self::IDEMPOTENCY_PER_RUN, self::IDEMPOTENCY_PER_BRIEF_VERSION], true)) {
            return [['code' => 'invalid_idempotency_mode', 'message' => "Chế độ chống chạy trùng `{$mode}` không hợp lệ."]];
        }
        $toolKey = trim((string) ($data['tool_key'] ?? ''));
        if ($toolKey === '') {
            return $strict ? [['code' => 'missing_tool_key', 'message' => 'Node Tool chưa chọn công cụ (`tool_key`).']] : [];
        }
        if (! app()->bound(AgentToolRegistryContract::class)) {
            return [];
        }
        $registry = app(AgentToolRegistryContract::class);
        if (! $registry->has($toolKey)) {
            return $strict ? [['code' => 'unknown_tool_key', 'message' => "Công cụ `{$toolKey}` chưa được đăng ký trong hệ thống."]] : [];
        }
        $studioTool = $registry->get($toolKey);
        if ($studioTool instanceof HasToolMetadataContract && ! ($studioTool instanceof WorkflowCallableToolContract)) {
            return [['code' => 'TOOL_NOT_WORKFLOW_CALLABLE', 'message' => "Công cụ nội bộ `{$toolKey}` không được phép gọi trực tiếp từ Workflow."]];
        }
        if (! $studioTool instanceof WorkflowCallableToolContract) {
            return $strict && $expectedKind === WorkflowCallableToolContract::KIND_AI
                ? [['code' => 'tool_not_ai_workflow_callable', 'message' => 'Công cụ AI phải khai báo WorkflowCallableToolContract với loại AI.']]
                : [];
        }
        if ($studioTool->workflowExecutionKind() !== $expectedKind) {
            return [['code' => 'mismatched_tool_kind', 'message' => "Công cụ `{$toolKey}` không thuộc loại `{$expectedKind}` của node."]];
        }
        $rawArgs = is_array($data['arguments'] ?? null) ? $data['arguments'] : [];
        if (method_exists($studioTool, 'validateWorkflowToolArguments')) {
            return $studioTool->validateWorkflowToolArguments($rawArgs, $strict);
        }
        $errors = [];
        if ($strict) {
            foreach ($studioTool->workflowFieldsSchema() as $field) {
                $key = trim((string) ($field['key'] ?? ''));
                $value = $rawArgs[$key] ?? null;
                if ($key !== '' && ! empty($field['required']) && ($value === null || $value === [] || (is_string($value) && trim($value) === ''))) {
                    $errors[] = ['code' => 'MISSING_TOOL_ARGUMENT', 'message' => "Thiếu tham số bắt buộc `{$key}`."];
                }
            }
        }
        return $errors;
    }

    /**
     * INPUT: Node, state, sự kiện, ngữ cảnh, callback retry và loại Tool tùy chọn.
     * OUTPUT: DTO kết quả; SIDE EFFECT: gọi Tool sau kiểm quyền/loại và cô lập Shadow/Sandbox.
     * EXCEPTION/TRANSACTION: Ném lại lỗi callback cho phép; Tool tự quản lý transaction.
     */
    public function execute(array $node, array $state, WorkflowDispatchInputDto $input, array $context = [], ?callable $shouldRethrowException = null, ?string $expectedKind = null): WorkflowStepResultDto
    {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $toolKey = trim((string) ($data['tool_key'] ?? ''));
        $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];
        if ($toolKey === '') {
            return WorkflowStepResultDto::failed('Node Tool chưa khai báo `tool_key`.');
        }
        if (! app()->bound(AgentToolRegistryContract::class)) {
            return WorkflowStepResultDto::failed('AgentToolRegistryContract chưa được khởi tạo.');
        }
        $studioTool = app(AgentToolRegistryContract::class)->get($toolKey);
        if ($studioTool === null) {
            return WorkflowStepResultDto::failed("Công cụ `{$toolKey}` không tồn tại trong hệ thống.");
        }
        if ($studioTool instanceof HasToolMetadataContract && ! ($studioTool instanceof WorkflowCallableToolContract)) {
            return $this->routeErrorOrFail("Công cụ nội bộ `{$toolKey}` không được phép gọi trực tiếp từ Workflow.", $wiredHandles, ['tool' => $toolKey, 'error' => 'tool_not_workflow_callable']);
        }
        $resolvedExpectedKind = $expectedKind ?? (($node['type'] ?? '') === 'ai_tool_action' ? WorkflowCallableToolContract::KIND_AI : WorkflowCallableToolContract::KIND_PHP);
        if ($studioTool instanceof WorkflowCallableToolContract && $studioTool->workflowExecutionKind() !== $resolvedExpectedKind) {
            return $this->routeErrorOrFail("Công cụ `{$toolKey}` không thuộc loại `{$resolvedExpectedKind}` của node.", $wiredHandles, ['tool' => $toolKey, 'error' => 'mismatched_tool_kind']);
        }
        $effectiveUserId = $input->userId ?? (isset($context['workflow_owner_id']) ? (int) $context['workflow_owner_id'] : null);
        $isTrustedSystemWorkflow = (bool) ($context['workflow_is_system'] ?? false);
        $requiredPerm = $studioTool->requiredPermission();
        if (
            $requiredPerm !== null
            && $requiredPerm !== ''
            && ! ($isTrustedSystemWorkflow && $effectiveUserId === null)
            && ($effectiveUserId === null || ! $this->isUserAuthorized($effectiveUserId, $requiredPerm))
        ) {
            return $this->routeErrorOrFail(
                "Người dùng #{$effectiveUserId} không có quyền `{$requiredPerm}` để chạy công cụ `{$toolKey}`.",
                $wiredHandles, ['tool' => $toolKey, 'error' => 'permission_denied'],
            );
        }
        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);
        $rawArgs = is_array($data['arguments'] ?? null) ? $data['arguments'] : [];
        $resolvedArgs = $this->interpolator->interpolate($rawArgs, $vars);
        $resolvedArgs = is_array($resolvedArgs) ? $resolvedArgs : [];
        $outputKey = trim((string) ($data['output_key'] ?? '')) ?: 'last_tool';
        if ($input->isShadow && ! $this->isReadOnlyTool($studioTool)) {
            $shadowResult = ['ok' => true, 'shadow_skipped' => true, 'tool' => $toolKey];
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success', statePatch: [$outputKey => $shadowResult],
                output: ['tool' => $toolKey, 'arguments' => $resolvedArgs, 'shadow_blocked_write' => true, 'result' => $shadowResult],
            );
        }
        if ($input->isSandbox && ! $this->isReadOnlyTool($studioTool) && $toolKey !== 'order.send_debt_alert') {
            $simulated = ['ok' => true, 'sandbox_simulated' => true, 'tool' => $toolKey, 'arguments' => $resolvedArgs];
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success', statePatch: [$outputKey => $simulated], output: $simulated,
            );
        }
        $mode = strtolower(trim((string) ($data['idempotency_mode'] ?? self::IDEMPOTENCY_NONE)));
        $idempotencyKey = $this->buildIdempotencyKey($node, $toolKey, $mode, $state, $resolvedArgs);
        if ($idempotencyKey !== null && $this->stateManager->hasIdempotencyKey($state, $idempotencyKey)) {
            $cachedRecord = $this->stateManager->getIdempotencyRecord($state, $idempotencyKey);
            $cachedResult = is_array($cachedRecord['result'] ?? null) ? $cachedRecord['result'] : ['cached' => true];
            $cachedPatch = [$outputKey => $cachedResult];
            if ((bool) ($data['extract_first_item'] ?? false) && is_array($cachedResult['items'] ?? null)) {
                $cachedPatch[$outputKey . '_first'] = $cachedResult['items'][0] ?? null;
            }
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success', statePatch: $cachedPatch,
                output: ['tool' => $toolKey, 'arguments' => $resolvedArgs, 'result' => $cachedResult, 'idempotent_hit' => true, 'idempotency_key' => $idempotencyKey],
            );
        }
        $execContext = new AgentExecutionContext(
            userId: $effectiveUserId,
            channelGroupId: isset($input->payload['channel_group_id']) ? (int) $input->payload['channel_group_id'] : null,
            conversationId: $input->correlationId !== null ? (string) $input->correlationId : null,
            variables: $this->buildContextVars($data, $input),
        );
        try {
            $beforeAiRunId = $this->gatewayLastRunId();
            $rawResult = (string) $studioTool->toSdkTool($execContext)->handle(new SdkToolRequest($resolvedArgs));
            $afterAiRunId = $this->gatewayLastRunId();
            $decoded = json_decode($rawResult, true);
            $parsed = is_array($decoded) ? $decoded : ['raw' => $rawResult];
            $aiExecutionId = $parsed['ai_run_id'] ?? $parsed['ai_execution_id'] ?? ($afterAiRunId !== $beforeAiRunId ? $afterAiRunId : null);
            if (is_array($decoded) && array_key_exists('ok', $decoded) && $decoded['ok'] === false) {
                $errMsg = (string) ($decoded['message'] ?? $decoded['error'] ?? "Công cụ `{$toolKey}` trả về lỗi.");
                return $this->routeErrorOrFail($errMsg, $wiredHandles, $parsed, [$outputKey => $parsed]);
            }
            $patch = [$outputKey => $parsed];
            if ((bool) ($data['extract_first_item'] ?? false) && is_array($parsed['items'] ?? null)) {
                $patch[$outputKey . '_first'] = $parsed['items'][0] ?? null;
            }
            if ($idempotencyKey !== null) {
                $patch[WorkflowRunStateManager::PATCH_RECORD_IDEMPOTENCY] = ['key' => $idempotencyKey, 'result' => $parsed];
            }
            $attachments = [];
            if (is_array($parsed['attachment'] ?? null)) {
                $attachments[] = $parsed['attachment'];
            } elseif (is_array($parsed['attachments'] ?? null)) {
                $attachments = $parsed['attachments'];
            }
            if ($attachments === [] && (! empty($parsed['url']) || ! empty($parsed['media_asset_id']))) {
                $attachments[] = [
                    'type' => 'image', 'media_asset_id' => $parsed['media_asset_id'] ?? null,
                    'url' => $parsed['url'] ?? null, 'title' => $parsed['title'] ?? $parsed['name'] ?? null,
                    'mime' => $parsed['mime'] ?? $parsed['mime_type'] ?? 'image/png',
                ];
            }
            $proofImages = is_array($parsed['proof_images'] ?? null) ? $parsed['proof_images'] : [];
            if (isset($proofImages['client_preview_url'])) {
                $proofImages = [$proofImages];
            }
            foreach ($proofImages as $proof) {
                if (is_array($proof) && is_string($proof['client_preview_url'] ?? null) && trim($proof['client_preview_url']) !== '') {
                    $attachments[] = ['type' => 'image', 'url' => $proof['client_preview_url'], 'title' => $proof['title'] ?? null, 'mime' => 'image/png'];
                }
            }
            $attachments = $this->stateManager->mergeUniqueAttachments([], $attachments);
            if ($attachments !== [] && (bool) ($data['queue_attachments_for_channel'] ?? false)) {
                $patch[WorkflowRunStateManager::PATCH_APPEND_ATTACHMENTS] = $attachments;
                $attachments = [];
            }
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'success', statePatch: $patch,
                output: ['tool' => $toolKey, 'arguments' => $resolvedArgs, 'result' => $parsed, 'idempotent_hit' => false, 'idempotency_key' => $idempotencyKey],
                attachments: $attachments, aiExecutionId: $aiExecutionId,
            );
        } catch (Throwable $e) {
            if ($shouldRethrowException !== null && $shouldRethrowException($e)) {
                throw $e;
            }
            return $this->routeErrorOrFail($e->getMessage(), $wiredHandles, ['tool' => $toolKey, 'exception' => get_class($e)]);
        }
    }

    /** INPUT: Lỗi, dây nối, output và patch. OUTPUT: Chuyển error nếu có dây; nếu không thất bại. */
    private function routeErrorOrFail(string $message, array $wiredHandles, array $output = [], array $statePatch = []): WorkflowStepResultDto
    {
        return in_array('error', $wiredHandles, true)
            ? WorkflowStepResultDto::succeeded(
                nextHandle: 'error', statePatch: array_merge($statePatch, ['last_tool_error' => $message]),
                output: array_merge($output, ['routed_to_error_handle' => true, 'message' => $message]),
            )
            : WorkflowStepResultDto::failed($message, 'error', $output);
    }

    /** INPUT: Cấu hình và sự kiện. OUTPUT: Ngữ cảnh truy vấn/tri thức, cờ cô lập và hội thoại cho Tool. */
    private function buildContextVars(array $data, WorkflowDispatchInputDto $input): array
    {
        $allowedEntities = is_array($data['allowed_query_entities'] ?? null)
            ? $data['allowed_query_entities']
            : (app()->bound(QueryableEntityRegistryContract::class)
                ? array_keys(app(QueryableEntityRegistryContract::class)->all())
                : ['product', 'order', 'customer', 'media', 'writing_style', 'visual_style']);
        $vars = ['allowed_query_entities' => $allowedEntities];
        if ($input->correlationType === 'inbox_conversation' && $input->correlationId !== null) {
            $vars['inbox_conversation_id'] = $input->correlationId;
            $vars['conversation_id'] = $input->correlationId;
        }
        $vars = array_merge($vars, is_array($input->payload['context_variables'] ?? null) ? $input->payload['context_variables'] : []);
        $domains = $data['allowed_knowledge_domains'] ?? $input->payload['allowed_knowledge_domains'] ?? null;
        if (is_array($domains)) {
            $vars['allowed_knowledge_domains'] = $domains;
        }
        // Cờ cô lập lấy từ DTO tin cậy, không cho context_variables ghi đè.
        return array_merge($vars, ['sandbox_mode' => $input->isSandbox, 'shadow_mode' => $input->isShadow]);
    }

    /** INPUT: ID người dùng và quyền. OUTPUT: Quyền Spatie guard admin; chỉ đọc DB. */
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

    /** INPUT: Node, Tool, chế độ, state và tham số. OUTPUT: Khóa tương thích cache cũ hoặc null. */
    private function buildIdempotencyKey(array $node, string $toolKey, string $mode, array $state, array $resolvedArgs): ?string
    {
        if (! in_array($mode, [self::IDEMPOTENCY_PER_RUN, self::IDEMPOTENCY_PER_BRIEF_VERSION], true)) {
            return null;
        }
        $scope = $mode === self::IDEMPOTENCY_PER_BRIEF_VERSION ? 'bv' . $this->stateManager->briefVersion($state) : 'run';
        $argsHash = substr(hash('sha256', (string) json_encode($this->ksortRecursive($resolvedArgs), JSON_UNESCAPED_UNICODE)), 0, 16);
        $nodeId = trim((string) ($node['id'] ?? 'tool')) ?: 'tool';
        return "{$nodeId}:{$toolKey}:{$scope}:{$argsHash}";
    }

    /** INPUT: Tool đã đăng ký. OUTPUT: Chỉ cho phép đọc khi metadata khai báo rõ IMPACT_READ. */
    private function isReadOnlyTool(StudioToolContract $studioTool): bool
    {
        return $studioTool instanceof HasToolMetadataContract && $studioTool->impactLevel() === HasToolMetadataContract::IMPACT_READ;
    }

    /** INPUT: Mảng lồng nhau. OUTPUT: Bản sao sắp xếp khóa đệ quy để băm ổn định. */
    private function ksortRecursive(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->ksortRecursive($value);
            }
        }
        ksort($input);
        return $input;
    }

    /** INPUT: Gateway trong container nếu có. OUTPUT: Mã lượt AI gần nhất (int|string), không gọi model. */
    private function gatewayLastRunId(): int|string|null
    {
        if (! app()->bound(CoreAiGatewayContract::class)) {
            return null;
        }
        $gateway = app(CoreAiGatewayContract::class);
        return method_exists($gateway, 'lastRun') ? $gateway->lastRun()?->id : null;
    }
}
