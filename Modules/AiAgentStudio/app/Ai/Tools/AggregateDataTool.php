<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Services\GenericTools\AggregateExecutor;
use Modules\AiAgentStudio\Services\GenericTools\DateRangeResolver;
use Modules\AiAgentStudio\Services\GenericTools\FilterValidator;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolConfig;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Generic Tool `studio.aggregate_data` thống kê động
 * (`count`, `sum`, `group_by`) trực tiếp bằng SQL trên các nguồn dữ liệu
 * đã đăng ký `SupportsAggregationContract` & `SupportsTypedFiltersContract`.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - __construct() / key() / module(): khởi tạo và metadata Tool.
 * - label() / description() / requiredPermission(): hỗ trợ thực thi Tool.
 * - toolType() / impactLevel() / toSdkTool(): hỗ trợ thực thi Tool.
 * - execute() / resolveExecutor(): hỗ trợ thực thi Tool.
 * - Adapter SDK: __construct() / description() / handle() / schema(): nối SDK với Tool.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Tham số Tool, cấu hình và ngữ cảnh Agent.
 * - OUTPUT: Metadata/schema Workflow và kết quả nghiệp vụ JSON; side effect theo execute.
 * =====================================================================
 */
class AggregateDataTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'studio.aggregate_data';

    /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $executor. OUTPUT: void. */
    public function __construct(
        protected readonly ?AggregateExecutor $executor = null,
    ) {}

    /** CHỨC NĂNG: Trả khóa định danh duy nhất `studio.aggregate_data`. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu (`aiagentstudio`). INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên Studio UI. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Thống kê dữ liệu động (Aggregate)';
    }

    /** CHỨC NĂNG: Mô tả công dụng cho LLM biết khi nào gọi tool. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tính tổng hợp động (`count`, `sum`) và phân nhóm (`group_by`) trực tiếp bằng SQL trên nguồn dữ liệu đã cấp phép, hỗ trợ bộ lọc có toán tử `eq`, `gt`, `gte`, `lt`, `in`.';
    }

    /** CHỨC NĂNG: Quyền cấp tool để null vì kiểm tra chi tiết theo từng entity. INPUT: không. OUTPUT: ?string. */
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
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /** CHỨC NĂNG: Gom nhóm Tool trên Workflow Canvas. INPUT: không. OUTPUT: nhãn tiếng Việt. */
    public function workflowCategoryLabel(): string
    {
        return 'Dữ liệu & Tri thức';
    }

    /** CHỨC NĂNG: Khai báo trường dùng chung cho Workflow và SDK. INPUT: không. OUTPUT: danh sách schema trường. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'resource', 'type' => 'text', 'label' => 'Nguồn dữ liệu thống kê', 'required' => true, 'placeholder' => 'order', 'description' => 'Mã nguồn dữ liệu cần thống kê (vd: "order", "customer").'],
            ['key' => 'operation', 'type' => 'select', 'label' => 'Phép tính tổng hợp', 'required' => true, 'default' => 'count', 'options' => [['value' => 'count', 'label' => 'Đếm số lượng (count)'], ['value' => 'sum', 'label' => 'Tính tổng (sum)']], 'description' => 'Phép tổng hợp: "count" hoặc "sum".'],
            ['key' => 'field', 'type' => 'text', 'label' => 'Trường tính tổng (khi chọn sum)', 'placeholder' => 'total_amount', 'description' => 'Trường cần tính tổng khi operation="sum" (KHÔNG truyền khi operation="count").'],
            ['key' => 'group_by', 'type' => 'tags', 'label' => 'Trường gom nhóm (tối đa 1)', 'description' => 'Tối đa 1 trường cho phép gom nhóm (tùy chọn, vd: ["status"]).'],
        ];
    }

    /** INPUT: $context. OUTPUT: Tool. CHỨC NĂNG: Bọc Tool tương thích Laravel AI SDK kèm JSON Schema. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $owner, $context. OUTPUT: void. */
            public function __construct(
                protected AggregateDataTool $owner,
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
                $props['field']->nullable();
                $props['filters'] = $schema->array()->description('Danh sách bộ lọc có kiểu [{field, op, value}] với op thuộc eq, gt, gte, lt, in.');

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi nghiệp vụ và trả kết quả JSON; có thể gọi dịch vụ hoặc ghi dữ liệu theo Tool. INPUT: $args, $context. OUTPUT: string.
     * CHỨC NĂNG: Thực thi thống kê động và trả JSON UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        $result = $this->resolveExecutor()->execute($args, $context);

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /** CHỨC NĂNG: Lấy bộ thực thi đã truyền hoặc phân giải từ Container. INPUT: không. OUTPUT: AggregateExecutor. */
    protected function resolveExecutor(): AggregateExecutor
    {
        if ($this->executor !== null) {
            return $this->executor;
        }

        if (app()->bound(AggregateExecutor::class)) {
            return app(AggregateExecutor::class);
        }

        $config = new GenericToolConfig();

        return new AggregateExecutor(
            app(QueryableEntityRegistryContract::class),
            new FilterValidator($config, new DateRangeResolver()),
            $config,
        );
    }
}
