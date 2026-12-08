<?php

namespace Modules\WritingStyle\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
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
use Modules\WritingStyle\Ai\Presets\WritingProfileAnalyzerPreset;
use Modules\WritingStyle\DTOs\WritingDnaDto;
use Modules\WritingStyle\DTOs\WritingSampleInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Engine giải mã 7 DNA văn phong từ 1–5 bài mẫu
 * (`WritingStyleAnalyzerService`).
 * =====================================================================
 *
 * Quy trình thực thi:
 * 1. Nạp & chuẩn hóa 1–5 bài mẫu qua `TextIngestionService` (kèm đo chỉ số
 *    định lượng chính xác bởi PHP qua `LinguisticMetricsCalculator`).
 * 2. Bảo đảm Agent `writing_style.dna_analyzer` đã đồng bộ trong DB
 *    (giữ nguyên model/prompt Admin chỉnh trên Studio, tự sync `output_schema_json`
 *    khi `config/dna_blueprint.php` thay đổi).
 * 3. Dựng User Prompt qua `WritingPromptPack` chứa `<dna_field_guide>` +
 *    `<quantitative_metrics>` + `<source_samples>` và gọi `AgentStudioRunner::runSync()`.
 * 4. Hydrate DNA qua `DnaBlueprintService`, kiểm chứng `evidence` nguyên văn
 *    có thật trong bài mẫu (chống AI bịa trích dẫn), chuẩn hóa gợi ý Taxonomy
 *    và biên dịch sẵn `compiled_system_prompt` qua `WritingProfileSnapshotService`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng 1–5 mẫu + tùy chọn (name, content_type, objective, language, ai_model_id...).
 * - OUTPUT: array{dna, samples, metrics, compiled_system_prompt, warnings, diagnostics}.
 * =====================================================================
 */
class WritingStyleAnalyzerService
{
    public function __construct(
        protected readonly TextIngestionService $ingestion,
        protected readonly DnaBlueprintService $blueprint,
        protected readonly WritingProfileSnapshotService $snapshotService,
        protected readonly AgentStudioRunner $runner,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Giải mã tập 1–5 bài viết mẫu thành 7 trục DNA chuẩn hóa.
     * =====================================================================
     *
     * @param  array<int, array<string, mixed>|WritingSampleInputDto>  $rawSamples
     * @param  array<string, mixed>  $options
     * @return array{
     *     dna: WritingDnaDto,
     *     samples: list<WritingSampleInputDto>,
     *     metrics: array<string, mixed>,
     *     compiled_system_prompt: string,
     *     warnings: list<string>,
     *     diagnostics: array<string, mixed>
     * }
     */
    public function analyzeSamples(
        array $rawSamples,
        array $options = [],
        ?int $channelGroupId = null,
        ?int $userId = null,
    ): array {
        $ingested = $this->ingestion->ingestMany($rawSamples);
        /** @var list<WritingSampleInputDto> $samples */
        $samples = $ingested['samples'];
        $aggregatedMetrics = $ingested['aggregated_metrics'];
        $warnings = $ingested['warnings'];

        $contentType = isset($options['content_type']) && trim((string) $options['content_type']) !== ''
            ? trim((string) $options['content_type'])
            : 'article';

        $agent = $this->ensureAnalyzerAgent();

        $availableCategories = $this->listAvailableTaxonomyNames(Category::class);
        $availableTags = $this->listAvailableTaxonomyNames(Tag::class);

        $userPrompt = WritingPromptPack::buildAnalyzeUserPrompt(
            blueprint:         $this->blueprint,
            samples:           $samples,
            aggregatedMetrics: $aggregatedMetrics,
            options:           array_merge($options, [
                'content_type'         => $contentType,
                'available_categories' => $availableCategories,
                'available_tags'       => $availableTags,
            ]),
        );

        WritingPromptPack::checkContext((string) $agent->system_prompt, $userPrompt);

        $resolvedUserId = $userId ?? (Auth::guard('admin')->id() ?? Auth::id());
        $overrideProviderKey = isset($options['override_provider_key']) ? trim((string) $options['override_provider_key']) : null;
        $overrideModelId = isset($options['override_model_id']) ? trim((string) $options['override_model_id']) : null;
        $dynamicOutputSchema = $this->blueprint->buildSchema($contentType);

        $startedAt = microtime(true);
        $result = $this->runner->runSync(new AgentRunInputDto(
            agentCodeOrId:        $agent->code,
            prompt:               $userPrompt,
            attachments:          [],
            context:              new AgentExecutionContext(
                userId:         is_numeric($resolvedUserId) ? (int) $resolvedUserId : null,
                channelGroupId: $channelGroupId,
            ),
            overrideProviderKey:  $overrideProviderKey !== '' ? $overrideProviderKey : null,
            overrideModelId:      $overrideModelId !== '' ? $overrideModelId : null,
            operation:            'analyze-writing-dna',
            overrideOutputSchema: $dynamicOutputSchema,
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
                'Agent giải mã DNA văn phong không trả về dữ liệu JSON hợp lệ.'
            );
        }

        $hydrated = $this->blueprint->hydrate($raw, [], $contentType);
        [$hydrated, $evidenceWarnings] = $this->verifyEvidenceIntegrity($hydrated, $samples, $contentType);
        $warnings = array_values(array_merge($warnings, $evidenceWarnings));

        $hydrated['category_suggestions'] = $this->normalizeTaxonomyBucket(
            is_array($hydrated['category_suggestions'] ?? null) ? $hydrated['category_suggestions'] : [],
            Category::class,
            3,
        );
        $hydrated['tag_suggestions'] = $this->normalizeTaxonomyBucket(
            is_array($hydrated['tag_suggestions'] ?? null) ? $hydrated['tag_suggestions'] : [],
            Tag::class,
            5,
        );

        $dnaDto = WritingDnaDto::fromArray($hydrated, $this->blueprint, $contentType);
        $compiledPrompt = $this->snapshotService->compilePrompt($dnaDto->toArray(), $aggregatedMetrics, [], $contentType);

        $aiRun = $result->aiRunId ? AiRun::query()->find($result->aiRunId) : null;
        $aiDiagnostics = is_array($aiRun?->diagnostics_json) ? $aiRun->diagnostics_json : [];
        $aiSnapshot = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];

        $diagnostics = [
            'ai_run_id'      => $result->aiRunId,
            'execution_id'   => $result->executionId,
            'agent_code'     => $result->agentCode,
            'model'          => $aiDiagnostics['model']
                ?? $aiSnapshot['remote_model_id']
                ?? ($overrideModelId ?: $agent->model?->remote_model_id),
            'provider'       => $aiDiagnostics['provider']
                ?? $aiSnapshot['provider_key']
                ?? ($overrideProviderKey ?: $agent->provider?->key),
            'tokens'         => [
                'input'  => $result->usage['input_tokens'] ?? null,
                'output' => $result->usage['output_tokens'] ?? null,
            ],
            'latency_ms'     => $aiDiagnostics['latency_ms'] ?? $elapsedMs,
            'prompt_version' => WritingPromptPack::version(),
            'content_type'   => $contentType,
            'schema_version' => $this->blueprint->schemaVersion($contentType),
            'blueprint_hash' => $this->blueprint->blueprintHash($contentType),
            'sample_count'   => count($samples),
            'total_words'    => (int) ($aggregatedMetrics['total_words'] ?? 0),
        ];

        return [
            'dna'                    => $dnaDto,
            'samples'                => $samples,
            'metrics'                => $aggregatedMetrics,
            'compiled_system_prompt' => $compiledPrompt,
            'warnings'               => $warnings,
            'diagnostics'            => $diagnostics,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Bảo đảm Agent `writing_style.dna_analyzer` đã đồng bộ và
     * mang `output_schema_json` mới nhất từ Blueprint (giữ tùy chỉnh Admin).
     * =====================================================================
     */
    public function ensureAnalyzerAgent(): AiAgent
    {
        $latestSchema = $this->blueprint->buildSchema();
        $existing = AiAgent::query()->where('code', WritingProfileAnalyzerPreset::CODE)->first();

        if ($existing !== null) {
            if ($existing->output_schema_json !== $latestSchema) {
                $existing->forceFill(['output_schema_json' => $latestSchema])->save();
            }

            return $existing;
        }

        $preset = $this->presetRegistry->get(WritingProfileAnalyzerPreset::CODE);
        if ($preset !== null) {
            return $this->presetSync->syncOne($preset, overwriteCustomized: false);
        }

        return $this->runner->resolveAgent(WritingProfileAnalyzerPreset::CODE);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đối chiếu từng câu trích dẫn `evidence` với `<source_samples>`
     * thực tế — loại bỏ trích dẫn bịa đặt và hạ `observed` không có căn cứ.
     * =====================================================================
     *
     * @param  array<string, mixed>  $hydrated
     * @param  list<WritingSampleInputDto>  $samples
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    protected function verifyEvidenceIntegrity(array $hydrated, array $samples, ?string $contentType = null): array
    {
        $warnings = [];
        $normalizedSamples = array_map(
            fn (WritingSampleInputDto $s): string => $this->normalizeComparable($s->rawContent),
            $samples
        );
        $mergedSamples = implode(' ', $normalizedSamples);

        $rawEvidence = is_array($hydrated['evidence'] ?? null) ? $hydrated['evidence'] : [];
        $validEvidence = [];
        $validIds = [];

        foreach ($rawEvidence as $ev) {
            if (! is_array($ev)) {
                continue;
            }
            $id = trim((string) ($ev['id'] ?? ''));
            $excerpt = trim((string) ($ev['excerpt'] ?? ''));
            $sampleIdx = isset($ev['sample_index']) && is_numeric($ev['sample_index']) ? (int) $ev['sample_index'] : 0;

            if ($id === '' || $excerpt === '') {
                continue;
            }

            $needle = $this->normalizeComparable($excerpt);
            $haystack = $normalizedSamples[$sampleIdx] ?? $mergedSamples;
            $matched = $needle !== '' && (str_contains($haystack, $needle) || str_contains($mergedSamples, $needle));

            if ($matched) {
                $validEvidence[] = [
                    'id'           => $id,
                    'sample_index' => isset($normalizedSamples[$sampleIdx]) ? $sampleIdx : 0,
                    'excerpt'      => $excerpt,
                ];
                $validIds[$id] = true;
            }
        }

        $droppedEvidenceCount = count($rawEvidence) - count($validEvidence);
        if ($droppedEvidenceCount > 0) {
            $warnings[] = "Đã tự động lọc bỏ {$droppedEvidenceCount} trích dẫn không khớp nguyên văn với bài mẫu nguồn.";
        }

        $hydrated['evidence'] = $validEvidence;

        // Lọc `guardrails_anchors.style_anchors` để mọi excerpt neo giọng đều trích nguyên văn từ bài mẫu nguồn.
        if (is_array($hydrated['guardrails_anchors']['style_anchors'] ?? null)) {
            $rawAnchors = $hydrated['guardrails_anchors']['style_anchors'];
            $validAnchors = [];
            foreach ($rawAnchors as $anchor) {
                if (! is_array($anchor)) {
                    continue;
                }
                $excerpt = trim((string) ($anchor['excerpt'] ?? ''));
                $needle = $this->normalizeComparable($excerpt);
                if ($needle !== '' && str_contains($mergedSamples, $needle)) {
                    $validAnchors[] = [
                        'role'    => trim((string) ($anchor['role'] ?? '')),
                        'excerpt' => $excerpt,
                    ];
                }
            }

            $droppedAnchorCount = count($rawAnchors) - count($validAnchors);
            if ($droppedAnchorCount > 0) {
                $warnings[] = "Đã tự động lọc bỏ {$droppedAnchorCount} style_anchors không khớp nguyên văn với bài mẫu nguồn.";
            }

            $hydrated['guardrails_anchors']['style_anchors'] = $validAnchors;
        }

        // Cập nhật `evidence_ids` trên các field có supports_state; hạ `observed` không còn bằng chứng xuống `inferred`.
        foreach ($this->blueprint->sections($contentType) as $sectionKey => $section) {
            if (! is_array($hydrated[$sectionKey] ?? null)) {
                continue;
            }

            foreach ($section['fields'] as $fieldKey => $spec) {
                if (empty($spec['supports_state']) || ! is_array($hydrated[$sectionKey][$fieldKey] ?? null)) {
                    continue;
                }

                $fieldData = $hydrated[$sectionKey][$fieldKey];
                $keptIds = array_values(array_filter(
                    (array) ($fieldData['evidence_ids'] ?? []),
                    static fn ($id): bool => isset($validIds[(string) $id])
                ));
                $fieldData['evidence_ids'] = $keptIds;

                if (($fieldData['state'] ?? '') === DnaBlueprintService::STATE_OBSERVED && $keptIds === []) {
                    $fieldData['state'] = DnaBlueprintService::STATE_INFERRED;
                }

                $hydrated[$sectionKey][$fieldKey] = $fieldData;
            }
        }

        return [$hydrated, $warnings];
    }

    private function normalizeComparable(string $text): string
    {
        $clean = mb_strtolower($text, 'UTF-8');
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    protected function listAvailableTaxonomyNames(string $modelClass): array
    {
        return $modelClass::query()
            ->where(static function ($q): void {
                $q->whereNull('scope')->orWhere('scope', 'writing_profile');
            })
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(100)
            ->pluck('name')
            ->filter(static fn ($name): bool => is_string($name) && trim($name) !== '')
            ->values()
            ->all();
    }

    /**
     * @param  array<int, mixed>  $suggestions
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    protected function normalizeTaxonomyBucket(array $suggestions, string $modelClass, int $limit): array
    {
        $cleaned = array_values(array_filter(
            array_map(static fn ($t): string => is_string($t) ? trim($t) : '', $suggestions),
            static fn (string $t): bool => $t !== '',
        ));

        if ($cleaned === [] || $limit <= 0) {
            return [];
        }

        $inScopeMap = [];
        foreach ($modelClass::query()
            ->where(static function ($q): void {
                $q->whereNull('scope')->orWhere('scope', 'writing_profile');
            })
            ->pluck('name') as $name) {
            if (is_string($name) && trim($name) !== '') {
                $inScopeMap[mb_strtolower(trim($name))] = trim($name);
            }
        }

        $otherScopeMap = [];
        foreach ($modelClass::query()
            ->whereNotNull('scope')
            ->where('scope', '!=', 'writing_profile')
            ->pluck('name') as $name) {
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
}
