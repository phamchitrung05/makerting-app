<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\Core\Contracts\HasWorkflowNodeDefinitionContract;
use Modules\Core\Contracts\WorkflowNodeExecutorContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lớp cơ sở trừu tượng cho các bộ thực thi Node của
 * `AiWorkflow`, gom sẵn mặc định của `HasWorkflowNodeDefinitionContract`
 * để việc viết Node mới ngắn gọn, không lặp boilerplate.
 * =====================================================================
 */
abstract class AbstractWorkflowNodeExecutor implements HasWorkflowNodeDefinitionContract, WorkflowNodeExecutorContract
{
    public function label(): string
    {
        return $this->builtinEnum()?->label() ?? $this->type();
    }

    public function category(): string
    {
        return $this->builtinEnum()?->category() ?? self::CATEGORY_ACTION;
    }

    public function description(): string
    {
        return $this->builtinEnum()?->description() ?? '';
    }

    public function icon(): string
    {
        return $this->builtinEnum()?->icon() ?? 'tabler-box';
    }

    public function color(): string
    {
        return $this->builtinEnum()?->color() ?? 'primary';
    }

    public function pausesExecution(array $data = []): bool
    {
        return false;
    }

    public function allowedSourceHandles(array $data = []): array
    {
        return $this->builtinEnum()?->defaultSourceHandles() ?? ['out'];
    }

    public function defaultData(): array
    {
        return [];
    }

    public function configSchema(): array
    {
        return [];
    }

    public function validateData(array $data, bool $strict): array
    {
        return [];
    }

    protected function builtinEnum(): ?WorkflowNodeType
    {
        return WorkflowNodeType::tryFrom($this->type());
    }
}
