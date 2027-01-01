<?php

namespace Modules\VisualStyle\Services\Dna;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleDetector;
use Modules\VisualStyle\Services\Imaging\VisualReferenceImageProcessor;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ giải mã Vision AI **8 DNA V2** (`VisualStyleV2AnalyzerService`):
 * Bảng màu được đo trước khi vào dịch vụ này. Ngăn có DNA riêng gọi `VisualIngredientDnaAnalyzerService` + cầu nối
 * `VisualIngredientDnaBridge`; ngăn còn lại chạy qua `visual_style.dna_analyzer`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - analyzeAttachmentV2(): giải mã ảnh theo nhánh DNA riêng hoặc 8 DNA V2 cũ + bảng màu Python.
 * - analyzeReferenceV2(): giải mã 1 `VisualReference`, lưu `ingredient_category`/`ingredient_dna_json`,
 *   bảo vệ `reference_revision`, tự điền mô tả/thẻ và đồng bộ vector khi không stale.
 * - analyzeWithIngredientDna() / analyzeWithLegacyDna(): hai nhánh gọi Vision AI.
 * - syncAutoMetadataAndVector(): hậu xử lý fail-safe đặt `indexed_at = null`,
 *   gọi `fillMissing()` và `syncReference()`.
 * - __construct(), ensureAnalyzerAgent(), buildAnalysisPromptPayload(): Chuẩn bị yêu cầu.
 * - prepareVisionAttachment(), listAvailableTaxonomyNames(), enrichPythonColorRoles(): Chuẩn hóa ảnh, danh mục và màu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh hoặc chất liệu dùng Vision.
 * - OUTPUT: DNA V2 và thông tin phân tích.
 * =====================================================================
 */
class VisualStyleV2AnalyzerService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly AgentStudioRunner $runner,
        private readonly AgentPresetRegistry $presetRegistry,
        private readonly AgentPresetSyncService $presetSync,
        private readonly ?VisualStyleAnalyzerService $analyzerService = null,
        private readonly ?VisualIngredientAutoDescribeService $autoDescribeService = null,
        private readonly ?VisualStyleEmbeddingService $embeddingService = null,
        private readonly ?VisualReferenceImageProcessor $imageProcessor = null,
    ) {}

    /**
     * CHỨC NĂNG: Giải mã ảnh base64 thành 8 DNA V2 (+ DNA riêng nếu ngăn có danh mục) + bảng màu Python.
     *
     * @param  array{mime: string, data: string}  $attachment
     * @param  array<string, mixed>|null  $cropRect
     * @return array{dna: array<string, mixed>, ingredient_dna: ?array<string, mixed>, python_metrics: ?array<string, mixed>, diagnostics: array<string, mixed>}
     */
    public function analyzeAttachmentV2(
        array $attachment,
        ?string $designType = null,
        ?array $cropRect = null,
        ?int $channelGroupId = null,
        ?int $userId = null,
        ?string $ingredientCategory = null,
    ): array {
        $pythonMetrics = app()->bound(VisualStylePythonClient::class)
            ? app(VisualStylePythonClient::class)->analyzeImageBase64($attachment['data'], $cropRect, 6)
            : null;

        $resolvedCategory = ($ingredientCategory !== null && $ingredientCategory !== '')
            ? VisualIngredientCategory::tryFrom($ingredientCategory)
            : null;
        $isIsolatedIngredient = $resolvedCategory !== null && $resolvedCategory !== VisualIngredientCategory::FullDesign;
        $effectiveDesignType = $isIsolatedIngredient ? null : $designType;
        $pythonPalette = is_array($pythonMetrics['palette'] ?? null) ? $pythonMetrics['palette'] : null;

        $visionAttachment = $this->prepareVisionAttachment($attachment, $cropRect);
        // Ảnh gửi đi đã cắt sẵn thì không gửi tọa độ nữa, tránh AI tự cắt thêm lần hai.
        $promptCrop = $visionAttachment === $attachment ? $cropRect : null;
        $preparedBinary = base64_decode((string) ($visionAttachment['data'] ?? ''), true);

        $ingredientAnalyzer = app(VisualIngredientDnaAnalyzerService::class);
        $useIngredientDna = $resolvedCategory !== null && $ingredientAnalyzer->supports($resolvedCategory);

        if ($useIngredientDna) {
            ['normalized' => $normalized, 'ingredient_dna' => $ingredientDna, 'diagnostics' => $diagnostics] =
                $this->analyzeWithIngredientDna($ingredientAnalyzer, $resolvedCategory, $visionAttachment, $promptCrop, $channelGroupId, $userId);
        } else {
            ['normalized' => $normalized, 'diagnostics' => $diagnostics] =
                $this->analyzeWithLegacyDna($resolvedCategory, $isIsolatedIngredient, $effectiveDesignType, $visionAttachment, $promptCrop, $pythonPalette, $channelGroupId, $userId);
            $ingredientDna = null;
        }

        $normalized = $this->enrichPythonColorRoles(
            $normalized,
            $pythonMetrics,
            is_string($preparedBinary) && $preparedBinary !== '' ? $preparedBinary : null,
            $resolvedCategory?->value,
        );
        if ($useIngredientDna && ! empty($normalized['color_mood']['color_roles'])) {
            $normalized['section_states'] = is_array($normalized['section_states'] ?? null) ? $normalized['section_states'] : [];
            $normalized['section_states']['color_mood'] = VisualStyleDnaAdapter::STATE_APPLICABLE;
        }
        $normalized = ($this->analyzerService ?? app(VisualStyleAnalyzerService::class))
            ->applyScopedTaxonomyNormalization($normalized);

        return [
            'dna'            => $normalized,
            'ingredient_dna' => $ingredientDna,
            'python_metrics' => $pythonMetrics,
            'diagnostics'    => $diagnostics,
        ];
    }

    /** CHỨC NĂNG: Giải mã ngăn chất liệu có danh mục DNA riêng và đổi sang khuôn 8 nhóm chuẩn. */
    private function analyzeWithIngredientDna(
        VisualIngredientDnaAnalyzerService $ingredientAnalyzer,
        VisualIngredientCategory $category,
        array $visionAttachment,
        ?array $promptCrop,
        ?int $channelGroupId,
        ?int $userId,
    ): array {
        $result = $ingredientAnalyzer->analyze($category, $visionAttachment, $promptCrop, $channelGroupId, $userId);

        return [
            'normalized'     => app(VisualIngredientDnaBridge::class)->toCanonical($category->value, $result['ingredient_dna']),
            'ingredient_dna' => $result['ingredient_dna'],
            'diagnostics'    => $result['diagnostics'],
        ];
    }

    /** CHỨC NĂNG: Giải mã ảnh theo luồng 8 DNA V2 cũ qua `visual_style.dna_analyzer`. */
    private function analyzeWithLegacyDna(
        ?VisualIngredientCategory $resolvedCategory,
        bool $isIsolatedIngredient,
        ?string $effectiveDesignType,
        array $visionAttachment,
        ?array $promptCrop,
        ?array $pythonPalette,
        ?int $channelGroupId,
        ?int $userId,
    ): array {
        $visionResult = (new VisualDnaVisionRunner($this->runner))->run(
            agent: $this->ensureAnalyzerAgent(),
            promptPayload: $this->buildAnalysisPromptPayload($resolvedCategory, $isIsolatedIngredient, $effectiveDesignType, $promptCrop, $pythonPalette),
            outputSchema: VisualStyleDnaDefinition::schemaV2(),
            attachment: $visionAttachment,
            operation: 'analyze-dna-v2',
            channelGroupId: $channelGroupId,
            userId: $userId,
        );

        $normalized = VisualStyleDnaDefinition::normalizeDnaV2($visionResult['raw'], $effectiveDesignType);
        if ($isIsolatedIngredient) {
            $normalized['design_type'] = null;
        }

        return ['normalized' => $normalized, 'diagnostics' => $visionResult['diagnostics']];
    }

    /**
     * CHỨC NĂNG: Giải mã 1 `VisualReference` theo 8 DNA V2 có bảo vệ `reference_revision`,
     *            lưu `ingredient_category`/`ingredient_dna_json`, tự điền mô tả/thẻ và đồng bộ vector.
     *
     * @param  array{mime: string, data: string}  $attachment
     */
    public function analyzeReferenceV2(
        VisualReference $reference,
        array $attachment,
        ?string $designType = null,
        ?int $channelGroupId = null,
        ?int $userId = null,
    ): VisualReferenceAnalysis {
        $expectedRevision = (int) $reference->revision;
        $cropRect = is_array($reference->crop_rect_json) ? $reference->crop_rect_json : null;
        $analyzedCategory = trim((string) ($reference->ingredient_category ?? '')) ?: null;

        ['dna' => $normalized, 'ingredient_dna' => $ingredientDna, 'python_metrics' => $pythonMetrics, 'diagnostics' => $diag] =
            $this->analyzeAttachmentV2($attachment, $designType, $cropRect, $channelGroupId, $userId, $analyzedCategory);

        $freshRef = $reference->fresh();
        $isStale = $freshRef === null || ((int) $freshRef->revision !== $expectedRevision);

        if (! $isStale) {
            VisualReferenceAnalysis::query()->where('visual_reference_id', $reference->id)->update(['is_stale' => true]);
        }

        $analysis = VisualReferenceAnalysis::query()->create([
            'visual_reference_id'     => (int) $reference->id,
            'reference_revision'      => $expectedRevision,
            'schema_version'          => '2.0',
            'ingredient_category'     => $analyzedCategory,
            'ingredient_dna_json'     => $ingredientDna,
            'raw_dna_json'            => $normalized,
            'section_states_json'     => is_array($normalized['section_states'] ?? null) ? $normalized['section_states'] : [],
            'normalized_traits_json'  => [],
            'content_exclusions_json' => is_array($normalized['content_exclusions'] ?? null) ? $normalized['content_exclusions'] : [],
            'metrics_json'            => $pythonMetrics,
            'confidence'              => $normalized['confidence'] ?? null,
            'model_name'              => $diag['model'] ?? null,
            'provider_key'            => $diag['provider'] ?? null,
            'prompt_version'          => '2.0',
            'ai_run_id'               => $diag['ai_run_id'] ?? null,
            'is_stale'                => $isStale,
            'diagnostics_json'        => [
                'execution_id' => $diag['execution_id'] ?? null,
                'agent_code'   => $diag['agent_code'] ?? null,
                'latency_ms'   => $diag['latency_ms'] ?? null,
                'stale_reason' => $isStale ? 'revision_changed_during_analysis' : null,
            ],
        ]);

        if (! $isStale && $freshRef !== null) {
            $patch = ['status' => VisualReference::STATUS_READY];
            if (is_array($pythonMetrics)) {
                $patch['python_metrics_json'] = $pythonMetrics;
                $patch['sha256'] = $pythonMetrics['sha256'] ?? $freshRef->sha256;
                $patch['phash'] = $pythonMetrics['phash'] ?? $freshRef->phash;
                $patch['dhash'] = $pythonMetrics['dhash'] ?? $freshRef->dhash;
            }
            $freshRef->update($patch);

            $this->syncAutoMetadataAndVector($freshRef, $analysis, $designType);
        }

        return $analysis;
    }

    /**
     * CHỨC NĂNG: Tự điền mô tả/thẻ còn trống và đồng bộ vector sau khi giải mã 8 DNA (fail-safe).
     * INPUT : VisualReference $reference, VisualReferenceAnalysis $analysis, ?string $designType.
     * OUTPUT: void.
     * SIDE EFFECT: đặt `indexed_at = null`, gọi `fillMissing()` + `syncReference()`, ghi `Log::warning` nếu lỗi.
     */
    private function syncAutoMetadataAndVector(
        VisualReference $reference,
        VisualReferenceAnalysis $analysis,
        ?string $designType,
    ): void {
        try {
            if (Schema::hasTable('visual_references') && Schema::hasColumn('visual_references', 'indexed_at')) {
                DB::table('visual_references')
                    ->where('id', $reference->id)
                    ->update(['indexed_at' => null]);
                $reference->setAttribute('indexed_at', null);
                $reference->syncOriginalAttribute('indexed_at');
            }

            $autoDescriber = $this->autoDescribeService ?? app(VisualIngredientAutoDescribeService::class);
            $updatedRef = $autoDescriber->fillMissing($reference, $analysis);

            $syncDesignType = ($updatedRef->ingredient_category === VisualIngredientCategory::FullDesign->value
                && ! $updatedRef->styleLinks()->exists())
                ? $designType
                : null;

            $embeddingService = $this->embeddingService ?? app(VisualStyleEmbeddingService::class);
            $embeddingService->syncReference($updatedRef, null, $syncDesignType);
        } catch (Throwable $e) {
            Log::warning('visual_style.reference_post_analyze_sync_failed', [
                'visual_reference_id' => (int) $reference->id,
                'error_type'          => $e::class,
            ]);
        }
    }

    /** CHỨC NĂNG: Bảo đảm Agent phân tích DNA tồn tại. */
    private function ensureAnalyzerAgent(): AiAgent
    {
        return ($this->analyzerService ?? app(VisualStyleAnalyzerService::class))->ensureAnalyzerAgent();
    }

    /**
     * CHỨC NĂNG: Dựng yêu cầu Vision cho các ngăn dùng AI, bỏ hướng dẫn bảng màu.
     * INPUT: Ngăn, loại thiết kế, vùng cắt và màu đo. OUTPUT: Dữ liệu yêu cầu giải mã.
     *
     * @param  array<string, mixed>|null  $cropRect
     * @param  list<array<string, mixed>>|null  $pythonPalette
     * @return array<string, mixed>
     */
    private function buildAnalysisPromptPayload(
        ?VisualIngredientCategory $category,
        bool $isIsolatedIngredient,
        ?string $effectiveDesignType,
        ?array $cropRect,
        ?array $pythonPalette,
    ): array {
        $base = 'Phân tích ảnh tham chiếu thành đúng 8 nhóm DNA V2 kèm section_states, content_exclusions tách biệt và gợi ý category_suggestions / tag_suggestions.';

        if ($isIsolatedIngredient && $category !== null) {
            $focus = match ($category) {
                VisualIngredientCategory::LayoutFrame => 'Đây là ảnh mẫu BỐ CỤC & KHUNG; tập trung mô tả cấu trúc phân vùng, khung viền, tỷ lệ khoảng âm, trục căn chỉnh, phân cấp thị giác và cách đóng khung; chữ hay chi tiết bên trong chỉ là phụ.',
                VisualIngredientCategory::BackgroundTexture => 'Đây là ảnh mẫu CHẤT LIỆU NỀN; tập trung mô tả bề mặt chất liệu (giấy, vải, hạt, loang màu, chuyển sắc), hòa sắc chủ đạo, ánh sáng bề mặt và cảm giác xúc giác của nền; chữ hay hình đè lên chỉ là phụ.',
                VisualIngredientCategory::DecorationMotif => 'Đây là ảnh mẫu HỌA TIẾT TRANG TRÍ; tập trung mô tả nét vẽ, kỹ thuật minh họa, hình thái motif, mật độ, vị trí điểm xuyết và phong cách cách điệu của họa tiết; nền và chữ xung quanh chỉ là phụ.',
                VisualIngredientCategory::ColorPalette, VisualIngredientCategory::Typography, VisualIngredientCategory::FullDesign => '',
            };

            return [
                'task'                => 'analyze_reference_image_v2',
                'ingredient_category' => $category->value,
                'ingredient_label'    => $category->label(),
                'ingredient_focus'    => $focus,
                'crop_rect'           => $cropRect,
                'python_palette'      => $pythonPalette,
                'instructions'        => $base . ' Tự đặt tối đa 5 thẻ tiếng Việt mô tả đúng những gì nhìn thấy; không đoán ngành hàng hay sản phẩm khi ảnh không cho thấy rõ; style_summary nói về phong cách của chất liệu; không ghi lại nội dung chữ trong ảnh ngoài content_exclusions.',
            ];
        }

        return [
            'task'                 => 'analyze_reference_image_v2',
            'design_type'          => $effectiveDesignType,
            'crop_rect'            => $cropRect,
            'python_palette'       => $pythonPalette,
            'available_categories' => $this->listAvailableTaxonomyNames(Category::class),
            'available_tags'       => $this->listAvailableTaxonomyNames(Tag::class),
            'instructions'         => $base . ' Chỉ dùng thẻ trong available_tags khi mô tả đúng ảnh, còn lại tự đặt thẻ mới.',
        ];
    }

    /**
     * CHỨC NĂNG: Tối ưu ảnh trước khi gửi Vision AI qua `VisualReferenceImageProcessor`.
     *
     * @param  array{mime: string, data: string}  $attachment
     * @param  array<string, mixed>|null  $cropRect
     * @return array{mime: string, data: string}
     */
    private function prepareVisionAttachment(array $attachment, ?array $cropRect = null): array
    {
        $rawB64 = (string) ($attachment['data'] ?? '');
        $binary = $rawB64 !== '' ? base64_decode($rawB64, true) : false;
        if (! is_string($binary) || strlen($binary) < 64) {
            return $attachment;
        }

        $processor = $this->imageProcessor ?? app(VisualReferenceImageProcessor::class);
        $hasCrop = $processor->hasEffectiveCrop($cropRect);
        if (! $hasCrop && strlen($binary) <= 120 * 1024) {
            return $attachment;
        }

        $jpegBytes = $processor->toJpeg($binary, $hasCrop ? $cropRect : null);

        return $jpegBytes === null
            ? $attachment
            : ['mime' => 'image/jpeg', 'data' => base64_encode($jpegBytes)];
    }

    /**
     * CHỨC NĂNG: Lấy danh sách tên phân loại đang hoạt động thuộc `visual_style` hoặc dùng chung.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @return list<string>
     */
    private function listAvailableTaxonomyNames(string $modelClass): array
    {
        return $modelClass::query()
            ->where(fn ($q) => $q->whereNull('scope')->orWhere('scope', 'visual_style'))
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(100)
            ->pluck('name')
            ->filter(static fn ($name) => is_string($name) && trim($name) !== '')
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Điền `color_roles` và `palette_hex` từ bảng màu Python khi AI chưa có `color_roles`,
     *            nhận màu nền từ dải viền ảnh đã cắt và chọn màu chữ tương phản nhất cho `typography`.
     *
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>|null  $pythonMetrics
     * @return array<string, mixed>
     */
    private function enrichPythonColorRoles(
        array $normalized,
        ?array $pythonMetrics,
        ?string $preparedImageBinary = null,
        ?string $ingredientCategory = null,
    ): array {
        if (! is_array($pythonMetrics['palette'] ?? null) || $pythonMetrics['palette'] === []) {
            return $normalized;
        }

        if (empty($normalized['color_mood']['color_roles'])) {
            $detector = new VisualPaletteRoleDetector();
            $swatches = array_values(array_slice($pythonMetrics['palette'], 0, 5));
            $hexList = array_map(static fn (array $sw): string => strtoupper((string) ($sw['hex'] ?? '#000000')), $swatches);

            $borderHex = ($preparedImageBinary !== null && $preparedImageBinary !== '')
                ? $detector->dominantBorderHex($preparedImageBinary, $hexList)
                : null;

            $bgIndex = $borderHex !== null ? array_search($borderHex, $hexList, true) : false;
            if ($bgIndex === false) {
                $bgIndex = 0;
                foreach ($swatches as $idx => $sw) {
                    if ((float) ($sw['ratio'] ?? 0.0) > (float) ($swatches[$bgIndex]['ratio'] ?? 0.0)) {
                        $bgIndex = $idx;
                    }
                }
            }

            $assigned = [(int) $bgIndex => 'background'];
            if ($ingredientCategory === VisualIngredientCategory::Typography->value && count($swatches) > 1) {
                $textIndex = $detector->mostContrastingSwatchIndex($swatches, $hexList, (int) $bgIndex);
                if ($textIndex !== null) {
                    $assigned[$textIndex] = 'text';
                }
            }

            $queue = array_values(array_diff(['primary', 'secondary', 'accent', 'text'], array_values($assigned)));
            $roles = [];
            foreach ($swatches as $idx => $sw) {
                $roles[] = [
                    'role'           => $assigned[$idx] ?? (array_shift($queue) ?? 'accent'),
                    'hex'            => $hexList[$idx],
                    'ratio'          => (float) ($sw['ratio'] ?? 0.0),
                    'locked'         => false,
                    'allow_override' => true,
                ];
            }
            $normalized['color_mood']['color_roles'] = $roles;
        }

        if (empty($normalized['color_mood']['palette_hex'])) {
            $normalized['color_mood']['palette_hex'] = array_values(array_filter(array_map(
                static fn (array $sw): string => strtoupper((string) ($sw['hex'] ?? '')),
                array_slice($pythonMetrics['palette'], 0, 6),
            )));
        }

        return $normalized;
    }
}
