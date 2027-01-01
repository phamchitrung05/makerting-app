<?php

namespace Modules\AiWorkflow\Registries;

use InvalidArgumentException;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Nodes\AbstractWorkflowNodeExecutor;
use Modules\Core\Contracts\HasWorkflowNodeDefinitionContract;
use Modules\Core\Contracts\WorkflowNodeContract;
use Modules\Core\Contracts\WorkflowNodeExecutorContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry trung tâm quản lý toàn bộ bộ thực thi Node
 * (`WorkflowNodeExecutorContract`) và xuất metadata động cho Validator,
 * GraphRunner và API Catalog Canvas.
 * =====================================================================
 *
 * Nguyên tắc Plug-and-Play:
 * - Chống ghi đè âm thầm: đăng ký lặp cùng class -> bỏ qua (idempotent);
 *   khác class nhưng trùng `type()` -> ném `InvalidArgumentException`.
 * - Hỗ trợ song song cả 9 Node lõi dựng sẵn lẫn mọi Node mở rộng do các
 *   module khác đăng ký vào lúc `boot()`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(), has(), isKnownType(), get(), all(): đăng ký và tra cứu executor.
 * - isTriggerType(), pausesExecution(), allowedSourceHandles(): đọc hành vi node.
 * - validateNodeData(): kiểm định cấu hình; toCatalogList(), serializeExecutor(): xuất metadata.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): executor và cấu hình → metadata hoặc lỗi kiểm định.
 * =====================================================================
 */
class WorkflowNodeRegistry implements WorkflowNodeRegistryContract
{
    /**
     * @var array<string, WorkflowNodeExecutorContract>
     */
    private array $executors = [];

    /** INPUT: Executor/dịch vụ. OUTPUT: Đăng ký vào container/registry; EXCEPTION: chặn ghi đè type khác class. */
    public function register(WorkflowNodeExecutorContract $executor): void
    {
        $type = trim($executor->type());
        if ($type === '') {
            throw new InvalidArgumentException('Mã loại Node (`type()`) không được để trống.');
        }

        if (isset($this->executors[$type])) {
            $existingClass = get_class($this->executors[$type]);
            $incomingClass = get_class($executor);
            if ($existingClass !== $incomingClass) {
                throw new InvalidArgumentException(
                    "Loại Node `{$type}` đã được đăng ký bởi `{$existingClass}`, không thể ghi đè bởi `{$incomingClass}`.",
                );
            }

            return;
        }

        $this->executors[$type] = $executor;
    }

    /** INPUT: Mã loại. OUTPUT: Đã đăng ký executor hay chưa. */
    public function has(string $type): bool
    {
        return isset($this->executors[$type]);
    }

    /** INPUT: Mã loại. OUTPUT: Node lõi hoặc plugin đã được biết. */
    public function isKnownType(string $type): bool
    {
        return isset($this->executors[$type]) || WorkflowNodeType::tryFrom($type) !== null;
    }

    /** INPUT: Mã loại. OUTPUT: Executor tương ứng hoặc null. */
    public function get(string $type): ?WorkflowNodeExecutorContract
    {
        return $this->executors[$type] ?? null;
    }

    /** INPUT: Không có. OUTPUT: Map các executor đã đăng ký. */
    public function all(): array
    {
        return $this->executors;
    }

    /** INPUT: Mã loại. OUTPUT: Có thuộc danh mục kích hoạt hay không. */
    public function isTriggerType(string $type): bool
    {
        $executor = $this->get($type);
        if ($executor instanceof HasWorkflowNodeDefinitionContract) {
            return $executor->category() === HasWorkflowNodeDefinitionContract::CATEGORY_TRIGGER;
        }

        return WorkflowNodeType::tryFrom($type) === WorkflowNodeType::Trigger;
    }

    /** INPUT: Loại và cấu hình node. OUTPUT: Có neo chờ theo cấu hình hiện tại hay không. */
    public function pausesExecution(string $type, array $data = []): bool
    {
        $executor = $this->get($type);
        if ($executor instanceof HasWorkflowNodeDefinitionContract) {
            return $executor->pausesExecution($data);
        }

        $builtin = WorkflowNodeType::tryFrom($type);

        return $builtin !== null && in_array($builtin, [
            WorkflowNodeType::CollectBrief,
            WorkflowNodeType::FollowupWait,
            WorkflowNodeType::HandoffEscalate,
        ], true);
    }

    /** INPUT: Loại và cấu hình node. OUTPUT: Các cổng nguồn được phép nối. */
    public function allowedSourceHandles(string $type, array $data = []): array
    {
        $executor = $this->get($type);
        if ($executor instanceof HasWorkflowNodeDefinitionContract) {
            return array_values(array_unique($executor->allowedSourceHandles($data)));
        }

        $builtin = WorkflowNodeType::tryFrom($type);

        return $builtin !== null ? $builtin->defaultSourceHandles() : ['out'];
    }

    /** INPUT: Loại, cấu hình và mức kiểm định. OUTPUT: Lỗi do executor cung cấp. */
    public function validateNodeData(string $type, array $data, bool $strict): array
    {
        $executor = $this->get($type);
        if ($executor instanceof HasWorkflowNodeDefinitionContract) {
            return $executor->validateData($data, $strict);
        }

        return [];
    }

    /** INPUT: Registry hiện tại. OUTPUT: Metadata node lõi và plugin theo thứ tự. */
    public function toCatalogList(): array
    {
        $itemsByType = [];

        // 1. Giữ thứ tự chuẩn cho 9 loại Node lõi dựng sẵn.
        foreach (WorkflowNodeType::cases() as $builtin) {
            $type = $builtin->value;
            $executor = $this->executors[$type] ?? null;
            $itemsByType[$type] = $executor !== null
                ? $this->serializeExecutor($executor, isBuiltin: true)
                : $builtin->toCatalogItem(isRegistered: false);
        }

        // 2. Nối tiếp toàn bộ Node mở rộng (plugin nodes) do các module khác đăng ký.
        foreach ($this->executors as $type => $executor) {
            if (! isset($itemsByType[$type])) {
                $itemsByType[$type] = $this->serializeExecutor($executor, isBuiltin: false);
            }
        }

        return array_values($itemsByType);
    }

    /**
     * @return array<string, mixed>
     * INPUT: Executor và cờ lõi. OUTPUT: Metadata gồm group_key, hỗ trợ contract cũ.
     */
    private function serializeExecutor(WorkflowNodeExecutorContract $executor, bool $isBuiltin): array
    {
        $type = $executor->type();
        $builtin = WorkflowNodeType::tryFrom($type);

        if ($executor instanceof HasWorkflowNodeDefinitionContract) {
            $defaultData = $executor->defaultData();

            return [
                'value'           => $type,
                'label'           => $executor->label(),
                'category'        => $executor->category(),
                'group_key'       => $executor instanceof WorkflowNodeContract
                    ? $executor->groupKey()
                    : ($builtin?->groupKey() ?? AbstractWorkflowNodeExecutor::resolveGroupKeyFromCategory($executor->category())),
                'description'     => $executor->description(),
                'icon'            => $executor->icon(),
                'color'           => $executor->color(),
                'execution_mode'  => $executor->executionMode(),
                'can_pause'       => $executor->pausesExecution($defaultData) || ($builtin?->canPause() ?? false),
                'default_handles' => $executor->allowedSourceHandles($defaultData),
                'default_data'    => $defaultData,
                'config_schema'   => $executor->configSchema(),
                'is_builtin'      => $isBuiltin,
                'is_executable'   => true,
            ];
        }

        return [
            'value'           => $type,
            'label'           => $executor->label(),
            'category'        => $builtin?->category() ?? HasWorkflowNodeDefinitionContract::CATEGORY_ACTION,
            'group_key'       => $builtin?->groupKey() ?? WorkflowNodeContract::GROUP_PHP_LOGIC,
            'description'     => $builtin?->description() ?? '',
            'icon'            => $builtin?->icon() ?? 'tabler-box',
            'color'           => $builtin?->color() ?? 'primary',
            'execution_mode'  => $executor->executionMode(),
            'can_pause'       => $builtin?->canPause() ?? false,
            'default_handles' => $builtin?->defaultSourceHandles() ?? ['out'],
            'default_data'    => [],
            'config_schema'   => [],
            'is_builtin'      => $isBuiltin,
            'is_executable'   => true,
        ];
    }
}
