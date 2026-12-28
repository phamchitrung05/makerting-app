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
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaV2AnalyzerPreset;
use Modules\VisualStyle\DTOs\ImageDnaDto;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Vision Analyzer — giải mã ảnh tham chiếu qua AI Agent
 * (`visual_style.dna_analyzer`) thành DNA 5 nhóm.
 * =====================================================================
 *
 * Nhận `media_asset_id` của ảnh tham chiếu:
 *   1. Đọc stream qua `MediaUsageServiceContract::openReadStream` (không
 *      ghép đường dẫn disk — chuẩn giao tiếp liên module §4.1.3).
 *   2. Đóng gói `Laravel\Ai\Files\Base64Image` làm attachment Vision.
 *   3. Bảo đảm System Agent `visual_style.dna_analyzer` đã đồng bộ trong
 *      bảng `ai_agents` (tôn trọng prompt/model Admin đã chỉnh trên Studio).
 *   4. Gọi `AgentStudioRunner::runSync()` để chạy Vision AI + Structured
 *      Output theo schema của `VisualStyleDnaDefinition::schema()`.
 *   5. Chuẩn hóa DNA (`normalizeDna`), lọc taxonomy_suggestion theo scope
 *      'visual_style' và trả `ImageDnaDto` + diagnostics.
 * =====================================================================
 */
class VisualStyleAnalyzerService
{
    public function __construct(
        protected readonly AgentStudioRunner $runner,
        protected readonly MediaUsageServiceContract $media,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Giải mã ảnh tham chiếu (media_asset_id) thành DNA 5 nhóm
     * =====================================================================
     *
     * INPUT:
     * - int $mediaAssetId — MediaAsset ảnh tham chiếu (slot visual_style.reference).
     * - ?int $channelGroupId — ngữ cảnh nhóm kênh.
     * - ?int $userId — người khởi tạo (tùy chọn).
     *
     * OUTPUT:
     * - array{dna: ImageDnaDto, diagnostics: array}
     * =====================================================================
     */
    public function analyzeMedia(int $mediaAssetId, ?int $channelGroupId = null, ?int $userId = null): array
    {
        $attachment = $this->buildAttachment($mediaAssetId);

        return $this->analyzeDna($attachment, $channelGroupId, $userId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lõi giải mã — gọi Agent `visual_style.dna_analyzer` với schema strict
     * =====================================================================
     *
     * INPUT:
     * - array{mime?: string, data: string}|Base64Image|File $attachment — ảnh đầu vào.
     * - ?int $channelGroupId — ngữ cảnh nhóm kênh.
     * - ?int $userId — người khởi tạo (tùy chọn).
     *
     * OUTPUT:
     * - array{dna: ImageDnaDto, diagnostics: array}
     *
     * EXCEPTION/TRANSACTION:
     * - AiGatewayException khi Agent tắt / thiếu model Vision / đầu ra JSON không hợp lệ.
     * =====================================================================
     */
    public function analyzeDna(array|Base64Image|File $attachment, ?int $channelGroupId = null, ?int $userId = null): array
    {
        $agent = $this->ensureAnalyzerAgent();

        $availableCategories = $this->listAvailableTaxonomyNames(Category::class);
        $availableTags = $this->listAvailableTaxonomyNames(Tag::class);

        $userPayload = [
            'task' => 'analyze_reference_image',
            'channel_group_id' => $channelGroupId,
            'available_categories' => $availableCategories,
            'available_tags' => $availableTags,
            'instructions' => 'Analyze the attached reference image and return complete JSON DNA covering all 5 sections plus style_summary, category_suggestions, and tag_suggestions strictly matching the configured schema.',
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

        $normalized = VisualStyleDnaDefinition::normalizeDna($raw);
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

        $aiRun = $result->aiRunId ? AiRun::query()->find($result->aiRunId) : null;
        $aiDiagnostics = is_array($aiRun?->diagnostics_json) ? $aiRun->diagnostics_json : [];
        $aiSnapshot = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];

        $diagnostics = [
            'ai_run_id' => $result->aiRunId,
            'execution_id' => $result->executionId,
            'agent_code' => $result->agentCode,
            'model' => $aiDiagnostics['model']
                ?? $aiSnapshot['remote_model_id']
                ?? $agent->model?->remote_model_id,
            'provider' => $aiDiagnostics['provider']
                ?? $aiSnapshot['provider_key']
                ?? $agent->provider?->key,
            'tokens' => [
                'input' => $result->usage['input_tokens'] ?? null,
                'output' => $result->usage['output_tokens'] ?? null,
            ],
            'latency_ms' => $aiDiagnostics['latency_ms'] ?? $elapsedMs,
        ];

        return [
            'dna' => ImageDnaDto::fromArray($normalized),
            'diagnostics' => $diagnostics,
        ];
    }

    /**
     * CHỨC NĂNG: Giải mã 1 `VisualReference` theo **8 DNA V2** kết hợp:
     * 1. Python `/api/visual-styles/analyze-image` (crop, đo màu Lab, pHash/dHash/SHA-256).
     * 2. Agent Vision `visual_style.dna_analyzer_v2` (8 DNA + `content_exclusions`).
     * 3. Bảo vệ chống ghi đè kết quả trễ theo `reference_revision`: nếu người dùng
     *    đã đổi crop/revision trong lúc job chạy, kết quả cũ được lưu với `is_stale = true`
     *    và KHÔNG cập nhật `python_metrics_json` hay trạng thái hiện hành của ảnh.
     */
    public function analyzeReferenceV2(
        VisualReference $reference,
        ?string $designType = null,
        ?int $channelGroupId = null,
        ?int $userId = null,
    ): VisualReferenceAnalysis {
        if ($reference->media_asset_id === null) {
            throw new \RuntimeException("VisualReference [{$reference->id}] chưa có media_asset_id để giải mã.");
        }

        $expectedRevision = (int) $reference->revision;
        $attachment = $this->buildAttachment((int) $reference->media_asset_id);

        // 1. Gọi Python đo màu / hash trên đúng vùng crop (nếu Python offline -> null, vẫn chạy Vision)
        $pythonMetrics = null;
        if (app()->bound(VisualStylePythonClient::class)) {
            $cropRect = is_array($reference->crop_rect_json) ? $reference->crop_rect_json : null;
            $pythonMetrics = app(VisualStylePythonClient::class)->analyzeImageBase64(
                $attachment['data'],
                $cropRect,
                6,
            );
        }

        // 2. Gọi Vision Agent 8 DNA V2
        $agent = $this->ensureAnalyzerV2Agent();
        $userPayload = [
            'task'           => 'analyze_reference_image_v2',
            'design_type'    => $designType,
            'crop_rect'      => $reference->crop_rect_json,
            'python_palette' => is_array($pythonMetrics['palette'] ?? null) ? $pythonMetrics['palette'] : null,
            'instructions'   => 'Phân tích ảnh tham chiếu thành đúng 8 nhóm DNA V2 kèm section_states và content_exclusions tách biệt.',
        ];
        $userPrompt = VisualPromptPack::json($userPayload);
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
            operation: 'analyze-dna-v2',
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
                'Agent giải mã DNA V2 không trả về dữ liệu JSON hợp lệ.'
            );
        }

        $normalized = VisualStyleDnaDefinition::normalizeDnaV2($raw, $designType);

        // Nếu Python đã đo bảng màu thật -> bổ sung ratio thật vào color_roles khi chưa có
        if (is_array($pythonMetrics['palette'] ?? null) && $pythonMetrics['palette'] !== []) {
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
        }

        $aiRun = $result->aiRunId ? AiRun::query()->find($result->aiRunId) : null;
        $aiDiagnostics = is_array($aiRun?->diagnostics_json) ? $aiRun->diagnostics_json : [];
        $aiSnapshot = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];

        // 3. Kiểm tra chống ghi đè kết quả trễ theo `reference_revision`
        $freshRef = $reference->fresh();
        $isStale = $freshRef === null || ((int) $freshRef->revision !== $expectedRevision);

        if (! $isStale) {
            VisualReferenceAnalysis::query()
                ->where('visual_reference_id', $reference->id)
                ->update(['is_stale' => true]);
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
            'model_name'              => $aiDiagnostics['model'] ?? $aiSnapshot['remote_model_id'] ?? $agent->model?->remote_model_id,
            'provider_key'            => $aiDiagnostics['provider'] ?? $aiSnapshot['provider_key'] ?? $agent->provider?->key,
            'prompt_version'          => '2.0',
            'ai_run_id'               => $result->aiRunId,
            'is_stale'                => $isStale,
            'diagnostics_json'        => [
                'execution_id' => $result->executionId,
                'agent_code'   => $result->agentCode,
                'latency_ms'   => $aiDiagnostics['latency_ms'] ?? $elapsedMs,
                'stale_reason' => $isStale ? 'revision_changed_during_analysis' : null,
            ],
        ]);

        if (! $isStale && $freshRef !== null) {
            $updatePatch = ['status' => VisualReference::STATUS_READY];
            if (is_array($pythonMetrics)) {
                $updatePatch['python_metrics_json'] = $pythonMetrics;
                $updatePatch['sha256'] = $pythonMetrics['sha256'] ?? $freshRef->sha256;
                $updatePatch['phash'] = $pythonMetrics['phash'] ?? $freshRef->phash;
                $updatePatch['dhash'] = $pythonMetrics['dhash'] ?? $freshRef->dhash;
            }
            $freshRef->update($updatePatch);
        }

        return $analysis;
    }

    protected function ensureAnalyzerV2Agent(): AiAgent
    {
        $existing = AiAgent::query()->where('code', VisualStyleDnaV2AnalyzerPreset::CODE)->first();
        if ($existing !== null) {
            $latestSchema = VisualStyleDnaDefinition::schemaV2();
            if ($existing->output_schema_json !== $latestSchema) {
                $existing->forceFill(['output_schema_json' => $latestSchema])->save();
            }

            return $existing;
        }

        $preset = $this->presetRegistry->get(VisualStyleDnaV2AnalyzerPreset::CODE);
        if ($preset !== null) {
            return $this->presetSync->syncOne($preset, overwriteCustomized: false);
        }

        return $this->runner->resolveAgent(VisualStyleDnaV2AnalyzerPreset::CODE);
    }

    /**
     * CHỨC NĂNG: Bảo đảm System Agent `visual_style.dna_analyzer` tồn tại trong DB
     * (tôn trọng prompt/model Admin đã chỉnh sửa trong AiAgentStudio).
     */
    protected function ensureAnalyzerAgent(): AiAgent
    {
        $existing = AiAgent::query()->where('code', VisualStyleDnaAnalyzerPreset::CODE)->first();
        if ($existing !== null) {
            if ($existing->output_schema_json === null) {
                $preset = $this->presetRegistry->get(VisualStyleDnaAnalyzerPreset::CODE);
                if ($preset !== null) {
                    return $this->presetSync->syncOne($preset, overwriteCustomized: false);
                }
            }

            $latestSchema = VisualStyleDnaDefinition::schema();
            if ($existing->output_schema_json !== $latestSchema) {
                $existing->forceFill([
                    'output_schema_json' => $latestSchema,
                ])->save();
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
     * CHỨC NĂNG: Chuyển attachment mảng `['mime','data']` sang `Laravel\Ai\Files\Base64Image`.
     */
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
     * =====================================================================
     * CHỨC NĂNG: Đọc stream MediaAsset → base64 attachment chuẩn Vision
     * =====================================================================
     *
     * Chi tiết triển khai:
     * - openReadStream trả PHP stream (caller phải fclose) — đọc bằng
     *   stream_get_contents, kiểm tra max_reference_bytes từ config để chặn
     *   ảnh quá lớn TRƯỚC khi base64.
     * - Mime lấy từ cột `type` của Spatie Media (mime thật của file).
     * =====================================================================
     *
     * INPUT:
     * - int $mediaAssetId.
     *
     * OUTPUT:
     * - array{mime: string, data: string} — attachment base64.
     *
     * SIDE EFFECT:
     * - Đọc file vật lý qua Storage (mở + đóng stream).
     *
     * EXCEPTION/TRANSACTION:
     * - RuntimeException khi asset không có file / vượt max bytes / đọc lỗi.
     * - Không mở transaction.
     * =====================================================================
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
                number_format(strlen($binary) / 1024, 0).' KB',
                number_format($maxBytes / 1024 / 1024, 1).' MB',
            ));
        }

        // Mime thật của file — Spatie media row đính kèm asset.
        $mime = 'image/png';
        try {
            $asset = \Modules\Media\Models\MediaAsset::findOrFail($mediaAssetId);
            $media = $asset->mediaFile();
            if ($media && ! empty($media->mime_type)) {
                $mime = $media->mime_type;
            }
        } catch (\Throwable) {
            // fallback giữ image/png — driver tự xử lý mime lạ.
        }

        return [
            'mime' => $mime,
            'data' => base64_encode($binary),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc taxonomy_suggestion — chỉ giữ tag/category có thật
     * thuộc scope 'visual_style' hoặc dùng chung.
     * =====================================================================
     *
     * Chi tiết triển khai:
     * - AI có thể đề xuất tên chưa tồn tại — KHÔNG tự tạo; chỉ giữ tên khớp
     *   categories.name hoặc tags.name (scope='visual_style' hoặc scope NULL).
     * - So sánh lowercase + trim để khớp mềm.
     * =====================================================================
     *
     * INPUT:
     * - array $suggestions — mảng tên do AI đề xuất.
     *
     * OUTPUT:
     * - string[] — tối đa 5 tên hợp lệ (nguyên văn trong DB).
     *
     * SIDE EFFECT:
     * - SELECT categories + tags (2 truy vấn nhỏ).
     *
     * EXCEPTION/TRANSACTION:
     * - Không mở transaction.
     * =====================================================================
     */
    /**
     * CHỨC NĂNG: Liệt kê tên Category hoặc Tag khả dụng trong scope `visual_style` / dùng chung (`null`)
     * để truyền ngữ cảnh cho Vision AI ưu tiên tái sử dụng taxonomy sẵn có.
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
     * CHỨC NĂNG: Chuẩn hóa danh sách gợi ý Category hoặc Tag do Vision AI đề xuất:
     * - Khớp hoa/thường theo bản ghi hiện có trong scope `visual_style` hoặc `null`.
     * - Loại bỏ tên chỉ thuộc scope module khác (tránh rò taxonomy chéo module).
     * - Giữ lại gợi ý mới hợp lệ (không cắt rỗng khi DB chưa có dữ liệu), khử trùng và giới hạn số lượng.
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

    /**
     * CHỨC NĂNG: Giữ lại `taxonomy_suggestion` khớp DB để tương thích ngược schema cũ.
     */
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

        $categoryNames = array_map('mb_strtolower', $this->listAvailableTaxonomyNames(Category::class));
        $tagNames = array_map('mb_strtolower', $this->listAvailableTaxonomyNames(Tag::class));

        $known = array_flip(array_merge($categoryNames, $tagNames));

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
