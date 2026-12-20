<?php

namespace Modules\AiAgentStudio\Services\Delegation;

use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\StudioUserPermissionChecker;
use Modules\Core\Contracts\AgentDispatchHandlerContract;
use Modules\Core\Contracts\AgentDispatchRegistryContract;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\DTOs\AgentDispatchRequestDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối thực thi cho cổng `studio.delegate_agent`
 * (`AgentDelegationExecutor`), kết nối `AgentDelegationPolicy` (allowlist
 * config), `AgentDispatchRegistryContract` (handlers tầng 4) và kiểm quyền
 * Spatie của người ra lệnh.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - execute(array, AgentExecutionContextContract): phân nhánh `list` / `dispatch`.
 * - listDelegatableAgents(AgentExecutionContextContract): liệt kê các agent active
 *   được phép điều phối (gồm cả bản nhân bản Hoa/Hùng) kèm kênh & persona phụ trách.
 * - dispatchDirective(array, AgentExecutionContextContract): kiểm duyệt policy/quyền,
 *   đóng gói `AgentDispatchRequestDto` và chuyển cho handler tầng 4 xử lý.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng tham số tool và `AgentExecutionContextContract`.
 * - OUTPUT: Mảng JSON chuẩn hóa trả về cho `DelegateToAgentTool`.
 * =====================================================================
 */
class AgentDelegationExecutor
{
    public function __construct(
        protected readonly AgentDispatchRegistryContract $registry,
        protected readonly AgentDelegationPolicy $policy,
    ) {}

    /**
     * CHỨC NĂNG: Điều hướng yêu cầu `action = list | dispatch` từ `DelegateToAgentTool`.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args, AgentExecutionContextContract $context): array
    {
        $action = strtolower(trim((string) ($args['action'] ?? 'list')));

        return match ($action) {
            'list'     => $this->listDelegatableAgents($context),
            'dispatch' => $this->dispatchDirective($args, $context),
            default    => [
                'ok'      => false,
                'error'   => 'invalid_action',
                'message' => "Tham số `action` không hợp lệ (`{$action}`). Chỉ hỗ trợ `list` hoặc `dispatch`.",
            ],
        };
    }

    /**
     * CHỨC NĂNG: Liệt kê toàn bộ Agent đang hoạt động được phép điều phối (kèm các bản
     * nhân bản như Hoa/Hùng và danh sách kênh/persona từng agent đang phụ trách).
     *
     * @return array<string, mixed>
     */
    public function listDelegatableAgents(AgentExecutionContextContract $context): array
    {
        if (! Schema::hasTable('ai_agents')) {
            return [
                'ok'     => true,
                'action' => 'list',
                'count'  => 0,
                'agents' => [],
            ];
        }

        $agents = AiAgent::query()
            ->where('is_active', true)
            ->orderBy('module_scope')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'module_scope', 'description']);

        $items = [];
        foreach ($agents as $agent) {
            $code = (string) $agent->code;
            $scope = (string) $agent->module_scope;

            if (! $this->policy->isAllowed($code, $scope)) {
                continue;
            }

            $handler = $this->registry->forScope($scope);
            if ($handler === null) {
                continue;
            }

            if (! StudioUserPermissionChecker::allows($handler->requiredPermission(), $context)) {
                continue;
            }

            $items[] = [
                'code'            => $code,
                'name'            => (string) $agent->name,
                'module_scope'    => $scope,
                'description'     => trim((string) ($agent->description ?? '')) ?: $handler->description(),
                'handler_label'   => $handler->label(),
                'supported_modes' => $handler->supportedModes(),
                'input_hint'      => $handler->inputHint(),
                'targets'         => $handler->describeTargets($code, $context),
            ];
        }

        return [
            'ok'                   => true,
            'action'               => 'list',
            'count'                => count($items),
            'default_mode'         => $this->policy->defaultMode(),
            'require_confirmation' => $this->policy->requiresConfirmation(),
            'agents'               => $items,
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm duyệt policy/quyền, đóng gói `AgentDispatchRequestDto` và truyền
     * chỉ thị cho `AgentDispatchHandlerContract` của module đích.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function dispatchDirective(array $args, AgentExecutionContextContract $context): array
    {
        $requestedCode = trim((string) ($args['agent_code'] ?? ''));
        $requestedScope = strtolower(trim((string) ($args['module_scope'] ?? '')));
        $directive = trim((string) ($args['directive'] ?? ''));
        $mode = strtolower(trim((string) ($args['mode'] ?? $this->policy->defaultMode())));
        $confirmed = (bool) ($args['confirmed'] ?? false);
        $targetId = isset($args['target_id']) && is_numeric($args['target_id']) && (int) $args['target_id'] > 0
            ? (int) $args['target_id']
            : null;
        $editedContent = isset($args['edited_content']) && is_string($args['edited_content'])
            ? trim($args['edited_content'])
            : null;

        [$resolvedCode, $resolvedScope, $handler, $resolveError] = $this->resolveTargetHandler(
            $requestedCode,
            $requestedScope,
        );

        if ($resolveError !== null || $handler === null) {
            return $resolveError ?? [
                'ok'      => false,
                'error'   => 'handler_not_found',
                'message' => 'Không tìm thấy handler điều phối phù hợp.',
            ];
        }

        if (! StudioUserPermissionChecker::allows($handler->requiredPermission(), $context)) {
            return [
                'ok'      => false,
                'error'   => 'permission_denied',
                'message' => 'Người ra lệnh chưa có quyền `' . (string) $handler->requiredPermission() . '` để điều phối nhóm agent này.',
            ];
        }

        if (! in_array($mode, $handler->supportedModes(), true)) {
            return [
                'ok'              => false,
                'error'           => 'unsupported_mode',
                'message'         => "Chế độ `{$mode}` không được hỗ trợ cho nhóm `{$resolvedScope}`.",
                'supported_modes' => $handler->supportedModes(),
            ];
        }

        // Chính sách xác nhận 2 bước áp cứng ở Tầng 3.
        $effectiveConfirmed = $this->policy->requiresConfirmation() ? $confirmed : true;

        $params = array_filter([
            'edited_content' => $editedContent !== '' ? $editedContent : null,
            'explicit_agent' => $requestedCode !== '',
        ], static fn ($v): bool => $v !== null);

        $dto = new AgentDispatchRequestDto(
            agentCode: $resolvedCode,
            moduleScope: $resolvedScope,
            directive: $directive,
            mode: $mode,
            confirmed: $effectiveConfirmed,
            targetId: $targetId,
            params: $params,
        );

        try {
            $result = $handler->dispatch($dto, $context);

            // Kiểm tra lại lần cuối nếu handler tự phân giải ra mã agent cụ thể của kênh (khi caller bỏ trống agent_code).
            if ($requestedCode === '' && $result->agentCode !== '' && ! $this->policy->isAllowed($result->agentCode, $resolvedScope)) {
                return [
                    'ok'      => false,
                    'error'   => 'agent_not_delegatable',
                    'message' => $this->policy->denialReason($result->agentCode, $resolvedScope)
                        ?? 'Agent đích không nằm trong danh sách cho phép.',
                ];
            }

            return $result->toArray();
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'error'   => 'dispatch_failed',
                'message' => 'Không thể truyền chỉ thị tới agent đích: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * CHỨC NĂNG: Phân giải `(agentCode, moduleScope, handler)` kèm kiểm duyệt DB & `AgentDelegationPolicy`.
     *
     * @return array{0: string, 1: string, 2: ?AgentDispatchHandlerContract, 3: ?array<string, mixed>}
     */
    private function resolveTargetHandler(string $requestedCode, string $requestedScope): array
    {
        if ($requestedCode !== '') {
            // Chặn cứng theo policy trước khi truy vấn DB (chặn đệ quy / agent kỹ thuật ngay lập tức).
            $agent = Schema::hasTable('ai_agents')
                ? AiAgent::query()->where('code', $requestedCode)->first(['id', 'code', 'module_scope', 'is_active'])
                : null;

            $scopeForPolicy = $agent !== null ? (string) $agent->module_scope : $requestedScope;
            if (! $this->policy->isAllowed($requestedCode, $scopeForPolicy)) {
                return ['', '', null, [
                    'ok'      => false,
                    'error'   => 'agent_not_delegatable',
                    'message' => $this->policy->denialReason($requestedCode, $scopeForPolicy),
                ]];
            }

            if ($agent === null) {
                return ['', '', null, [
                    'ok'      => false,
                    'error'   => 'agent_not_found',
                    'message' => "Không tìm thấy agent `{$requestedCode}` trong hệ thống.",
                ]];
            }

            if (! (bool) $agent->is_active) {
                return ['', '', null, [
                    'ok'      => false,
                    'error'   => 'agent_inactive',
                    'message' => "Agent `{$requestedCode}` hiện đang tắt (`is_active = false`).",
                ]];
            }

            $scope = (string) $agent->module_scope;
            $handler = $this->registry->forScope($scope);
            if ($handler === null) {
                return ['', '', null, [
                    'ok'      => false,
                    'error'   => 'handler_not_registered',
                    'message' => "Phạm vi `{$scope}` chưa đăng ký handler điều phối trong hệ thống.",
                ]];
            }

            return [(string) $agent->code, $scope, $handler, null];
        }

        // Trường hợp caller không truyền `agent_code` (vd sếp chỉ nêu tên khách -> để handler tự chọn đúng agent của kênh).
        $scope = $requestedScope;
        if ($scope === '') {
            $eligibleScopes = array_values(array_filter(
                $this->registry->scopes(),
                fn (string $s): bool => $this->policy->isScopeAllowed($s),
            ));

            if (count($eligibleScopes) === 1) {
                $scope = $eligibleScopes[0];
            } else {
                return ['', '', null, [
                    'ok'               => false,
                    'error'            => 'agent_code_required',
                    'message'          => 'Vui lòng gọi `action="list"` trước rồi truyền `agent_code` (hoặc `module_scope`) cần điều phối.',
                    'available_scopes' => $eligibleScopes,
                ]];
            }
        }

        if (! $this->policy->isScopeAllowed($scope)) {
            return ['', '', null, [
                'ok'      => false,
                'error'   => 'scope_not_delegatable',
                'message' => "Phạm vi `{$scope}` không nằm trong `allowed_scopes` của `config/delegatable_agents.php`.",
            ]];
        }

        $handler = $this->registry->forScope($scope);
        if ($handler === null) {
            return ['', '', null, [
                'ok'      => false,
                'error'   => 'handler_not_registered',
                'message' => "Phạm vi `{$scope}` chưa đăng ký handler điều phối.",
            ]];
        }

        return ['', $scope, $handler, null];
    }
}
