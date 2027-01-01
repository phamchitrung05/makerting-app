<?php

namespace Modules\AiAgentStudio\Registries;

use InvalidArgumentException;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry tổng hợp toàn bộ Tools cho AI Agent Studio.
 * =====================================================================
 *
 * Cài đặt `AgentToolRegistryContract` (Tầng 0) dưới dạng singleton ở
 * Tầng 3. Các module Tầng 2 (`Media`) và Tầng 4 (`VisualStyle`,
 * `WritingStyle`, `Blog`...) tự gọi `register()` trong `ServiceProvider::boot()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()       : đăng ký 1 StudioToolContract theo key duy nhất.
 * - has()            : kiểm tra key Tool đã đăng ký chưa.
 * - get()            : lấy Tool theo key.
 * - all()            : lấy toàn bộ Tool đã đăng ký.
 * - byModule()       : gom nhóm Tool theo module.
 * - resolveMany()    : lấy danh sách Tool hợp lệ từ mảng key.
 * - toMetadataList() : xuất danh sách metadata sạch cho API `/tools`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các instance `StudioToolContract` do module đăng ký lúc boot.
 * - OUTPUT: Kho tra cứu Tool cho `AgentStudioRunner` và Admin UI.
 * =====================================================================
 */
class AgentToolRegistry implements AgentToolRegistryContract
{
    /** @var array<string, StudioToolContract> */
    protected array $tools = [];

    /**
     * CHỨC NĂNG: Đăng ký 1 Tool vào kho tổng hợp (an toàn idempotent khi cùng class; báo lỗi nếu khác class tranh cùng key).
     * INPUT: StudioToolContract $tool. OUTPUT: void.
     * EXCEPTION: InvalidArgumentException nếu key rỗng hoặc xung đột giữa 2 class khác nhau.
     */
    public function register(StudioToolContract $tool): void
    {
        $key = trim($tool->key());
        if ($key === '') {
            throw new InvalidArgumentException('Key của StudioTool không được để trống.');
        }

        if (isset($this->tools[$key])) {
            $existingClass = $this->tools[$key]::class;
            $incomingClass = $tool::class;

            if ($existingClass === $incomingClass) {
                return;
            }

            throw new InvalidArgumentException(
                "Xung đột khóa StudioTool '{$key}': đã đăng ký bởi '{$existingClass}', không thể ghi đè bằng '{$incomingClass}'."
            );
        }

        $this->tools[$key] = $tool;
    }

    /** INPUT: string $key. OUTPUT: bool. */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->tools);
    }

    /** INPUT: string $key. OUTPUT: ?StudioToolContract. */
    public function get(string $key): ?StudioToolContract
    {
        return $this->tools[$key] ?? null;
    }

    /**
     * INPUT: không. OUTPUT: array<string, StudioToolContract>.
     */
    public function all(): array
    {
        return $this->tools;
    }

    /**
     * CHỨC NĂNG: Gom nhóm danh sách Tool theo slug module.
     * INPUT: không. OUTPUT: array<string, list<StudioToolContract>>.
     */
    public function byModule(): array
    {
        $grouped = [];
        foreach ($this->tools as $tool) {
            $module = $tool->module() ?: 'general';
            $grouped[$module][] = $tool;
        }

        ksort($grouped);

        return $grouped;
    }

    /**
     * CHỨC NĂNG: Lọc và giữ đúng thứ tự các Tool tồn tại từ mảng key.
     * INPUT: string[] $keys. OUTPUT: list<StudioToolContract>.
     */
    public function resolveMany(array $keys): array
    {
        $resolved = [];
        $seen = [];

        foreach ($keys as $key) {
            if (! is_string($key) || $key === '' || isset($seen[$key])) {
                continue;
            }
            if (isset($this->tools[$key])) {
                $seen[$key] = true;
                $resolved[] = $this->tools[$key];
            }
        }

        return $resolved;
    }

    /**
     * CHỨC NĂNG: Xuất metadata và schema Workflow cho Admin UI / API; Tool nội bộ không được gọi từ Workflow.
     * INPUT: không. OUTPUT: list<array<string, mixed>>.
     */
    public function toMetadataList(): array
    {
        $items = [];
        foreach ($this->tools as $tool) {
            $toolType = 'unclassified';
            $impactLevel = 'unknown';

            if ($tool instanceof HasToolMetadataContract) {
                $toolType = $tool->toolType();
                $impactLevel = $tool->impactLevel();
            }

            $isWorkflowCallable = $tool instanceof WorkflowCallableToolContract;

            $items[] = [
                'key'                 => $tool->key(),
                'module'              => $tool->module(),
                'label'               => $tool->label(),
                'description'         => $tool->description(),
                'required_permission' => $tool->requiredPermission(),
                'tool_type'           => $toolType,
                'impact_level'        => $impactLevel,
                'is_workflow_callable' => $isWorkflowCallable,
                'workflow_kind'        => $isWorkflowCallable ? $tool->workflowExecutionKind() : null,
                'workflow_category'    => $isWorkflowCallable ? $tool->workflowCategoryLabel() : null,
                'workflow_fields'      => $isWorkflowCallable ? array_values($tool->workflowFieldsSchema()) : [],
            ];
        }

        return $items;
    }
}
