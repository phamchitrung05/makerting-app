<?php

namespace Modules\VisualStyle\Services\Dna;

use InvalidArgumentException;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\VisualStyle\Ai\Presets\VisualIngredientAnalyzerPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Enums\VisualIngredientCategory;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ giải mã DNA riêng cho từng ngăn chất liệu
 * (`VisualIngredientDnaAnalyzerService`) chạy qua Agent `visual_style.ingredient_analyzer`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ chạy AI, danh mục và dịch vụ cấu hình agent.
 * - supports()          : kiểm tra ngăn chất liệu có được hỗ trợ giải mã DNA riêng không.
 * - analyze()           : dựng payload theo ngăn chất liệu, gọi `VisualDnaVisionRunner`,
 *                         chuẩn hóa kết quả và kiểm tra rỗng `fields`.
 * - ensureAgent()       : tìm hoặc đồng bộ Agent `visual_style.ingredient_analyzer`,
 *                         kế thừa `ai_provider_id`/`ai_model_id` từ `visual_style.dna_analyzer`
 *                         nếu Agent chưa có kết nối.
 * - hasExtractedFields(): kiểm tra sau `normalize()` có ít nhất 1 trường giá trị trong `fields`.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ngăn chất liệu dùng AI và ảnh cần giải mã.
 * - OUTPUT: DNA riêng đã chuẩn hóa hoặc ngoại lệ nếu không thể giải mã.
 * =====================================================================
 */
class VisualIngredientDnaAnalyzerService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI.
     * =====================================================================
     * INPUT : VisualDnaVisionRunner, VisualIngredientDnaSchemaService,
     *         AgentPresetRegistry, AgentPresetSyncService.
     * OUTPUT: void.
     * =====================================================================
     */
    public function __construct(
        private readonly VisualDnaVisionRunner $visionRunner,
        private readonly VisualIngredientDnaSchemaService $schema,
        private readonly AgentPresetRegistry $presetRegistry,
        private readonly AgentPresetSyncService $presetSync,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra ngăn chất liệu có hỗ trợ giải mã DNA riêng hay không.
     * =====================================================================
     * INPUT : ?VisualIngredientCategory $category.
     * OUTPUT: bool (loại ngăn đo trực tiếp, ngăn chưa có danh mục, full_design và null).
     * =====================================================================
     */
    public function supports(?VisualIngredientCategory $category): bool
    {
        if ($category === null || $category === VisualIngredientCategory::FullDesign) {
            return false;
        }

        return $this->schema->supports($category->value) && ! $this->schema->isMeasured($category->value);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Giải mã ảnh mẫu cho một ngăn chất liệu cụ thể và trả về DNA đã chuẩn hóa kèm diagnostics.
     * =====================================================================
     * INPUT : VisualIngredientCategory $category, array{mime: string, data: string} $attachment,
     *         ?array $cropRect, ?int $channelGroupId, ?int $userId.
     * OUTPUT: array{ingredient_dna: array<string, mixed>, diagnostics: array<string, mixed>}.
     * SIDE EFFECT: đồng bộ/tạo Agent `visual_style.ingredient_analyzer` nếu chưa có và gọi Vision AI.
     * EXCEPTION/TRANSACTION: ném `InvalidArgumentException` nếu ngăn không hỗ trợ;
     *                        ném `AiGatewayException` (`truncated_output`) nếu sau `normalize()` không có trường nào trong `fields`.
     * =====================================================================
     *
     * @param  array{mime: string, data: string}  $attachment
     * @param  array<string, mixed>|null  $cropRect
     * @return array{ingredient_dna: array<string, mixed>, diagnostics: array<string, mixed>}
     */
    public function analyze(
        VisualIngredientCategory $category,
        array $attachment,
        ?array $cropRect = null,
        ?int $channelGroupId = null,
        ?int $userId = null,
    ): array {
        if (! $this->supports($category)) {
            throw new InvalidArgumentException("Ngăn chất liệu [{$category->value}] chưa được hỗ trợ giải mã DNA riêng.");
        }

        $catalog = $this->schema->catalog($category->value);
        $outputSchema = $this->schema->schema($category->value);
        $agent = $this->ensureAgent();

        $promptPayload = [
            'task'                => 'analyze_ingredient_dna',
            'ingredient_category' => $category->value,
            'ingredient_label'    => $category->label(),
            'ingredient_focus'    => (string) ($catalog['analysis_focus'] ?? ''),
            'crop_rect'           => $cropRect,
        ];

        $visionResult = $this->visionRunner->run(
            agent: $agent,
            promptPayload: $promptPayload,
            outputSchema: $outputSchema,
            attachment: $attachment,
            operation: 'analyze-ingredient-dna',
            channelGroupId: $channelGroupId,
            userId: $userId,
        );

        $normalized = $this->schema->normalize($category->value, $visionResult['raw']);
        if (! $this->hasExtractedFields($normalized)) {
            throw AiGatewayException::withCode(
                'truncated_output',
                'AI chưa đọc được đặc điểm nào của chất liệu. Hãy cắt sát hơn rồi thử lại.',
            );
        }

        return [
            'ingredient_dna' => $normalized,
            'diagnostics'    => $visionResult['diagnostics'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Bảo đảm Agent `visual_style.ingredient_analyzer` tồn tại và kế thừa kết nối từ `visual_style.dna_analyzer` khi chưa có.
     * =====================================================================
     * INPUT : không.
     * OUTPUT: AiAgent.
     * SIDE EFFECT: tạo bản ghi `ai_agents` mới (nếu chưa có) và cập nhật `ai_provider_id`/`ai_model_id` khi cả hai đang null.
     * =====================================================================
     */
    private function ensureAgent(): AiAgent
    {
        $agent = AiAgent::query()
            ->where('code', VisualIngredientAnalyzerPreset::CODE)
            ->first();

        if ($agent === null) {
            $preset = $this->presetRegistry->get(VisualIngredientAnalyzerPreset::CODE)
                ?? new VisualIngredientAnalyzerPreset();
            $agent = $this->presetSync->syncOne($preset, overwriteCustomized: false);
        }

        if ($agent->ai_provider_id === null && $agent->ai_model_id === null) {
            $source = AiAgent::query()
                ->where('code', VisualStyleDnaAnalyzerPreset::CODE)
                ->first();

            if ($source !== null && ($source->ai_provider_id !== null || $source->ai_model_id !== null)) {
                $agent->forceFill([
                    'ai_provider_id' => $source->ai_provider_id,
                    'ai_model_id'    => $source->ai_model_id,
                ])->save();
                $agent->unsetRelation('provider');
                $agent->unsetRelation('model');
            }
        }

        return $agent;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra kết quả đã chuẩn hóa có ít nhất một trường có dữ liệu trong `fields` hay không.
     * =====================================================================
     * INPUT : array<string, mixed> $normalized.
     * OUTPUT: bool.
     * =====================================================================
     *
     * @param  array<string, mixed>  $normalized
     */
    private function hasExtractedFields(array $normalized): bool
    {
        $fields = $normalized['fields'] ?? null;
        if (! is_array($fields) || $fields === []) {
            return false;
        }

        foreach ($fields as $value) {
            if ($value === null) {
                continue;
            }
            if (is_string($value) && trim($value) === '') {
                continue;
            }
            if (is_array($value) && $value === []) {
                continue;
            }

            return true;
        }

        return false;
    }
}
