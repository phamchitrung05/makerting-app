<?php

namespace Modules\VisualStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\Services\Governance\VisualStyleAutoSelectPolicyService;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Support\VisualStyleToolPayloadHelper;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `visual_style.search` — Tìm kiếm & xếp hạng
 * Top 3 Visual Style theo 3 kiểu (`text` / `image` / `hybrid`) cho
 * Agent Thiết kế (`visual_style.art_director`) và các Agent cộng tác.
 * =====================================================================
 *
 * Thuộc `Modules/VisualStyle` (Tầng 2), implement `StudioToolContract` +
 * `HasToolMetadataContract` (`TYPE_SPECIFIC`, `IMPACT_READ`, quyền `visual.style.view`).
 * - Nhận brief, ảnh tham khảo (`query_reference_id`), loại thiết kế & ràng buộc in.
 * - Tự vô hiệu tiêu chí ảnh mẫu đã bị khách ghi đè, khử trùng họ ảnh.
 * - Trả tối đa 3 ứng viên + lý do & phần cần chỉnh, hoặc `no_match` / `needs_clarification`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata Tool.
 * - toolType() / impactLevel(): phân loại `specific` + `read`.
 * - toSdkTool() / executeSearch(): thực thi tìm kiếm qua `VisualStyleMatchService`.
 * =====================================================================
 */
class SearchVisualStyleTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'visual_style.search';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'visualstyle';
    }

    public function label(): string
    {
        return 'Tìm kiếm Visual Style 3 kiểu (Top 3 RRF)';
    }

    public function description(): string
    {
        return 'Tìm kiếm và xếp hạng tối đa Top 3 Visual Style phù hợp nhất từ thư viện theo mô tả văn bản, ảnh tham khảo (query_reference_id) hoặc kết hợp cả hai. Tự động vô hiệu tiêu chí ảnh mẫu đã bị khách ghi đè, khử trùng họ ảnh và trả về quyết định an toàn (matched / no_match / needs_clarification kèm câu hỏi làm rõ).';
    }

    public function requiredPermission(): ?string
    {
        return 'visual.style.view';
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected SearchVisualStyleTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeSearch($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'query_text' => $schema->string()
                        ->description('Yêu cầu / brief thiết kế bằng tiếng Việt hoặc tiếng Anh của khách (vd: "kiểu chữ và nét vẽ như ảnh nhãn dâu, đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4x7cm").'),
                    'query_reference_id' => $schema->integer()
                        ->min(1)
                        ->description('ID ảnh tham khảo trong bảng visual_references nếu khách gửi ảnh mẫu.'),
                    'design_type' => $schema->string()
                        ->description('Loại thiết kế mục tiêu: print_label, logo, cup_screen_print, illustration, packaging_menu hoặc product_photo.'),
                    'case_id' => $schema->string()
                        ->description('Mã hồ sơ / mã hội thoại để lưu vết audit truy vấn vào visual_matches.'),
                    'overrides_json' => $schema->string()
                        ->description('Chuỗi JSON tùy chọn ghi đè tường minh (vd: {"background":"#F5EBD2","remove_character":true}).'),
                    'print_profile_json' => $schema->string()
                        ->description('Chuỗi JSON ràng buộc kỹ thuật in (vd: {"width_mm":40,"height_mm":70,"max_colors":1}).'),
                    'top_k' => $schema->integer()
                        ->min(1)
                        ->max(3)
                        ->description('Số lượng ứng viên tối đa trả về (1 đến 3, mặc định 3).'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Gọi `VisualStyleMatchService::match()` và trả JSON gọn cho LLM Agent.
     * INPUT : array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON. SIDE EFFECT: Ghi audit vào `visual_matches`.
     *
     * @param  array<string, mixed>  $args
     */
    public function executeSearch(array $args, AgentExecutionContextContract $context): string
    {
        $overrides = VisualStyleToolPayloadHelper::decodeJsonObject($args['overrides_json'] ?? ($args['overrides'] ?? null));
        $printProfile = VisualStyleToolPayloadHelper::decodeJsonObject($args['print_profile_json'] ?? ($args['print_profile'] ?? null));

        $dto = VisualStyleMatchRequestDto::fromArray([
            'case_id'            => $args['case_id'] ?? null,
            'query_text'         => $args['query_text'] ?? null,
            'query_reference_id' => $args['query_reference_id'] ?? null,
            'design_type'        => $args['design_type'] ?? null,
            'overrides'          => $overrides,
            'print_profile'      => $printProfile,
            'top_k'              => $args['top_k'] ?? 3,
            'persist'            => true,
        ], $context->userId());

        /** @var VisualStyleMatchService $matcher */
        $matcher = app(VisualStyleMatchService::class);
        $result = $matcher->match($dto);

        $agentCode = trim((string) ($args['agent_code'] ?? $context->variable('agent_code', VisualStyleArtDirectorPreset::CODE)));
        if ($agentCode === '') {
            $agentCode = VisualStyleArtDirectorPreset::CODE;
        }

        /** @var VisualStyleAutoSelectPolicyService $policyService */
        $policyService = app(VisualStyleAutoSelectPolicyService::class);
        $autoSelect = $policyService->evaluateAutoSelect($agentCode, $result);

        /** @var VisualIngredientMatcherService $ingredientMatcher */
        $ingredientMatcher = app(VisualIngredientMatcherService::class);
        $matchedIngredients = $ingredientMatcher->matchForBrief($dto->queryText, $result->parsedBrief, 4);

        return (string) json_encode(
            array_merge(
                ['ok' => true],
                $result->toArray(),
                [
                    'auto_select'         => $autoSelect,
                    'matched_ingredients' => $matchedIngredients,
                ],
            ),
            JSON_UNESCAPED_UNICODE,
        );
    }
}
