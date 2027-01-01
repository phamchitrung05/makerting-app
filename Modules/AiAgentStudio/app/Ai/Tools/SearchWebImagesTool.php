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
use Modules\CoreAi\DTOs\AiImageSearchRequestDto;
use Modules\CoreAi\DTOs\AiVisualLensRequestDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool dùng chung `studio.search_web_images` cho phép
 * các AI Agent nội bộ tìm kiếm hình ảnh tham khảo / chất liệu thiết kế
 * trên Pinterest, Behance, Dribbble, Web... qua 2 chế độ:
 * - `keyword`: tìm ảnh theo từ khóa chủ đề + `site_filter` + `exclude_terms`.
 * - `visual_lens`: tìm ảnh tương tự bằng thị giác (Google Lens) từ URL ảnh
 *   công khai (vd `https://i.pinimg.com/...`).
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
class SearchWebImagesTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'studio.search_web_images';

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
        return 'Tìm kiếm Hình ảnh & Thị giác Lens (Serper)';
    }

    /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tìm kiếm hình ảnh thiết kế/chất liệu trên Pinterest & Web theo từ khóa (mode="keyword") hoặc tìm ảnh tương tự từ 1 URL ảnh công khai qua Google Lens (mode="visual_lens").';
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
            ['key' => 'mode', 'type' => 'select', 'label' => 'Chế độ tìm ảnh', 'default' => 'keyword', 'options' => [['value' => 'keyword', 'label' => 'Theo từ khóa (Keyword)'], ['value' => 'visual_lens', 'label' => 'Tìm ảnh tương tự (Google Lens)']], 'description' => 'Chế độ tìm ảnh: "keyword" (tìm theo từ khóa, mặc định) hoặc "visual_lens" (quét thị giác tìm ảnh tương tự từ reference_image_url).'],
            ['key' => 'query', 'type' => 'text', 'label' => 'Từ khóa tìm ảnh', 'placeholder' => '{{ slots.style_keyword }}', 'description' => 'Từ khóa tìm ảnh (bắt buộc khi mode="keyword", hoặc dùng làm gợi ý phụ khi mode="visual_lens").'],
            ['key' => 'reference_image_url', 'type' => 'text', 'label' => 'URL ảnh mẫu công khai (cho Google Lens)', 'placeholder' => 'https://...', 'description' => 'URL ảnh công khai http/https (vd https://i.pinimg.com/...) dùng để tìm ảnh tương tự khi mode="visual_lens".'],
            ['key' => 'site_filter', 'type' => 'text', 'label' => 'Giới hạn tên miền', 'placeholder' => 'pinterest.com', 'description' => 'Giới hạn domain khi mode="keyword" (vd: "pinterest.com", "behance.net", "dribbble.com").'],
            ['key' => 'exclude_terms', 'type' => 'tags', 'label' => 'Từ khóa loại trừ', 'description' => 'Danh sách từ khóa muốn loại trừ khi mode="keyword" (vd: ["mockup", "bottle", "3d"]).'],
            ['key' => 'limit', 'type' => 'integer', 'label' => 'Số lượng ảnh (1-30)', 'default' => 12, 'description' => 'Số lượng ảnh tối đa trả về (1..30, mặc định 12).'],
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
                protected SearchWebImagesTool $owner,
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
                $props['limit']->min(1)->max(30);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Tìm ảnh theo từ khóa hoặc Google Lens qua CoreAiWebSearchContract.
     * INPUT: $args chứa chế độ/từ khóa/ảnh mẫu, $context là ngữ cảnh Agent. OUTPUT: string JSON; gọi dịch vụ tìm kiếm.
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        $service = $this->resolveService();
        if ($service === null || ! $service->isConfigured()) {
            return $this->encodeJson([
                'ok'         => false,
                'error_code' => 'web_search_unconfigured',
                'message'    => 'Hệ thống chưa cấu hình Serper API Key cho tìm kiếm Hình ảnh.',
            ]);
        }

        $mode = strtolower(trim((string) ($args['mode'] ?? 'keyword')));
        $limit = max(1, min(30, (int) ($args['limit'] ?? 12)));
        $query = trim((string) ($args['query'] ?? ''));

        try {
            if ($mode === 'visual_lens') {
                $refUrl = trim((string) ($args['reference_image_url'] ?? ''));
                if ($refUrl === '') {
                    return $this->encodeJson([
                        'ok'         => false,
                        'error_code' => 'missing_reference_image_url',
                        'message'    => 'Chế độ visual_lens yêu cầu truyền reference_image_url hợp lệ.',
                    ]);
                }

                $res = $service->searchVisualLens(new AiVisualLensRequestDto(
                    imageUrl: $refUrl,
                    num: $limit,
                    queryHint: $query !== '' ? $query : null,
                    module: 'ai_agent_studio',
                    operation: self::KEY . ':lens',
                    initiatedBy: $context?->userId(),
                ));

                return $this->encodeJson(array_merge(['ok' => true, 'mode' => 'visual_lens'], $res->toArray()));
            }

            if ($query === '') {
                return $this->encodeJson([
                    'ok'         => false,
                    'error_code' => 'invalid_query',
                    'message'    => 'Chế độ keyword yêu cầu tham số query không được để trống.',
                ]);
            }

            $siteFilter = isset($args['site_filter']) && trim((string) $args['site_filter']) !== ''
                ? trim((string) $args['site_filter'])
                : null;
            $rawExcludes = is_array($args['exclude_terms'] ?? null) ? $args['exclude_terms'] : [];
            $excludeTerms = array_values(array_filter(
                array_map(static fn ($t): string => trim((string) $t), $rawExcludes),
                static fn (string $t): bool => $t !== '',
            ));

            $res = $service->searchImages(new AiImageSearchRequestDto(
                query: $query,
                num: $limit,
                siteFilter: $siteFilter,
                excludeTerms: $excludeTerms,
                module: 'ai_agent_studio',
                operation: self::KEY . ':keyword',
                initiatedBy: $context?->userId(),
            ));

            return $this->encodeJson(array_merge(['ok' => true, 'mode' => 'keyword'], $res->toArray()));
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
                'message'    => 'Lỗi tìm kiếm Hình ảnh: ' . $e->getMessage(),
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
