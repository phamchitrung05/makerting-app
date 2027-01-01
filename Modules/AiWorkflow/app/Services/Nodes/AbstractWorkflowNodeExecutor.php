<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\Core\Contracts\WorkflowNodeContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lớp cơ sở trừu tượng cho các bộ thực thi Node của
 * `AiWorkflow`, gom sẵn mặc định của `HasWorkflowNodeDefinitionContract`
 * để việc viết Node mới ngắn gọn, không lặp boilerplate.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveGroupKeyFromCategory(), groupKey(), label(), category().
 * - description(), icon(), color(), pausesExecution().
 * - allowedSourceHandles(), defaultData(), configSchema(), validateData().
 * - builtinEnum(), shouldPropagateTransientAiError().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
abstract class AbstractWorkflowNodeExecutor implements WorkflowNodeContract
{
    /** INPUT: Danh mục node. OUTPUT: Nhóm chuẩn, kể cả plugin dùng contract cũ. */
    public static function resolveGroupKeyFromCategory(string $category): string
    {
        return match ($category) {
            self::CATEGORY_TRIGGER => WorkflowNodeContract::GROUP_TRIGGER,
            self::CATEGORY_AI => WorkflowNodeContract::GROUP_AI,
            self::CATEGORY_FLOW, self::CATEGORY_HANDOFF => WorkflowNodeContract::GROUP_FLOW_PAUSE,
            default => WorkflowNodeContract::GROUP_PHP_LOGIC,
        };
    }

    /** INPUT: Không có. OUTPUT: Nhóm từ enum hoặc danh mục của plugin. */
    public function groupKey(): string
    {
        return $this->builtinEnum()?->groupKey() ?? self::resolveGroupKeyFromCategory($this->category());
    }

    /** INPUT: Không có. OUTPUT: Nhãn tiếng Việt của loại node. */
    public function label(): string
    {
        return $this->builtinEnum()?->label() ?? $this->type();
    }

    /** INPUT: Không có. OUTPUT: Danh mục hiển thị trên Canvas. */
    public function category(): string
    {
        return $this->builtinEnum()?->category() ?? self::CATEGORY_ACTION;
    }

    /** INPUT: Không có. OUTPUT: Mô tả chức năng node trên Canvas. */
    public function description(): string
    {
        return $this->builtinEnum()?->description() ?? '';
    }

    /** INPUT: Không có. OUTPUT: Tên icon Tabler của node. */
    public function icon(): string
    {
        return $this->builtinEnum()?->icon() ?? 'tabler-box';
    }

    /** INPUT: Không có. OUTPUT: Màu chủ đề của node. */
    public function color(): string
    {
        return $this->builtinEnum()?->color() ?? 'primary';
    }

    /** INPUT: Cấu hình node. OUTPUT: Có neo chờ theo cấu hình hiện tại hay không. */
    public function pausesExecution(array $data = []): bool
    {
        return false;
    }

    /** INPUT: Cấu hình node. OUTPUT: Các cổng nguồn được phép nối. */
    public function allowedSourceHandles(array $data = []): array
    {
        return $this->builtinEnum()?->defaultSourceHandles() ?? ['out'];
    }

    /** INPUT: Không có. OUTPUT: Cấu hình mặc định để tạo node mới. */
    public function defaultData(): array
    {
        return [];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [];
    }

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Danh sách lỗi cấu hình. */
    public function validateData(array $data, bool $strict): array
    {
        return [];
    }

    /** INPUT: Mã type của executor. OUTPUT: Enum lõi tương ứng hoặc null cho plugin. */
    protected function builtinEnum(): ?WorkflowNodeType
    {
        return WorkflowNodeType::tryFrom($this->type());
    }

    /**
     * CHỨC NĂNG: Cho phép lỗi AI tạm thời (`provider_error`/`timeout`/`rate_limit`/`network`)
     * truyền ngược lên `WorkflowGraphRunner` → `ProcessInboundDebounceJob` để queue tự retry
     * trên luồng chat thật (`live`), thay vì bị nuốt và chốt chết Workflow.
     * INPUT: Ngoại lệ và chế độ chạy. OUTPUT: Có ném lại lỗi AI tạm thời cho Queue hay không.
     */
    protected function shouldPropagateTransientAiError(Throwable $e, WorkflowDispatchInputDto $input): bool
    {
        return ! $input->isSandbox
            && ! $input->isShadow
            && $input->triggerType !== 'timeout'
            && $e instanceof AiGatewayException
            && $e->isTransient();
    }
}
