<?php

namespace Modules\VisualStyle\Services\Dna;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Files\Base64Image;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiRun;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Modules\VisualStyle\Services\VisualPromptPack;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ giải mã Vision AI **8 DNA V2** (`VisualStyleV2AnalyzerService`)
 * chạy qua Agent thống nhất `visual_style.dna_analyzer`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - analyzeAttachmentV2(): giải mã ảnh bất kỳ (Create/Edit stateless) thành
 *   8 DNA V2 + `content_exclusions` + gợi ý Category/Tag + bảng màu Python.
 * - analyzeReferenceV2(): giải mã 1 `VisualReference` có bảo vệ `reference_revision`,
 *   tự điền mô tả/thẻ còn trống và đồng bộ vector khi kết quả không stale.
 * - syncAutoMetadataAndVector(): hậu xử lý fail-safe đặt `indexed_at = null`,
 *   gọi `fillMissing()` và `syncReference()`.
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
    ) {}

    /**
     * CHỨC NĂNG: Giải mã ảnh base64 thành **8 DNA V2** + bảng màu Python (cho Create/Edit).
     *
     * @param  array{mime: string, data: string}  $attachment
     * @param  array<string, mixed>|null  $cropRect
     * @return array{dna: array<string, mixed>, python_metrics: ?array<string, mixed>, diagnostics: array<string, mixed>}
     */
    public function analyzeAttachmentV2(
        array $attachment,
        ?string $designType = null,
        ?array $cropRect = null,
        ?int $channelGroupId = null,
        ?int $userId = null,
    ): array {
        $pythonMetrics = null;
        if (app()->bound(VisualStylePythonClient::class)) {
            $pythonMetrics = app(VisualStylePythonClient::class)->analyzeImageBase64($attachment['data'], $cropRect, 6);
        }

        $agent = $this->ensureAnalyzerAgent();
        $userPrompt = VisualPromptPack::json([
            'task'                 => 'analyze_reference_image_v2',
            'design_type'          => $designType,
            'crop_rect'            => $cropRect,
            'python_palette'       => is_array($pythonMetrics['palette'] ?? null) ? $pythonMetrics['palette'] : null,
            'available_categories' => $this->listAvailableTaxonomyNames(Category::class),
            'available_tags'       => $this->listAvailableTaxonomyNames(Tag::class),
            'instructions'         => 'Phân tích ảnh tham chiếu thành đúng 8 nhóm DNA V2 kèm section_states, content_exclusions tách biệt và gợi ý category_suggestions / tag_suggestions.',
        ]);
        VisualPromptPack::checkContext((string) $agent->system_prompt, $userPrompt);

        $resolvedUserId = $userId ?? (Auth::guard('admin')->id() ?? Auth::id());
        $visionAttachment = $this->prepareVisionAttachment($attachment, $cropRect);
        $sdkAttachment = new Base64Image(
            (string) ($visionAttachment['data'] ?? ''),
            (string) ($visionAttachment['mime'] ?? 'image/jpeg'),
        );

        $startedAt = microtime(true);
        $result = $this->runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $agent->code,
            prompt: $userPrompt,
            attachments: [$sdkAttachment],
            context: new AgentExecutionContext(
                userId: is_numeric($resolvedUserId) ? (int) $resolvedUserId : null,
                channelGroupId: $channelGroupId,
            ),
            operation: 'analyze-dna-v2',
            overrideOutputSchema: VisualStyleDnaDefinition::schemaV2(),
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
            throw AiGatewayException::withCode('truncated_output', 'Agent giải mã DNA V2 không trả về dữ liệu JSON hợp lệ.');
        }

        $normalized = VisualStyleDnaDefinition::normalizeDnaV2($raw, $designType);
        $normalized = $this->enrichPythonColorRoles($normalized, $pythonMetrics);
        $normalized = ($this->analyzerService ?? app(VisualStyleAnalyzerService::class))
            ->applyScopedTaxonomyNormalization($normalized);

        $aiRun = $result->aiRunId ? AiRun::query()->find($result->aiRunId) : null;
        $aiDiag = is_array($aiRun?->diagnostics_json) ? $aiRun->diagnostics_json : [];
        $aiSnap = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];

        return [
            'dna'            => $normalized,
            'python_metrics' => $pythonMetrics,
            'diagnostics'    => [
                'ai_run_id'    => $result->aiRunId,
                'execution_id' => $result->executionId,
                'agent_code'   => $result->agentCode,
                'model'        => $aiDiag['model'] ?? $aiSnap['remote_model_id'] ?? $agent->model?->remote_model_id,
                'provider'     => $aiDiag['provider'] ?? $aiSnap['provider_key'] ?? $agent->provider?->key,
                'tokens'       => [
                    'input'  => $result->usage['input_tokens'] ?? null,
                    'output' => $result->usage['output_tokens'] ?? null,
                ],
                'latency_ms'   => $aiDiag['latency_ms'] ?? $elapsedMs,
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Giải mã 1 `VisualReference` theo 8 DNA V2 có bảo vệ `reference_revision`,
     *            sau đó tự điền mô tả/thẻ còn trống và đồng bộ vector nếu kết quả không stale.
     * INPUT : VisualReference $reference, array{mime: string, data: string} $attachment,
     *         ?string $designType, ?int $channelGroupId, ?int $userId.
     * OUTPUT: VisualReferenceAnalysis.
     * SIDE EFFECT: tạo `visual_reference_analyses`, cập nhật `visual_references` và đồng bộ `visual_style_embeddings`.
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

        $out = $this->analyzeAttachmentV2($attachment, $designType, $cropRect, $channelGroupId, $userId);
        $normalized = $out['dna'];
        $pythonMetrics = $out['python_metrics'];
        $diag = $out['diagnostics'];

        $freshRef = $reference->fresh();
        $isStale = $freshRef === null || ((int) $freshRef->revision !== $expectedRevision);

        if (! $isStale) {
            VisualReferenceAnalysis::query()->where('visual_reference_id', $reference->id)->update(['is_stale' => true]);
        }

        $analysis = VisualReferenceAnalysis::query()->create([
            'visual_reference_id'     => (int) $reference->id,
            'reference_revision'      => $expectedRevision,
            'schema_version'          => '2.0',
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
     * CHỨC NĂNG: Tối ưu ảnh trước khi gửi Vision AI — tự cắt đúng `crop_rect` (nếu có),
     *            thu gọn cạnh dài <= 1280px và xuất JPEG sạch metadata (loại bỏ khối C2PA/EXIF
     *            hàng MB) giúp giảm thời gian gọi Vision & không phình DB `agent_conversation_messages`.
     *            Nếu GD không đọc được ảnh (vd ảnh mock trong test), giữ nguyên `$attachment` gốc.
     *
     * @param  array{mime: string, data: string}  $attachment
     * @param  array<string, mixed>|null  $cropRect
     * @return array{mime: string, data: string}
     */
    private function prepareVisionAttachment(array $attachment, ?array $cropRect = null): array
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return $attachment;
        }

        $rawB64 = (string) ($attachment['data'] ?? '');
        if ($rawB64 === '') {
            return $attachment;
        }

        $binary = base64_decode($rawB64, true);
        if ($binary === false || strlen($binary) < 64) {
            return $attachment;
        }

        $hasCrop = is_array($cropRect)
            && isset($cropRect['x'], $cropRect['y'], $cropRect['width'], $cropRect['height'])
            && (
                (float) $cropRect['x'] > 0.001
                || (float) $cropRect['y'] > 0.001
                || (float) $cropRect['width'] < 0.999
                || (float) $cropRect['height'] < 0.999
            );

        // Ảnh đã rất nhẹ (< 120 KB) và không cần crop -> giữ nguyên để tiết kiệm CPU
        if (! $hasCrop && strlen($binary) <= 120 * 1024) {
            return $attachment;
        }

        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return $attachment;
        }

        try {
            $srcW = imagesx($src);
            $srcH = imagesy($src);
            if ($srcW <= 1 || $srcH <= 1) {
                return $attachment;
            }

            $sx = 0;
            $sy = 0;
            $sw = $srcW;
            $sh = $srcH;
            if ($hasCrop) {
                $sx = max(0, min($srcW - 1, (int) round((float) $cropRect['x'] * $srcW)));
                $sy = max(0, min($srcH - 1, (int) round((float) $cropRect['y'] * $srcH)));
                $sw = max(1, min($srcW - $sx, (int) round((float) $cropRect['width'] * $srcW)));
                $sh = max(1, min($srcH - $sy, (int) round((float) $cropRect['height'] * $srcH)));
            }

            $maxDim = 1280;
            $scale = min(1.0, $maxDim / (float) max($sw, $sh));
            $dstW = max(1, (int) round($sw * $scale));
            $dstH = max(1, (int) round($sh * $scale));

            $dst = imagecreatetruecolor($dstW, $dstH);
            if ($dst === false) {
                return $attachment;
            }

            try {
                // Nền trắng sạch nếu ảnh PNG trong suốt
                $white = imagecolorallocate($dst, 255, 255, 255);
                imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $white);
                imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $dstW, $dstH, $sw, $sh);

                ob_start();
                imagejpeg($dst, null, 85);
                $jpegBytes = (string) ob_get_clean();
            } finally {
                imagedestroy($dst);
            }

            if ($jpegBytes === '') {
                return $attachment;
            }

            return [
                'mime' => 'image/jpeg',
                'data' => base64_encode($jpegBytes),
            ];
        } finally {
            imagedestroy($src);
        }
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @return list<string>
     */
    private function listAvailableTaxonomyNames(string $modelClass): array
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
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>|null  $pythonMetrics
     * @return array<string, mixed>
     */
    private function enrichPythonColorRoles(array $normalized, ?array $pythonMetrics): array
    {
        if (! is_array($pythonMetrics['palette'] ?? null) || $pythonMetrics['palette'] === []) {
            return $normalized;
        }
        if (empty($normalized['color_mood']['color_roles'])) {
            $defaultRoles = ['background', 'primary', 'secondary', 'accent', 'text'];
            $roles = [];
            foreach (array_slice($pythonMetrics['palette'], 0, 5) as $idx => $sw) {
                $roles[] = [
                    'role'           => $defaultRoles[$idx] ?? 'accent',
                    'hex'            => strtoupper((string) ($sw['hex'] ?? '#000000')),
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
