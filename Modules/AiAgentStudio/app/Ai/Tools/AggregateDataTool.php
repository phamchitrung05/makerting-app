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
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Generic Tool `studio.aggregate_data` thống kê động
 * (`count`, `sum`, `group_by`) trực tiếp bằng SQL trên các nguồn dữ liệu
 * đã đăng ký `SupportsAggregationContract` & `SupportsTypedFiltersContract`.
 * =====================================================================
 */
class AggregateDataTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.aggregate_data';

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

    /** CHỨC NĂNG: Bọc Tool tương thích Laravel AI SDK kèm JSON Schema. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected AggregateDataTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'resource' => $schema->string()
                        ->required()
                        ->description('Mã nguồn dữ liệu cần thống kê (vd: "order", "customer").'),
                    'operation' => $schema->string()
                        ->required()
                        ->description('Phép tổng hợp: "count" hoặc "sum".'),
                    'field' => $schema->string()
                        ->nullable()
                        ->description('Trường cần tính tổng khi operation="sum" (KHÔNG truyền khi operation="count").'),
                    'filters' => $schema->array()
                        ->description('Danh sách bộ lọc có kiểu [{field, op, value}] với op thuộc eq, gt, gte, lt, in.'),
                    'group_by' => $schema->array()
                        ->items($schema->string())
                        ->description('Tối đa 1 trường cho phép gom nhóm (tùy chọn, vd: ["status"]).'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi thống kê động và trả JSON UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        $result = $this->resolveExecutor()->execute($args, $context);

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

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
