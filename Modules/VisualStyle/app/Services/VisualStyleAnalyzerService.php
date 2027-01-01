<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Files\StorableFile;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\File;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiRun;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\DTOs\ImageDnaDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Dna\VisualStyleV2AnalyzerService;
use Modules\VisualStyle\Services\Ingredients\VisualColorPaletteService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đo riêng bảng màu và giải mã các ảnh khác qua Vision AI.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), v2Analyzer(), ensureAnalyzerAgent(): Chuẩn bị dịch vụ và tác nhân.
 * - analyzeReferenceV2(): Đo bảng màu trực tiếp, chỉ gửi ảnh các ngăn khác cho Vision.
 * - analyzeMediaV2(), analyzeMedia(), analyzeDna(): Phân tích ảnh đầu vào.
 * - buildAttachment(), toSdkAttachment(): Đọc và đóng gói ảnh.
 * - applyScopedTaxonomyNormalization(), listAvailableTaxonomyNames(),
 *   normalizeTaxonomyBucket(), filterTaxonomySuggestion(): Chuẩn hóa danh mục và thẻ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh hoặc chất liệu và ngữ cảnh phân tích.
 * - OUTPUT: Kết quả DNA hoặc bản phân tích tham chiếu.
 *
 * Luồng xử lý ảnh dùng Vision:
 * 1. Đọc stream ảnh qua `MediaUsageServiceContract::openReadStream` (chuẩn §4.1.3).
 * 2. Đóng gói attachment Base64Image + kiểm tra giới hạn `max_reference_bytes`.
 * 3. `analyzeMediaV2()` / `analyzeReferenceV2()`: luồng chuẩn 8 nhóm DNA V2
 *    kèm trích xuất bảng màu Python (`overrideOutputSchema = schemaV2()`).
 * 4. `analyzeMedia()` / `analyzeDna()`: tương thích ngược 5 nhóm DNA V1
 *    (`overrideOutputSchema = schema()`).
 * =====================================================================
 */
class VisualStyleAnalyzerService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        protected readonly AgentStudioRunner $runner,
        protected readonly MediaUsageServiceContract $media,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
    ) {}

    /**
     * CHỨC NĂNG: Giải mã ảnh tham chiếu (`media_asset_id`) thành DNA 5 nhóm cốt lõi.
     *
     * @return array{dna: ImageDnaDto, diagnostics: array<string, mixed>}
     */
    public function analyzeMedia(int $mediaAssetId, ?int $channelGroupId = null, ?int $userId = null): array
    {
        $attachment = $this->buildAttachment($mediaAssetId);

        return $this->analyzeDna($attachment, $channelGroupId, $userId);
    }

    /**
     * CHỨC NĂNG: Lõi giải mã V1 tương thích ngược — gọi `visual_style.dna_analyzer` với `overrideOutputSchema` 5 DNA.
     *
     * @return array{dna: ImageDnaDto, diagnostics: array<string, mixed>}
     */
    public function analyzeDna(array|Base64Image|File $attachment, ?int $channelGroupId = null, ?int $userId = null): array
    {
        $agent = $this->ensureAnalyzerAgent();

        $userPayload = [
            'task'                 => 'analyze_reference_image',
            'channel_group_id'     => $channelGroupId,
            'available_categories' => $this->listAvailableTaxonomyNames(Category::class),
            'available_tags'       => $this->listAvailableTaxonomyNames(Tag::class),
            'instructions'         => 'Analyze the attached reference image and return complete JSON DNA covering all 5 sections plus style_summary, category_suggestions, and tag_suggestions strictly matching the configured schema.',
        ];
        $userPrompt = VisualPromptPack::json($userPayload);
        VisualPromptPack::checkContext((string) $agent->system_prompt, $userPrompt);

        $resolvedUserId = $userId ?? (Auth::guard('admin')->id() ?? Auth::id());
        $sdkAttachment = $this->toSdkAttachment($attachment);

        $startedAt = microtime(true);
        $result = $this->runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $agent->code,
            prompt: $userPrompt,
            attachments: [$sdkAttachment],
            context: new AgentExecutionContext(
                userId: is_numeric($resolvedUserId) ? (int) $resolvedUserId : null,
                channelGroupId: $channelGroupId,
            ),
            operation: 'analyze-dna',
            overrideOutputSchema: VisualStyleDnaDefinition::schema(),
        ));
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        $raw = is_array($result->structuredData) ? $result->structuredData : [];
        if ($raw === [] && trim($result->text) !== '') {
            $decoded = json_decode($result->text, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            }
        }

        if ($raw === []) {
            throw AiGatewayException::withCode(
                'truncated_output',
                'Agent giải mã DNA không trả về dữ liệu JSON hợp lệ.'
            );
        }

        $normalized = $this->applyScopedTaxonomyNormalization(VisualStyleDnaDefinition::normalizeDna($raw));

        $aiRun = $result->aiRunId ? AiRun::query()->find($result->aiRunId) : null;
        $aiDiagnostics = is_array($aiRun?->diagnostics_json) ? $aiRun->diagnostics_json : [];
        $aiSnapshot = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];

        return [
            'dna'         => ImageDnaDto::fromArray($normalized),
            'diagnostics' => [
                'ai_run_id'    => $result->aiRunId,
                'execution_id' => $result->executionId,
                'agent_code'   => $result->agentCode,
                'model'        => $aiDiagnostics['model'] ?? $aiSnapshot['remote_model_id'] ?? $agent->model?->remote_model_id,
                'provider'     => $aiDiagnostics['provider'] ?? $aiSnapshot['provider_key'] ?? $agent->provider?->key,
                'tokens'       => [
                    'input'  => $result->usage['input_tokens'] ?? null,
                    'output' => $result->usage['output_tokens'] ?? null,
                ],
                'latency_ms'   => $aiDiagnostics['latency_ms'] ?? $elapsedMs,
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Giải mã ảnh tham chiếu (`media_asset_id`) thành **8 DNA V2** + bảng màu Python.
     *
     * @return array{dna: array<string, mixed>, python_metrics: ?array<string, mixed>, diagnostics: array<string, mixed>}
     */
    public function analyzeMediaV2(int $mediaAssetId, ?string $designType = null, ?int $channelGroupId = null, ?int $userId = null): array
    {
        $attachment = $this->buildAttachment($mediaAssetId);

        return $this->v2Analyzer()->analyzeAttachmentV2($attachment, $designType, null, $channelGroupId, $userId);
    }

    /**
     * CHỨC NĂNG: Đo bảng màu trước khi đọc ảnh cho Vision AI.
     * INPUT: Chất liệu, loại thiết kế, nhóm kênh và người dùng.
     * OUTPUT: Bản phân tích V2. SIDE EFFECT: Ghi phân tích qua dịch vụ tương ứng.
     * EXCEPTION/TRANSACTION: Dịch vụ bảng màu quản lý giao dịch và lỗi đo.
     */
    public function analyzeReferenceV2(
        VisualReference $reference,
        ?string $designType = null,
        ?int $channelGroupId = null,
        ?int $userId = null,
    ): VisualReferenceAnalysis {
        if ($reference->ingredient_category === VisualIngredientCategory::ColorPalette->value) {
            return app(VisualColorPaletteService::class)->remeasure($reference);
        }

        if ($reference->media_asset_id === null) {
            throw new \RuntimeException("VisualReference [{$reference->id}] chưa có media_asset_id để giải mã.");
        }

        $attachment = $this->buildAttachment((int) $reference->media_asset_id);

        return $this->v2Analyzer()->analyzeReferenceV2($reference, $attachment, $designType, $channelGroupId, $userId);
    }

    /** CHỨC NĂNG: Tạo bộ phân tích DNA V2. */
    private function v2Analyzer(): VisualStyleV2AnalyzerService
    {
        return new VisualStyleV2AnalyzerService($this->runner, $this->presetRegistry, $this->presetSync, $this);
    }

    /** CHỨC NĂNG: Bảo đảm System Agent `visual_style.dna_analyzer` tồn tại với schema mặc định V2. */
    public function ensureAnalyzerAgent(): AiAgent
    {
        $existing = AiAgent::query()->where('code', VisualStyleDnaAnalyzerPreset::CODE)->first();
        if ($existing !== null) {
            if ($existing->output_schema_json === null) {
                $preset = $this->presetRegistry->get(VisualStyleDnaAnalyzerPreset::CODE);
                if ($preset !== null) {
                    return $this->presetSync->syncOne($preset, overwriteCustomized: false);
                }
            }

            $latestSchema = VisualStyleDnaDefinition::schemaV2();
            if ($existing->output_schema_json !== $latestSchema) {
                $existing->forceFill(['output_schema_json' => $latestSchema])->save();
            }

            return $existing;
        }

        $preset = $this->presetRegistry->get(VisualStyleDnaAnalyzerPreset::CODE);
        if ($preset !== null) {
            return $this->presetSync->syncOne($preset, overwriteCustomized: false);
        }

        return $this->runner->resolveAgent(VisualStyleDnaAnalyzerPreset::CODE);
    }

    /**
     * CHỨC NĂNG: Lọc `category_suggestions` / `tag_suggestions` / `taxonomy_suggestion` theo scope `visual_style`.
     *
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    public function applyScopedTaxonomyNormalization(array $normalized): array
    {
        $normalized['category_suggestions'] = $this->normalizeTaxonomyBucket(
            is_array($normalized['category_suggestions'] ?? null) ? $normalized['category_suggestions'] : [],
            Category::class,
            3,
        );
        $normalized['tag_suggestions'] = $this->normalizeTaxonomyBucket(
            is_array($normalized['tag_suggestions'] ?? null) ? $normalized['tag_suggestions'] : [],
            Tag::class,
            5,
        );
        $normalized['taxonomy_suggestion'] = $this->filterTaxonomySuggestion(
            is_array($normalized['taxonomy_suggestion'] ?? null) ? $normalized['taxonomy_suggestion'] : [],
        );

        return $normalized;
    }

    /** CHỨC NĂNG: Chuyển attachment mảng `['mime','data']` sang `Laravel\Ai\Files\Base64Image`. */
    protected function toSdkAttachment(array|Base64Image|File $attachment): Base64Image|File|StorableFile
    {
        if ($attachment instanceof Base64Image || $attachment instanceof File) {
            return $attachment;
        }

        $data = (string) ($attachment['data'] ?? '');
        $mime = ! empty($attachment['mime']) ? (string) $attachment['mime'] : 'image/png';

        return new Base64Image($data, $mime);
    }

    /**
     * CHỨC NĂNG: Đọc stream `MediaAsset` → base64 attachment chuẩn Vision (kiểm tra max bytes).
     *
     * @return array{mime: string, data: string}
     */
    protected function buildAttachment(int $mediaAssetId): array
    {
        $maxBytes = (int) config('visualstyle.analysis.max_reference_bytes', 8 * 1024 * 1024);

        $stream = $this->media->openReadStream($mediaAssetId);
        $binary = '';
        try {
            $binary = (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        if ($binary === '') {
            throw new \RuntimeException("MediaAsset [{$mediaAssetId}] rỗng hoặc không đọc được nội dung.");
        }

        if (strlen($binary) > $maxBytes) {
            throw new \RuntimeException(sprintf(
                'Ảnh tham chiếu [%d] nặng %s, vượt giới hạn %s. Hãy nén lại trước khi giải mã.',
                $mediaAssetId,
                number_format(strlen($binary) / 1024, 0) . ' KB',
                number_format($maxBytes / 1024 / 1024, 1) . ' MB',
            ));
        }

        $mime = 'image/png';
        try {
            $asset = \Modules\Media\Models\MediaAsset::findOrFail($mediaAssetId);
            $media = $asset->mediaFile();
            if ($media && ! empty($media->mime_type)) {
                $mime = $media->mime_type;
            }
        } catch (\Throwable) {
            // fallback giữ image/png
        }

        return ['mime' => $mime, 'data' => base64_encode($binary)];
    }

    /**
     * CHỨC NĂNG: Liệt kê tên Category/Tag khả dụng trong scope `visual_style` / dùng chung (`null`).
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @return list<string>
     */
    protected function listAvailableTaxonomyNames(string $modelClass): array
    {
        return $modelClass::query()
            ->where(function ($q) {
                $q->whereNull('scope')->orWhere('scope', 'visual_style');
            })
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(100)
            ->pluck('name')
            ->filter(static fn ($name) => is_string($name) && trim($name) !== '')
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách gợi ý Category/Tag do Vision AI đề xuất (tránh rò scope chéo module).
     *
     * @param  array<int, mixed>  $suggestions
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @return list<string>
     */
    protected function normalizeTaxonomyBucket(array $suggestions, string $modelClass, int $limit): array
    {
        $cleaned = array_values(array_filter(
            array_map(static fn ($t) => is_string($t) ? trim($t) : '', $suggestions),
            static fn ($t) => $t !== '',
        ));

        if ($cleaned === [] || $limit <= 0) {
            return [];
        }

        $inScopeMap = [];
        $inScopeNames = $modelClass::query()
            ->where(function ($q) {
                $q->whereNull('scope')->orWhere('scope', 'visual_style');
            })
            ->pluck('name');
        foreach ($inScopeNames as $name) {
            if (is_string($name) && trim($name) !== '') {
                $inScopeMap[mb_strtolower(trim($name))] = trim($name);
            }
        }

        $otherScopeMap = [];
        $otherScopeNames = $modelClass::query()
            ->whereNotNull('scope')
            ->where('scope', '!=', 'visual_style')
            ->pluck('name');
        foreach ($otherScopeNames as $name) {
            if (is_string($name) && trim($name) !== '') {
                $otherScopeMap[mb_strtolower(trim($name))] = true;
            }
        }

        $result = [];
        $seen = [];
        foreach ($cleaned as $item) {
            $low = mb_strtolower($item);
            if (isset($seen[$low])) {
                continue;
            }
            if (isset($inScopeMap[$low])) {
                $result[] = $inScopeMap[$low];
                $seen[$low] = true;
            } elseif (! isset($otherScopeMap[$low])) {
                $result[] = $item;
                $seen[$low] = true;
            }
            if (count($result) >= $limit) {
                break;
            }
        }

        return $result;
    }

    /** CHỨC NĂNG: Giữ lại `taxonomy_suggestion` khớp DB để tương thích ngược schema cũ. */
    protected function filterTaxonomySuggestion(array $suggestions): array
    {
        $suggestions = array_values(array_filter(
            array_map(static fn ($t) => is_string($t) ? trim($t) : '', $suggestions),
            static fn ($t) => $t !== '',
        ));
        if ($suggestions === []) {
            return [];
        }

        $lower = array_map('mb_strtolower', $suggestions);
        $known = array_flip(array_merge(
            array_map('mb_strtolower', $this->listAvailableTaxonomyNames(Category::class)),
            array_map('mb_strtolower', $this->listAvailableTaxonomyNames(Tag::class)),
        ));

        $kept = [];
        foreach ($lower as $i => $low) {
            if (isset($known[$low]) && ! in_array($suggestions[$i], $kept, true)) {
                $kept[] = $suggestions[$i];
            }
            if (count($kept) >= 5) {
                break;
            }
        }

        return $kept;
    }
}
