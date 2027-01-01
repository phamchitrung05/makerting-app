<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Services\Report\ExecutiveSummaryExecutor;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `studio.executive_summary` tổng hợp số liệu báo cáo
 * (`COUNT` / `SUM`) đa module cho Center Agent / Chủ shop theo yêu cầu.
 * =====================================================================
 *
 * Chỉ chạy khi được Agent chủ động gọi (khi chủ shop hỏi về doanh thu,
 * đơn tồn, công nợ, đơn trễ hẹn, số ô chat cần xử lý, job lỗi hoặc chi phí AI).
 * Tuyệt đối không kéo từng dòng dữ liệu qua LLM mà tính toán trực tiếp ở SQL
 * của từng module thông qua `ReportMetricRegistryContract`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - __construct(?ExecutiveSummaryExecutor): inject bộ thực thi báo cáo.
 * - key() / module() / label() / description() / requiredPermission(): metadata tool Studio.
 * - toSdkTool(AgentExecutionContextContract): bọc thành Tool Laravel AI SDK kèm JSON Schema.
 * - execute(array, AgentExecutionContextContract): gọi executor và trả JSON UTF-8.
 * - resolveExecutor(): phân giải `ExecutiveSummaryExecutor` từ Container.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số `domains`, `from`, `to` và `AgentExecutionContextContract`.
 * - OUTPUT: Chuỗi JSON `{ok, range, sections}` cho LLM tổng hợp báo cáo.
 * =====================================================================
 * - toolType() / impactLevel(): hỗ trợ thực thi Tool.
 * - Adapter SDK: __construct() / description() / handle() / schema(): nối SDK với Tool.
 */
class ExecutiveSummaryTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'studio.executive_summary';

    /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $executor. OUTPUT: void. */
    public function __construct(
        protected readonly ?ExecutiveSummaryExecutor $executor = null,
    ) {}

    /** INPUT: không. OUTPUT: string. CHỨC NĂNG: Trả khóa định danh duy nhất `studio.executive_summary`. */
    public function key(): string
    {
        return self::KEY;
    }

    /** INPUT: không. OUTPUT: string. CHỨC NĂNG: Trả slug module sở hữu (`aiagentstudio`). */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /** INPUT: không. OUTPUT: string. CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AI Agent Studio. */
    public function label(): string
    {
        return 'Báo cáo Tổng hợp Đa Module (COUNT/SUM)';
    }

    /** INPUT: không. OUTPUT: string. CHỨC NĂNG: Trả mô tả chi tiết cho Agent hiểu khi nào và cách gọi báo cáo. */
    public function description(): string
    {
        return 'Tính tổng hợp COUNT/SUM nhanh cho chủ shop (chỉ gọi khi chủ shop hỏi): doanh thu, đơn tồn, công nợ, đơn trễ hẹn giao (`order`), ô chat chờ hỗ trợ/chưa đọc theo kênh (`omni_inbox`), job lỗi/chi phí AI (`task_center`), khách hàng (`customer`).';
    }

    /**
     * CHỨC NĂNG: Trả quyền cần có để sử dụng Tool. INPUT: không. OUTPUT: ?string.
     * CHỨC NĂNG: Quyền mức tool để null vì `ExecutiveSummaryExecutor` kiểm tra quyền Spatie
     * chi tiết trên từng `ReportMetricProviderContract`.
     */
    public function requiredPermission(): ?string
    {
        return null;
    }

    /** CHỨC NĂNG: Phân loại tool dùng chung (`generic`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_GENERIC;
    }

    /** CHỨC NĂNG: Mức tác động chỉ đọc (`read`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /** CHỨC NĂNG: Khai báo cách chạy Tool trong Workflow. INPUT: không. OUTPUT: php hoặc ai. */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_AI;
    }

    /** CHỨC NĂNG: Gom nhóm Tool trên Workflow Canvas. INPUT: không. OUTPUT: nhãn tiếng Việt. */
    public function workflowCategoryLabel(): string
    {
        return 'Báo cáo & Tìm kiếm AI';
    }

    /** CHỨC NĂNG: Khai báo trường dùng chung cho Workflow và SDK. INPUT: không. OUTPUT: danh sách schema trường. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'domains', 'type' => 'tags', 'label' => 'Nhóm số liệu (order, omni_inbox, task_center, customer)', 'description' => 'Danh sách domain cần tổng hợp: "order", "omni_inbox", "task_center", "customer" (bỏ trống hoặc ["all"] để lấy tất cả).'],
            ['key' => 'from', 'type' => 'text', 'label' => 'Từ ngày (YYYY-MM-DD)', 'placeholder' => '2026-01-01', 'description' => 'Ngày bắt đầu tùy chọn (YYYY-MM-DD), bỏ trống nếu chủ shop hỏi hiện trạng tổng hợp hiện tại.'],
            ['key' => 'to', 'type' => 'text', 'label' => 'Đến ngày (YYYY-MM-DD)', 'placeholder' => '2026-12-31', 'description' => 'Ngày kết thúc tùy chọn (YYYY-MM-DD), bỏ trống nếu lấy đến hiện tại.'],
        ];
    }

    /**
     * CHỨC NĂNG: Bọc Tool cùng ngữ cảnh thực thi để SDK sử dụng. INPUT: $context. OUTPUT: Tool.
     * CHỨC NĂNG: Tạo wrapper Tool tương thích Laravel AI SDK kèm JSON Schema gọn nhẹ.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $owner, $context. OUTPUT: void. */
            public function __construct(
                protected ExecutiveSummaryTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: Stringable|string. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chuyển tham số SDK và ngữ cảnh sang Tool nghiệp vụ. INPUT: $request. OUTPUT: Stringable|string. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Dựng schema SDK từ trường Workflow và giữ ràng buộc riêng. INPUT: $schema. OUTPUT: array. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi nghiệp vụ và trả kết quả JSON; có thể gọi dịch vụ hoặc ghi dữ liệu theo Tool. INPUT: $args, $context. OUTPUT: string.
     * CHỨC NĂNG: Thực thi yêu cầu tổng hợp số liệu và trả JSON UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $result = $this->resolveExecutor()->execute($args, $context);

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /**
     * CHỨC NĂNG: Phân giải instance `ExecutiveSummaryExecutor` từ DI hoặc Container.
     * INPUT: không. OUTPUT: ExecutiveSummaryExecutor.
     */
    protected function resolveExecutor(): ExecutiveSummaryExecutor
    {
        if ($this->executor !== null) {
            return $this->executor;
        }

        if (app()->bound(ExecutiveSummaryExecutor::class)) {
            return app(ExecutiveSummaryExecutor::class);
        }

        return new ExecutiveSummaryExecutor(app(ReportMetricRegistryContract::class));
    }
}
