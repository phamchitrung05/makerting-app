<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolConfig;
use Modules\AiAgentStudio\Services\GenericTools\ResourceCatalogService;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Generic Tool `studio.describe_resource` trả schema chi
 * tiết (fields, types, unit, filter_ops, aggregate_ops, group_by, giới hạn)
 * của 1 nguồn dữ liệu đã lọc theo quyền người gọi.
 * =====================================================================
 */
class DescribeResourceTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.describe_resource';

    public function __construct(
        protected readonly ?ResourceCatalogService $catalog = null,
    ) {}

    /** CHỨC NĂNG: Trả khóa định danh duy nhất `studio.describe_resource`. INPUT: không. OUTPUT: string. */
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
        return 'Xem schema nguồn dữ liệu';
    }

    /** CHỨC NĂNG: Mô tả công dụng cho LLM biết khi nào gọi tool. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Xem schema chi tiết của 1 nguồn dữ liệu được phép truy cập (các trường, kiểu dữ liệu, đơn vị, toán tử op hợp lệ, phép tổng hợp và giới hạn phân trang).';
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
                protected DescribeResourceTool $owner,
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
                        ->description('Mã nguồn dữ liệu cần xem schema (vd: "order", "order_management", "customer").'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi lấy schema nguồn dữ liệu đã lọc theo quyền và trả JSON UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        $result = $this->resolveCatalog()->describeResource($args, $context);

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    protected function resolveCatalog(): ResourceCatalogService
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }

        if (app()->bound(ResourceCatalogService::class)) {
            return app(ResourceCatalogService::class);
        }

        return new ResourceCatalogService(
            app(QueryableEntityRegistryContract::class),
            new GenericToolConfig(),
        );
    }
}
