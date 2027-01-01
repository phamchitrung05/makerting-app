<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\DTOs\AiWebSearchRequestDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool dùng chung `studio.search_web` cho phép các AI
 * Agent nội bộ (Art Director, Blog, Content Planner, Center Agent...)
 * tra cứu thông tin trên Internet qua `CoreAiWebSearchContract`.
 * =====================================================================
 *
 * Bảo mật & Phân quyền:
 * - Mặc định TẮT trên các Agent trực chat khách hàng (`omni_inbox.sales_consultant`),
 *   chỉ hoạt động trên những Agent được cấp rõ `studio.search_web` trong `enabled_tools_json`.
 * - Không bao giờ ném exception làm gãy lượt chạy của Agent; nếu chưa cấu hình
 *   API Key tìm kiếm, trả JSON `{ok: false, error_code, message}` rõ ràng.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - __construct() / key() / module(): khởi tạo và metadata Tool.
 * - label() / description() / requiredPermission(): hỗ trợ thực thi Tool.
 * - toolType() / impactLevel() / toSdkTool(): hỗ trợ thực thi Tool.
 * - execute() / resolveService() / encodeJson(): hỗ trợ thực thi Tool.
 * - Adapter SDK: __construct() / description() / handle() / schema(): nối SDK với Tool.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Tham số Tool, cấu hình và ngữ cảnh Agent.
 * - OUTPUT: Metadata/schema Workflow và kết quả nghiệp vụ JSON; side effect theo execute.
 * =====================================================================
 */
class SearchWebTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'studio.search_web';

    /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $webSearch. OUTPUT: void. */
    public function __construct(
        protected readonly ?CoreAiWebSearchContract $webSearch = null,
    ) {}

    /** CHỨC NĂNG: Trả mã định danh duy nhất của Tool. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu Tool. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trong Studio. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Tìm kiếm thông tin Web (Serper)';
    }

    /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tìm kiếm bài viết, xu hướng và tài liệu công khai trên Internet theo từ khóa (hỗ trợ lọc riêng 1 tên miền qua site_filter).';
    }

    /** CHỨC NĂNG: Trả quyền cần có để sử dụng Tool. INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return null;
    }

    /** CHỨC NĂNG: Phân loại nghiệp vụ của Tool. INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_INTEGRATION;
    }

    /** CHỨC NĂNG: Khai báo mức tác động của Tool. INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_EXTERNAL;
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
            ['key' => 'query', 'type' => 'text', 'label' => 'Từ khóa tìm kiếm Web', 'required' => true, 'placeholder' => '{{ message }}', 'description' => 'Từ khóa tìm kiếm thông tin trên web (vd: xu hướng màu sắc bao bì Tết, kỹ thuật in tem nhãn decal).'],
            ['key' => 'site_filter', 'type' => 'text', 'label' => 'Giới hạn tên miền', 'placeholder' => 'pinterest.com', 'description' => 'Tên miền muốn giới hạn kết quả (tùy chọn, vd: "pinterest.com", "behance.net").'],
            ['key' => 'limit', 'type' => 'integer', 'label' => 'Số kết quả tối đa (1-15)', 'default' => 6, 'description' => 'Số kết quả tối đa trả về (1..15, mặc định 6).'],
            ['key' => 'country', 'type' => 'text', 'label' => 'Mã quốc gia', 'default' => 'vn', 'description' => 'Mã quốc gia 2 ký tự (mặc định "vn").'],
            ['key' => 'language', 'type' => 'text', 'label' => 'Mã ngôn ngữ', 'default' => 'vi', 'description' => 'Mã ngôn ngữ 2 ký tự (mặc định "vi").'],
        ];
    }

    /** CHỨC NĂNG: Bọc Tool cùng ngữ cảnh thực thi để SDK sử dụng. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $owner, $context. OUTPUT: void. */
            public function __construct(
                protected SearchWebTool $owner,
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
                $props['limit']->min(1)->max(15);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Tìm thông tin Web qua CoreAiWebSearchContract và chuyển lỗi thành JSON.
     * INPUT: $args chứa từ khóa/bộ lọc, $context là ngữ cảnh Agent. OUTPUT: string JSON; gọi dịch vụ tìm kiếm.
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            return $this->encodeJson([
                'ok'         => false,
                'error_code' => 'invalid_query',
                'message'    => 'Tham số query không được để trống.',
            ]);
        }

        $service = $this->resolveService();
        if ($service === null || ! $service->isConfigured()) {
            return $this->encodeJson([
                'ok'         => false,
                'error_code' => 'web_search_unconfigured',
                'message'    => 'Hệ thống chưa cấu hình Serper API Key cho tìm kiếm Web.',
            ]);
        }

        $limit = max(1, min(15, (int) ($args['limit'] ?? 6)));
        $siteFilter = isset($args['site_filter']) && trim((string) $args['site_filter']) !== ''
            ? trim((string) $args['site_filter'])
            : null;
        $country = isset($args['country']) && trim((string) $args['country']) !== ''
            ? strtolower(trim((string) $args['country']))
            : 'vn';
        $language = isset($args['language']) && trim((string) $args['language']) !== ''
            ? strtolower(trim((string) $args['language']))
            : 'vi';

        try {
            $res = $service->searchWeb(new AiWebSearchRequestDto(
                query: $query,
                num: $limit,
                country: $country,
                language: $language,
                siteFilter: $siteFilter,
                module: 'ai_agent_studio',
                operation: self::KEY,
                initiatedBy: $context?->userId(),
            ));

            return $this->encodeJson(array_merge(['ok' => true], $res->toArray()));
        } catch (AiGatewayException $e) {
            return $this->encodeJson([
                'ok'         => false,
                'error_code' => $e->errorCode(),
                'message'    => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            return $this->encodeJson([
                'ok'         => false,
                'error_code' => 'unexpected_error',
                'message'    => 'Lỗi tìm kiếm Web: ' . $e->getMessage(),
            ]);
        }
    }

    /** CHỨC NĂNG: Lấy dịch vụ tìm kiếm đã truyền hoặc từ Container. INPUT: không. OUTPUT: ?CoreAiWebSearchContract. */
    private function resolveService(): ?CoreAiWebSearchContract
    {
        if ($this->webSearch !== null) {
            return $this->webSearch;
        }

        return app()->bound(CoreAiWebSearchContract::class)
            ? app(CoreAiWebSearchContract::class)
            : null;
    }

    /** INPUT: $payload. OUTPUT: string. @param array<string, mixed> $payload */
    private function encodeJson(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
