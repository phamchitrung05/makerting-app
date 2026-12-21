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
 * CHỨC NĂNG FILE: Generic Tool `studio.list_resources` liệt kê các nguồn
 * dữ liệu mà Agent + người dùng hiện tại được phép truy cập.
 * =====================================================================
 */
class ListResourcesTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.list_resources';

    public function __construct(
        protected readonly ?ResourceCatalogService $catalog = null,
    ) {}

    /** CHỨC NĂNG: Trả khóa định danh duy nhất `studio.list_resources`. INPUT: không. OUTPUT: string. */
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
        return 'Liệt kê nguồn dữ liệu khả dụng';
    }

    /** CHỨC NĂNG: Mô tả công dụng cho LLM biết khi nào gọi tool. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Liệt kê các nguồn dữ liệu (resource/entity) mà Agent hiện tại được phép truy cập kèm các phép toán hỗ trợ (`query`, `count`, `sum`). Chỉ trả metadata đúng phạm vi quyền.';
    }

    /** CHỨC NĂNG: Quyền cấp tool để null vì lọc chi tiết theo từng entity. INPUT: không. OUTPUT: ?string. */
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
                protected ListResourcesTool $owner,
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
                    'keyword' => $schema->string()
                        ->nullable()
                        ->description('Từ khóa lọc tên hoặc mô tả nguồn dữ liệu (tùy chọn, vd: "đơn hàng", "khách").'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max((int) config('aiagentstudio.generic_tools.max_limit', 100))
                        ->description('Số nguồn dữ liệu tối đa trả về.'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi liệt kê nguồn dữ liệu đúng phạm vi quyền và trả JSON UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        $result = $this->resolveCatalog()->listResources($args, $context);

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
