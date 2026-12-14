<?php

namespace Modules\WritingStyle\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\AiAgentStudio\Adapters\StudioAgentTaskCenterAdapter;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiRun;
use Modules\CoreAi\Settings\AiSettings;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\WritingStyle\Adapters\WritingProfileLabTaskCenterAdapter;
use Modules\WritingStyle\Ai\Entities\WritingStyleQueryEntity;
use Modules\WritingStyle\Ai\Presets\WritingProfileWriterPreset;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;
use Modules\WritingStyle\Models\WritingProfile;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối chạy & tra cứu kết quả Phòng thử Văn phong
 * (`WritingStyleLabService`).
 * =====================================================================
 *
 * Kết nối module `WritingStyle` với `AiAgentStudio` qua Agent preset
 * `writing_style.writer`:
 * - Bảo đảm Skill `writing_style.vietnamese_voice_craft` và Agent preset
 *   `writing_style.writer` đã đồng bộ trong DB (tôn trọng cấu hình Admin
 *   tùy chỉnh trên Studio, không ghi đè).
 * - Đẩy job nền lên queue `ai-agent` kèm Brief (`topic`, `platform`,
 *   `provided_facts`, `cta`, `length`, `instructions`) và tùy chọn override
 *   model văn bản (`overrideProviderKey`, `overrideModelId`).
 * - Gắn `SystemTaskRun` về adapter `writingstyle:writing_profile.dna_lab`.
 * - Đọc trạng thái từ `SystemTaskRun` + `AiAgentExecution`, tính nhanh chỉ số
 *   văn bản đầu ra, kiểm tra trace gọi `studio.query_data` (`writing_style`) và phát hiện
 *   rò rỉ `source_specific_items` từ bài mẫu gốc.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - usableTextModels() : liệt kê model văn bản khả dụng kèm cờ `supports_tool_calling`.
 * - dispatch()         : kiểm tra hồ sơ, đồng bộ Skill/Agent và đẩy job Phòng thử (202).
 * - status()           : poll tiến độ, bài viết thử, metrics, tool trace và cảnh báo.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : WritingProfile + Brief payload (dispatch) hoặc taskRunId UUID (status).
 * - OUTPUT: mảng trạng thái chuẩn hóa cho REST API Phase 4 và Frontend Phase 5.
 * =====================================================================
 */
class WritingStyleLabService
{
    public function __construct(
        protected readonly AgentStudioRunner $runner,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
        protected readonly AgentSkillRegistryContract $skillRegistry,
        protected readonly AgentSkillSyncService $skillSync,
        protected readonly WritingProfileSnapshotService $snapshots,
        protected readonly LinguisticMetricsCalculator $metricsCalculator,
    ) {}

    /**
     * CHỨC NĂNG: Liệt kê các model AI sinh văn bản khả dụng + default model ID.
     * INPUT: không.
     * OUTPUT: array{models: list<array<string, mixed>>, default_model_id: ?int}.
     * SIDE EFFECT: đọc `ai_models`, `ai_providers`, `AiSettings` (read-only).
     */
    public function usableTextModels(): array
    {
        $models = AiModel::query()
            ->with('provider:id,key,name,driver')
            ->usable()
            ->withCapability(AiModel::CAP_TEXT_GENERATION)
            ->orderBy('id')
            ->get();

        $configuredDefaultId = null;
        try {
            $configuredDefaultId = app(AiSettings::class)->default_text_model_id;
        } catch (Throwable) {
            $configuredDefaultId = null;
        }

        $validDefaultId = ($configuredDefaultId !== null && $models->contains('id', $configuredDefaultId))
            ? (int) $configuredDefaultId
            : null;

        $items = $models->map(static function (AiModel $model) use ($validDefaultId): array {
            return [
                'id'                    => $model->id,
                'provider_id'           => $model->ai_provider_id,
                'provider_key'          => $model->provider?->key,
                'provider_name'         => $model->provider?->name,
                'provider_driver'       => $model->provider?->driver,
                'remote_model_id'       => $model->remote_model_id,
                'name'                  => $model->label,
                'label'                 => $model->label,
                'capabilities'          => $model->capabilities(),
                'supports_tool_calling' => $model->hasCapability(AiModel::CAP_TOOL_CALLING),
                'is_default'            => $validDefaultId !== null && $model->id === $validDefaultId,
            ];
        })->values()->all();

        return [
            'models'           => $items,
            'default_model_id' => $validDefaultId,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đẩy phiên chạy Phòng thử Văn phong lên queue `ai-agent` (202).
     * =====================================================================
     * INPUT: WritingProfile $profile, array<string, mixed> $payload, ?int $userId.
     * OUTPUT: array{task_run_id: string, execution_id: ?string, status: string, writing_profile_id: int, agent_code: string}.
     * EXCEPTION: ValidationException khi hồ sơ chưa usable, thiếu topic hoặc ai_model_id không hợp lệ.
     * SIDE EFFECT: đồng bộ Skill/Agent (nếu chưa có), tạo SystemTaskRun/AiAgentExecution, dispatch job.
     * =====================================================================
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     task_run_id: string,
     *     execution_id: ?string,
     *     status: string,
     *     writing_profile_id: int,
     *     agent_code: string
     * }
     */
    public function dispatch(WritingProfile $profile, array $payload, ?int $userId = null): array
    {
        if (! $profile->isUsable()) {
            throw ValidationException::withMessages([
                'writing_profile_id' => [
                    'Hồ sơ Writing Profile cần ở trạng thái Đã giải mã hoặc Hoạt động và đang bật để chạy Phòng thử Văn phong.',
                ],
            ]);
        }

        $topic = trim((string) ($payload['topic'] ?? ''));
        if ($topic === '') {
            throw ValidationException::withMessages([
                'topic' => ['Vui lòng nhập chủ đề cần viết thử trong Phòng thử Văn phong.'],
            ]);
        }

        $this->ensureVoiceCraftSkill();
        $agent = $this->ensureWriterAgent();

        $selectedModel = null;
        if (isset($payload['ai_model_id']) && $payload['ai_model_id'] !== null && $payload['ai_model_id'] !== '') {
            $selectedModel = AiModel::query()
                ->with('provider:id,key,name,driver')
                ->usable()
                ->withCapability(AiModel::CAP_TEXT_GENERATION)
                ->find((int) $payload['ai_model_id']);

            if ($selectedModel === null) {
                throw ValidationException::withMessages([
                    'ai_model_id' => ['Model AI sinh văn bản được chọn hiện không khả dụng hoặc đã bị tắt.'],
                ]);
            }
        }

        $providerKey = $selectedModel?->provider?->key;
        $modelId = $selectedModel?->remote_model_id;

        $platform = trim((string) ($payload['platform'] ?? $payload['content_type'] ?? ''));
        if ($platform === '') {
            $platform = (string) ($profile->content_type ?: config('writingstyle.lab.default_content_type', 'social_post'));
        }

        $providedFacts = $this->normalizeProvidedFacts($payload['provided_facts'] ?? []);
        $cta = trim((string) ($payload['cta'] ?? ''));
        $length = $this->normalizeLength($payload['length'] ?? null);
        $instructions = trim((string) ($payload['instructions'] ?? ''));

        $prompt = $this->buildLabPrompt(
            profile:       $profile,
            topic:         $topic,
            platform:      $platform,
            providedFacts: $providedFacts,
            cta:           $cta,
            length:        $length,
            instructions:  $instructions,
        );

        WritingPromptPack::checkContext((string) $agent->system_prompt, $prompt);

        $snapshot = $this->snapshots->snapshot($profile);

        $variables = array_filter([
            'writing_profile_id' => $profile->id,
            'dna_lab'            => true,
            'platform'           => $platform,
            'language'           => $profile->language ?: 'vi',
            'target_length'      => $length,
        ], static fn ($value): bool => $value !== null && $value !== '');

        $channelGroupId = isset($payload['channel_group_id']) && is_numeric($payload['channel_group_id'])
            ? (int) $payload['channel_group_id']
            : null;

        $taskRun = $this->runner->dispatchJob(new AgentRunInputDto(
            agentCodeOrId:       $agent->code,
            prompt:              $prompt,
            attachments:         [],
            context:             new AgentExecutionContext(
                userId:         $userId,
                channelGroupId: $channelGroupId,
                variables:      $variables,
            ),
            overrideProviderKey: $providerKey,
            overrideModelId:     $modelId,
            operation:           'writing_style.dna_lab',
        ));

        $meta = is_array($taskRun->meta_json) ? $taskRun->meta_json : [];
        $meta['writing_profile_id'] = $profile->id;
        $meta['writing_profile_name'] = $profile->name;
        $meta['topic'] = $topic;
        $meta['platform'] = $platform;
        $meta['provided_facts'] = $providedFacts;
        $meta['cta'] = $cta !== '' ? $cta : null;
        $meta['length'] = $length;
        $meta['instructions'] = $instructions !== '' ? $instructions : null;
        $meta['preferred_text_provider'] = $providerKey;
        $meta['preferred_text_model'] = $modelId;
        $meta['preferred_text_model_label'] = $selectedModel?->label;
        $meta['source_specific_items'] = $snapshot->sourceSpecificItems;

        $labTitle = app(TaskRunAdapterRegistry::class)->formatTitle(
            WritingProfileLabTaskCenterAdapter::MODULE,
            WritingProfileLabTaskCenterAdapter::TASK_TYPE,
            ['name' => $profile->name, 'topic' => $topic],
        ) ?? ('Thử văn phong: ' . Str::limit($profile->name, 80, ''));

        $taskRun->forceFill([
            'module'        => WritingProfileLabTaskCenterAdapter::MODULE,
            'task_type'     => WritingProfileLabTaskCenterAdapter::TASK_TYPE,
            'title'         => $labTitle,
            'taskable_type' => WritingProfile::class,
            'taskable_id'   => (string) $profile->id,
            'meta_json'     => $meta,
        ])->save();

        return [
            'task_run_id'        => $taskRun->id,
            'execution_id'       => $meta['execution_id'] ?? null,
            'status'             => $taskRun->status,
            'writing_profile_id' => $profile->id,
            'agent_code'         => $agent->code,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc trạng thái, bài viết thử & trace Agent Phòng thử Văn phong.
     * =====================================================================
     * INPUT: string $taskRunId (UUID).
     * OUTPUT: ?array<string, mixed> cho Frontend polling hoặc null nếu 404.
     * SIDE EFFECT: đọc `system_task_runs`, `ai_agent_executions`, `ai_runs` (read-only).
     * =====================================================================
     *
     * @return ?array<string, mixed>
     */
    public function status(string $taskRunId): ?array
    {
        $run = SystemTaskRun::query()
            ->whereKey($taskRunId)
            ->whereIn('module', [WritingProfileLabTaskCenterAdapter::MODULE, 'aiagentstudio'])
            ->whereIn('task_type', [WritingProfileLabTaskCenterAdapter::TASK_TYPE, StudioAgentTaskCenterAdapter::TASK_TYPE])
            ->first();

        if ($run === null) {
            return null;
        }

        $meta = is_array($run->meta_json) ? $run->meta_json : [];
        if (empty($meta['writing_profile_id'])) {
            return null;
        }

        $execution = AiAgentExecution::query()
            ->where('task_run_id', $run->id)
            ->first();

        if ($execution === null && ! empty($meta['execution_id'])) {
            $execution = AiAgentExecution::query()
                ->find((string) $meta['execution_id']);
        }

        $extracted = $this->extractExecutionResult($run, $execution, $meta);
        $warnings = $run->status === SystemTaskRun::STATUS_COMPLETED
            ? $extracted['warnings']
            : [];

        return [
            'task_run_id'          => $run->id,
            'execution_id'         => $execution?->id ?? ($meta['execution_id'] ?? null),
            'writing_profile_id'   => (int) $meta['writing_profile_id'],
            'writing_profile_name' => $meta['writing_profile_name'] ?? null,
            'status'               => $run->status,
            'progress'             => (int) $run->progress,
            'brief'                => [
                'topic'          => $meta['topic'] ?? null,
                'platform'       => $meta['platform'] ?? null,
                'provided_facts' => is_array($meta['provided_facts'] ?? null) ? $meta['provided_facts'] : [],
                'cta'            => $meta['cta'] ?? null,
                'length'         => $meta['length'] ?? null,
                'instructions'   => $meta['instructions'] ?? null,
            ],
            'generated'            => $extracted['generated'],
            'tool_traces'          => $extracted['tool_traces'],
            'warnings'             => $warnings,
            'warning'              => $warnings[0] ?? null,
            'error_code'           => $run->error_code ?? $execution?->error_code,
            'error_message'        => $run->error_message ?? $execution?->error_message,
        ];
    }

    /**
     * CHỨC NĂNG: Dựng prompt Brief rõ ràng gửi vào Agent `writing_style.writer`.
     *
     * @param  list<string>  $providedFacts
     */
    protected function buildLabPrompt(
        WritingProfile $profile,
        string $topic,
        string $platform,
        array $providedFacts,
        string $cta,
        string $length,
        string $instructions,
    ): string {
        $lines = [
            "Nhiệm vụ: Chạy Phòng thử Văn phong cho hồ sơ Writing Profile #{$profile->id} ({$profile->name}).",
            "1. Bắt buộc gọi tool `" . QuerySystemDataTool::KEY . "` với `entity` = \"" . WritingStyleQueryEntity::ENTITY_KEY . "\", `id` = {$profile->id} và `fields` = [\"compiled_system_prompt\", \"style_anchors\", \"source_specific_items\", \"metrics\", \"dna\"] để đọc DNA văn phong.",
            '2. Viết một bản nội dung hoàn chỉnh áp dụng đúng DNA văn phong vừa đọc theo Brief dưới đây:',
            "   - Chủ đề (topic): \"{$topic}\"",
            "   - Kênh / Định dạng (platform): {$platform}",
            "   - Ngôn ngữ: " . ($profile->language ?: 'vi'),
            "   - Độ dài mục tiêu (length): {$length}",
        ];

        if ($providedFacts !== []) {
            $lines[] = '   - Dữ kiện thực tế được cung cấp (provided_facts — chỉ dùng dữ kiện này, không tự bịa số liệu/ưu đãi ngoài danh sách):';
            foreach ($providedFacts as $fact) {
                $lines[] = "     * {$fact}";
            }
        } else {
            $lines[] = '   - Dữ kiện thực tế (provided_facts): không kèm số liệu riêng; viết tự nhiên theo trải nghiệm/nguyên lý chung, không bịa giá bán hay khuyến mãi cụ thể.';
        }

        if ($cta !== '') {
            $lines[] = "   - Kêu gọi hành động (CTA): \"{$cta}\"";
        }

        if ($instructions !== '') {
            $lines[] = "   - Chỉ dẫn bổ sung từ người thử nghiệm: \"{$instructions}\"";
        }

        $lines[] = '3. Kỷ luật bắt buộc:';
        $lines[] = '   - Giữ đúng xưng hô, nhịp câu, trợ từ/hư từ và thái độ trong `compiled_system_prompt`.';
        $lines[] = '   - Tuyệt đối không sao chép câu từ trong `style_anchors` và không để lọt bất kỳ thực thể nào trong `source_specific_items` của bài mẫu cũ.';
        $lines[] = '   - Trả trực tiếp văn bản hoàn chỉnh, không mở đầu rườm rà hay kèm phần giải thích hậu kỳ.';

        return implode("\n", $lines);
    }

    /**
     * CHỨC NĂNG: Bảo đảm Skill `writing_style.vietnamese_voice_craft` đã đồng bộ trong DB.
     */
    protected function ensureVoiceCraftSkill(): void
    {
        if (AiAgentSkill::query()->where('code', VietnameseVoiceCraftSkill::CODE)->exists()) {
            return;
        }

        $skill = $this->skillRegistry->get(VietnameseVoiceCraftSkill::CODE);
        if ($skill !== null) {
            $this->skillSync->syncOne($skill, overwriteCustomized: false);
        }
    }

    /**
     * CHỨC NĂNG: Bảo đảm System Agent `writing_style.writer` đã đồng bộ & đang active.
     */
    protected function ensureWriterAgent(): AiAgent
    {
        $existing = AiAgent::query()->where('code', WritingProfileWriterPreset::CODE)->first();
        if ($existing === null) {
            $preset = $this->presetRegistry->get(WritingProfileWriterPreset::CODE);
            if ($preset !== null) {
                $this->presetSync->syncOne($preset, overwriteCustomized: false);
            }
        }

        return $this->runner->resolveAgent(WritingProfileWriterPreset::CODE);
    }

    /**
     * CHỨC NĂNG: Bóc tách nội dung bài viết thử, metrics, tool trace & cảnh báo rò dữ kiện.
     *
     * @param  array<string, mixed>  $meta
     * @return array{
     *     generated: ?array<string, mixed>,
     *     tool_traces: list<array<string, mixed>>,
     *     warnings: list<string>
     * }
     */
    protected function extractExecutionResult(
        SystemTaskRun $run,
        ?AiAgentExecution $execution,
        array $meta,
    ): array {
        $rawTraces = is_array($execution?->tool_trace_json) ? $execution->tool_trace_json : [];
        $toolTraces = [];
        $lastDnaTrace = null;

        foreach ($rawTraces as $trace) {
            if (! is_array($trace)) {
                continue;
            }
            $toolKey = (string) ($trace['tool_key'] ?? '');
            $toolTraces[] = [
                'tool_key'    => $toolKey,
                'status'      => (string) ($trace['status'] ?? ''),
                'duration_ms' => isset($trace['duration_ms']) ? (int) $trace['duration_ms'] : null,
                'error'       => $trace['error'] ?? null,
            ];
            if ($toolKey === QuerySystemDataTool::KEY) {
                $traceArgs = is_array($trace['arguments'] ?? null) ? $trace['arguments'] : [];
                $traceEntity = $traceArgs['entity'] ?? null;
                if ($traceEntity === null || $traceEntity === WritingStyleQueryEntity::ENTITY_KEY) {
                    $lastDnaTrace = $trace;
                }
            }
        }

        $warnings = [];
        $usedDnaTool = $lastDnaTrace !== null && (string) ($lastDnaTrace['status'] ?? '') === 'ok';

        if ($run->status === SystemTaskRun::STATUS_COMPLETED) {
            if ($lastDnaTrace === null) {
                $warnings[] = 'Agent chưa gọi công cụ ' . QuerySystemDataTool::KEY . ' (writing_style). Hãy kiểm tra model văn bản của Agent đã bật khả năng "Gọi công cụ (tool_calling)" hay chưa.';
            } elseif (! $usedDnaTool) {
                $traceErr = trim((string) ($lastDnaTrace['error'] ?? ''));
                $warnings[] = $traceErr !== ''
                    ? 'Công cụ ' . QuerySystemDataTool::KEY . " báo lỗi: {$traceErr}"
                    : 'Công cụ ' . QuerySystemDataTool::KEY . ' không thực thi thành công.';
            }
        }

        $content = trim((string) ($execution?->output_text ?? ''));
        if ($content === '') {
            if ($run->status === SystemTaskRun::STATUS_COMPLETED) {
                $warnings[] = 'Agent hoàn tất nhưng không trả về nội dung bài viết thử.';
            }

            return [
                'generated'   => null,
                'tool_traces' => $toolTraces,
                'warnings'    => $warnings,
            ];
        }

        $provider = $meta['preferred_text_provider'] ?? null;
        $model = $meta['preferred_text_model'] ?? null;

        if ($execution?->ai_run_id) {
            $aiRun = AiRun::query()->find($execution->ai_run_id);
            $snapshot = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];
            $provider = $snapshot['provider_key'] ?? $provider;
            $model = $snapshot['remote_model_id'] ?? $model;
        }

        $metrics = $this->metricsCalculator->analyzeSample($content);
        $leakedItems = $this->detectLeakedSourceItems($content, $meta);

        if ($leakedItems !== []) {
            $warnings[] = 'Phát hiện dữ kiện riêng của bài mẫu gốc có khả năng bị rò sang bài viết thử: ' . implode(', ', $leakedItems) . '.';
        }

        return [
            'generated'   => [
                'content'             => $content,
                'word_count'          => (int) ($metrics['word_count'] ?? 0),
                'metrics'             => $metrics,
                'provider'            => $provider,
                'model'               => $model,
                'used_dna_tool'       => $usedDnaTool,
                'leaked_source_items' => $leakedItems,
            ],
            'tool_traces' => $toolTraces,
            'warnings'    => $warnings,
        ];
    }

    /**
     * CHỨC NĂNG: Phát hiện các thực thể trong `source_specific_items` vô tình xuất hiện
     * ở bài viết thử (bỏ qua các từ đã có sẵn trong Brief đầu vào của người dùng).
     *
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    protected function detectLeakedSourceItems(string $content, array $meta): array
    {
        $sourceItems = is_array($meta['source_specific_items'] ?? null)
            ? $meta['source_specific_items']
            : [];

        if ($sourceItems === []) {
            return [];
        }

        $normalizedContent = $this->normalizeComparable($content);
        $briefText = implode(' ', array_filter([
            (string) ($meta['topic'] ?? ''),
            (string) ($meta['cta'] ?? ''),
            (string) ($meta['instructions'] ?? ''),
            is_array($meta['provided_facts'] ?? null) ? implode(' ', $meta['provided_facts']) : '',
        ]));
        $normalizedBrief = $this->normalizeComparable($briefText);

        $leaked = [];
        foreach ($sourceItems as $item) {
            $raw = trim((string) $item);
            $needle = $this->normalizeComparable($raw);
            if ($needle === '' || mb_strlen($needle, 'UTF-8') < 3) {
                continue;
            }
            // Nếu chính người dùng chủ động đưa từ khóa đó vào Brief thì không tính là rò rỉ.
            if ($normalizedBrief !== '' && str_contains($normalizedBrief, $needle)) {
                continue;
            }
            if (str_contains($normalizedContent, $needle)) {
                $leaked[] = $raw;
            }
        }

        return array_values(array_unique($leaked));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa `provided_facts` từ chuỗi nhiều dòng hoặc mảng sang list<string>.
     *
     * @return list<string>
     */
    protected function normalizeProvidedFacts(mixed $raw): array
    {
        if (is_string($raw)) {
            $lines = preg_split('/\r\n|\r|\n/u', $raw) ?: [];
        } elseif (is_array($raw)) {
            $lines = $raw;
        } else {
            return [];
        }

        $facts = [];
        foreach ($lines as $line) {
            $clean = trim((string) $line);
            $clean = ltrim($clean, "-*• \t");
            $clean = trim($clean);
            if ($clean !== '') {
                $facts[] = $clean;
            }
        }

        return array_values($facts);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa yêu cầu độ dài bài viết thử (mặc định đọc từ config).
     */
    protected function normalizeLength(mixed $raw): string
    {
        $minDefault = (int) config('writingstyle.lab.default_length_min', 120);
        $maxDefault = (int) config('writingstyle.lab.default_length_max', 260);
        $fallback = "{$minDefault}–{$maxDefault} từ";

        if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
            $words = max(30, min(3000, (int) $raw));

            return "khoảng {$words} từ";
        }

        $text = trim((string) $raw);
        if ($text === '') {
            return $fallback;
        }

        return match (mb_strtolower($text, 'UTF-8')) {
            'short', 'ngắn' => 'ngắn gọn (khoảng 80–150 từ)',
            'medium', 'trung bình' => "trung bình ({$minDefault}–{$maxDefault} từ)",
            'long', 'dài' => 'chuyên sâu (khoảng 350–650 từ)',
            default => Str::limit($text, 80, ''),
        };
    }

    private function normalizeComparable(string $text): string
    {
        $clean = mb_strtolower($text, 'UTF-8');
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }
}
