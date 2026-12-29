<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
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
 */
class SearchWebTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.search_web';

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
        return 'Tìm kiếm thông tin Web (Serper)';
    }

    public function description(): string
    {
        return 'Tìm kiếm bài viết, xu hướng và tài liệu công khai trên Internet theo từ khóa (hỗ trợ lọc riêng 1 tên miền qua site_filter).';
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
                protected SearchWebTool $owner,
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
                    'query' => $schema->string()
                        ->required()
                        ->description('Từ khóa tìm kiếm thông tin trên web (vd: xu hướng màu sắc bao bì Tết, kỹ thuật in tem nhãn decal).'),
                    'site_filter' => $schema->string()
                        ->description('Tên miền muốn giới hạn kết quả (tùy chọn, vd: "pinterest.com", "behance.net").'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max(15)
                        ->description('Số kết quả tối đa trả về (1..15, mặc định 6).'),
                    'country' => $schema->string()
                        ->description('Mã quốc gia 2 ký tự (mặc định "vn").'),
                    'language' => $schema->string()
                        ->description('Mã ngôn ngữ 2 ký tự (mặc định "vi").'),
                ];
            }
        };
    }

    /**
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
