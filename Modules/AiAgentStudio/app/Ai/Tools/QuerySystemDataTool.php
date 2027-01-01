<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Services\Query\StudioDataQueryExecutor;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Meta-Tool `studio.query_data` thống nhất việc đọc &
 * tra cứu dữ liệu đa module cho AI Agent theo mô hình chọn trường kiểu GraphQL.
 * =====================================================================
 *
 * Thay thế hàng loạt cặp Tool chỉ đọc (`Search*` + `Get*Detail`) ở từng module.
 * Chỉ cần 1 Tool duy nhất, AI Agent truyền `entity` (thuộc danh sách được
 * cấp phép trong `allowed_query_entities`), `fields`, `filters`, `includes`
 * và `id`/`code`/`keyword` để đọc cả danh sách lẫn chi tiết trong 1 lần gọi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - __construct(?StudioDataQueryExecutor)   : inject bộ thực thi truy vấn dữ liệu.
 * - key() / module() / label() / description() / requiredPermission(): metadata tool Studio.
 * - toSdkTool(AgentExecutionContextContract): bọc thành Tool tương thích Laravel AI SDK kèm JSON Schema.
 * - execute(array, ?AgentExecutionContextContract): kiểm tra ngữ cảnh và ủy quyền `StudioDataQueryExecutor`.
 * - resolveExecutor() / encodeJson()        : lấy executor từ Container và mã hóa JSON UTF-8 an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số truy vấn (`entity`, `id`, `code`, `keyword`, `filters_json`, `fields`, `includes`, `sort`, `limit`) + context.
 * - OUTPUT: Chuỗi JSON `{ok, entity, count, fields, includes, items}` hoặc `{ok: false, error, message}`.
 * =====================================================================
 * - toolType() / impactLevel(): hỗ trợ thực thi Tool.
 * - Adapter SDK: __construct() / description() / handle() / schema(): nối SDK với Tool.
 */
class QuerySystemDataTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'studio.query_data';

    /**
     * CHỨC NĂNG: Khởi tạo Meta-Tool với `StudioDataQueryExecutor` tùy chọn.
     * INPUT: ?StudioDataQueryExecutor $executor. OUTPUT: void.
     */
    public function __construct(
        protected readonly ?StudioDataQueryExecutor $executor = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của Meta-Tool.
     * INPUT: không. OUTPUT: string ('studio.query_data').
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả về slug module sở hữu tool.
     * INPUT: không. OUTPUT: string ('aiagentstudio').
     */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt hiển thị trên giao diện AiAgentStudio.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Tra cứu dữ liệu hệ thống (Universal Query)';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả chức năng giúp LLM hiểu cách sử dụng `studio.query_data`.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tra cứu danh sách hoặc chi tiết bản ghi từ các nguồn dữ liệu hệ thống đã cấp phép cho Agent (hỗ trợ chọn trường fields, lọc filters, nạp quan hệ includes trong 1 lần gọi).';
    }

    /**
     * CHỨC NĂNG: Trả về quyền cấp tool (null vì phân quyền chi tiết được `StudioDataQueryExecutor` kiểm tra theo từng `entity`).
     * INPUT: không. OUTPUT: ?string.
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
            ['key' => 'entity', 'type' => 'text', 'label' => 'Nguồn dữ liệu (Entity)', 'required' => true, 'placeholder' => 'product', 'description' => 'Tên nguồn dữ liệu được phép tra cứu (xem phần "Danh mục dữ liệu có thể tra cứu" trong hướng dẫn hệ thống, vd: product, order, customer).'],
            ['key' => 'id', 'type' => 'integer', 'label' => 'ID bản ghi (lấy chi tiết)', 'placeholder' => '{{ slots.product_id }}', 'description' => 'ID số nguyên dương CHỈ truyền khi muốn lấy chi tiết đúng 1 bản ghi cụ thể. BẮT BUỘC để null hoặc 0 khi đang tìm danh sách theo keyword hoặc filters_json (tuyệt đối không tự điền 1 hay ID của phòng đang chat).'],
            ['key' => 'code', 'type' => 'text', 'label' => 'Mã định danh / SKU / Mã đơn', 'placeholder' => '{{ slots.sku }}', 'description' => 'Mã định danh/SKU/order_code/slug nếu muốn tra cứu chính xác theo mã.'],
            ['key' => 'keyword', 'type' => 'text', 'label' => 'Từ khóa tìm kiếm', 'placeholder' => '{{ slots.keyword }}', 'description' => 'Từ khóa tìm kiếm (tên, mô tả, mã đơn, SĐT...). Để null hoặc chuỗi rỗng nếu không lọc theo từ khóa.'],
            ['key' => 'filters_json', 'type' => 'json', 'label' => 'Bộ lọc JSON (key-value)', 'placeholder' => '{"status":"active"}', 'description' => 'Chuỗi JSON key-value bộ lọc tùy chọn theo danh sách filters của entity (vd: {"status":"active"}).'],
            ['key' => 'fields', 'type' => 'tags', 'label' => 'Danh sách cột cần lấy', 'description' => 'Danh sách các trường muốn lấy (bỏ trống để lấy bộ trường mặc định; thêm trường chi tiết khi cần đọc sâu).'],
            ['key' => 'includes', 'type' => 'tags', 'label' => 'Quan hệ nạp kèm (includes)', 'description' => 'Danh sách quan hệ đính kèm muốn nạp thêm nếu entity hỗ trợ (vd: ["variants"], ["items"]).'],
            ['key' => 'sort', 'type' => 'text', 'label' => 'Sắp xếp (vd: -id)', 'description' => 'Tên cột sắp xếp trong danh sách sorts hợp lệ; thêm tiền tố "-" để sắp xếp giảm dần.'],
            ['key' => 'cursor', 'type' => 'text', 'label' => 'Con trỏ phân trang (cursor)', 'description' => 'Cursor phân trang trả về từ next_cursor của lượt trước (nếu entity hỗ trợ).'],
            ['key' => 'limit', 'type' => 'integer', 'label' => 'Giới hạn số dòng', 'default' => 10, 'description' => 'Số bản ghi tối đa trả về khi tìm danh sách (chế độ cũ tối đa 20; chế độ filters có kiểu theo trần entity/config).'],
        ];
    }

    /**
     * CHỨC NĂNG: Bọc Tool tương thích Laravel AI SDK kèm JSON Schema tham số đầu vào.
     * INPUT: AgentExecutionContextContract $context. OUTPUT: Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $owner, $context. OUTPUT: void. */
            public function __construct(
                protected QuerySystemDataTool $owner,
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
                $props['id']->min(0)->nullable();
                $props['keyword']->nullable();
                $props['filters_json']->nullable();
                $props['filters'] = $schema->array()->description('Bộ lọc có kiểu [{field, op, value}] với op thuộc eq, gt, gte, lt, in (dành cho entity hỗ trợ SupportsTypedFiltersContract).');
                $props['cursor']->nullable();
                $props['limit']->min(1)->max((int) config('aiagentstudio.generic_tools.max_limit', 100));

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Kiểm tra ngữ cảnh thực thi và ủy quyền `StudioDataQueryExecutor` chạy truy vấn an toàn.
     * INPUT: array<string, mixed> $args, ?AgentExecutionContextContract $context.
     * OUTPUT: string JSON kết quả hoặc thông báo lỗi thiếu ngữ cảnh.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        if ($context === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'missing_context',
                'message' => 'Thiếu AgentExecutionContext để xác thực nguồn dữ liệu và quyền.',
            ]);
        }

        $result = $this->resolveExecutor()->execute($args, $context);

        return $this->encodeJson($result);
    }

    /**
     * CHỨC NĂNG: Lấy instance `StudioDataQueryExecutor` từ thuộc tính đã inject hoặc Service Container.
     * INPUT: không. OUTPUT: StudioDataQueryExecutor.
     */
    protected function resolveExecutor(): StudioDataQueryExecutor
    {
        if ($this->executor !== null) {
            return $this->executor;
        }

        if (app()->bound(StudioDataQueryExecutor::class)) {
            return app(StudioDataQueryExecutor::class);
        }

        return new StudioDataQueryExecutor(app(QueryableEntityRegistryContract::class));
    }

    /**
     * CHỨC NĂNG: Mã hóa mảng payload sang JSON UTF-8 không escape dấu `/` và tiếng Việt.
     * INPUT: array<string, mixed> $payload. OUTPUT: string.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
