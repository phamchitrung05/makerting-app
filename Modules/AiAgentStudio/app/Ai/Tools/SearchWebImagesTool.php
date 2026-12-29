<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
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
 */
class SearchWebImagesTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.search_web_images';

    public function __construct(
        protected readonly ?CoreAiWebSearchContract $webSearch = null,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'aiagentstudio';
    }

    public function label(): string
    {
        return 'Tìm kiếm Hình ảnh & Thị giác Lens (Serper)';
    }

    public function description(): string
    {
        return 'Tìm kiếm hình ảnh thiết kế/chất liệu trên Pinterest & Web theo từ khóa (mode="keyword") hoặc tìm ảnh tương tự từ 1 URL ảnh công khai qua Google Lens (mode="visual_lens").';
    }

    public function requiredPermission(): ?string
    {
        return null;
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_INTEGRATION;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_EXTERNAL;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected SearchWebImagesTool $owner,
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
                    'mode' => $schema->string()
                        ->enum(['keyword', 'visual_lens'])
                        ->description('Chế độ tìm ảnh: "keyword" (tìm theo từ khóa, mặc định) hoặc "visual_lens" (quét thị giác tìm ảnh tương tự từ reference_image_url).'),
                    'query' => $schema->string()
                        ->description('Từ khóa tìm ảnh (bắt buộc khi mode="keyword", hoặc dùng làm gợi ý phụ khi mode="visual_lens").'),
                    'reference_image_url' => $schema->string()
                        ->description('URL ảnh công khai http/https (vd https://i.pinimg.com/...) dùng để tìm ảnh tương tự khi mode="visual_lens".'),
                    'site_filter' => $schema->string()
                        ->description('Giới hạn domain khi mode="keyword" (vd: "pinterest.com", "behance.net", "dribbble.com").'),
                    'exclude_terms' => $schema->array()
                        ->items($schema->string())
                        ->description('Danh sách từ khóa muốn loại trừ khi mode="keyword" (vd: ["mockup", "bottle", "3d"]).'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max(30)
                        ->description('Số lượng ảnh tối đa trả về (1..30, mặc định 12).'),
                ];
            }
        };
    }

    /**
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

    private function resolveService(): ?CoreAiWebSearchContract
    {
        if ($this->webSearch !== null) {
            return $this->webSearch;
        }

        return app()->bound(CoreAiWebSearchContract::class)
            ? app(CoreAiWebSearchContract::class)
            : null;
    }

    /** @param array<string, mixed> $payload */
    private function encodeJson(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
