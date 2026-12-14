<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Adapters\StudioAgentTaskCenterAdapter;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiRun;
use Modules\CoreAi\Settings\AiSettings;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\VisualStyle\Adapters\VisualStyleDnaLabTaskCenterAdapter;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;
use Modules\VisualStyle\Models\VisualStyle;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối chạy & tra cứu kết quả Phòng thử DNA (Tab 2).
 * =====================================================================
 *
 * Kết nối module `VisualStyle` với `AiAgentStudio` qua Agent preset
 * `visual_style.art_director`:
 * - Bảo đảm Skill `visual_style.landscape_photography` và Agent preset
 *   `visual_style.art_director` đã đồng bộ trong DB (tôn trọng cấu hình
 *   Admin đã tùy chỉnh trên Studio).
 * - Đẩy job nền lên queue `ai-agent` kèm biến ngữ cảnh `visual_style_id`,
 *   `preferred_image_provider`, `preferred_image_model`, `preferred_image_folder`
 *   để `media.generate_image` dùng đúng model & lưu đúng thư mục `dna-lab`.
 * - Đọc trạng thái từ `SystemTaskRun` + `AiAgentExecution`, bóc tách ảnh
 *   đã lưu từ `MediaAsset` và prompt đã biên dịch từ `tool_trace_json` /
 *   `AiRun` trả về cho Frontend.
 * =====================================================================
 */
class VisualStyleLabService
{
    public function __construct(
        protected readonly AgentStudioRunner $runner,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
        protected readonly AgentSkillRegistryContract $skillRegistry,
        protected readonly AgentSkillSyncService $skillSync,
    ) {}

    /**
     * CHỨC NĂNG: Liệt kê các model AI sinh ảnh đang khả dụng + default model ID.
     * INPUT: không. OUTPUT: array{models: list<array<string, mixed>>, default_model_id: ?int}.
     */
    public function usableImageModels(): array
    {
        $models = AiModel::query()
            ->with('provider:id,key,name,driver')
            ->usable()
            ->withCapability(AiModel::CAP_IMAGE_GENERATION)
            ->orderBy('id')
            ->get();

        $configuredDefaultId = null;
        try {
            $configuredDefaultId = app(AiSettings::class)->default_image_model_id;
        } catch (Throwable) {
            $configuredDefaultId = null;
        }

        $validDefaultId = ($configuredDefaultId !== null && $models->contains('id', $configuredDefaultId))
            ? (int) $configuredDefaultId
            : null;

        $items = $models->map(static function (AiModel $model) use ($validDefaultId): array {
            return [
                'id'              => $model->id,
                'provider_id'     => $model->ai_provider_id,
                'provider_key'    => $model->provider?->key,
                'provider_name'   => $model->provider?->name,
                'provider_driver' => $model->provider?->driver,
                'remote_model_id' => $model->remote_model_id,
                'name'            => $model->label,
                'label'           => $model->label,
                'capabilities'    => $model->capabilities(),
                'is_default'      => $validDefaultId !== null && $model->id === $validDefaultId,
            ];
        })->values()->all();

        return [
            'models'           => $items,
            'default_model_id' => $validDefaultId,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đẩy phiên chạy Phòng thử DNA lên queue `ai-agent` (202).
     * =====================================================================
     * INPUT: VisualStyle $style, array $payload, ?int $userId.
     * OUTPUT: array{task_run_id: string, execution_id: ?string, status: string, visual_style_id: int, agent_code: string}.
     * EXCEPTION: ValidationException khi style chưa usable hoặc ai_model_id không hợp lệ.
     * =====================================================================
     */
    public function dispatch(VisualStyle $style, array $payload, ?int $userId = null): array
    {
        if (! $style->isUsable()) {
            throw ValidationException::withMessages([
                'visual_style_id' => [
                    'Hồ sơ Visual Style cần ở trạng thái Đã giải mã hoặc Hoạt động và đang bật để chạy Phòng thử DNA.',
                ],
            ]);
        }

        $this->ensureLandscapeSkill();
        $agent = $this->ensureArtDirectorAgent();

        $selectedModel = null;
        if (isset($payload['ai_model_id']) && $payload['ai_model_id'] !== null && $payload['ai_model_id'] !== '') {
            $selectedModel = AiModel::query()
                ->with('provider:id,key,name,driver')
                ->usable()
                ->withCapability(AiModel::CAP_IMAGE_GENERATION)
                ->find((int) $payload['ai_model_id']);

            if ($selectedModel === null) {
                throw ValidationException::withMessages([
                    'ai_model_id' => ['Model AI sinh ảnh được chọn hiện không khả dụng hoặc đã bị tắt.'],
                ]);
            }
        }

        $providerKey = $selectedModel?->provider?->key;
        $modelId = $selectedModel?->remote_model_id;

        $subject = trim((string) ($payload['subject'] ?? ''));
        $aspectRatio = trim((string) ($payload['aspect_ratio'] ?? ''));
        if ($aspectRatio === '') {
            $aspectRatio = MediaMetadataHelper::defaultAspectRatio();
        }
        $instructions = trim((string) ($payload['instructions'] ?? ''));
        $shotCode = trim((string) ($payload['shot_code'] ?? ''));
        $useReference = array_key_exists('use_reference', $payload) ? (bool) $payload['use_reference'] : true;
        $effectiveRefMediaId = ($useReference && $style->reference_media_id)
            ? (int) $style->reference_media_id
            : null;

        $labFolder = trim((string) config('visualstyle.generation.dna_lab_folder', 'dna-lab'), " \t\n\r\0\x0B/");
        if ($labFolder === '') {
            $labFolder = 'dna-lab';
        }

        $prompt = $this->buildLabPrompt(
            style: $style,
            subject: $subject,
            aspectRatio: $aspectRatio,
            instructions: $instructions,
            shotCode: $shotCode,
            effectiveReferenceMediaId: $effectiveRefMediaId,
            folder: $labFolder,
        );

        VisualPromptPack::checkContext((string) $agent->system_prompt, $prompt);

        $variables = array_filter([
            'visual_style_id'          => $style->id,
            'dna_lab'                  => true,
            'use_reference'            => $effectiveRefMediaId !== null,
            'reference_media_id'       => $effectiveRefMediaId,
            'aspect_ratio'             => $aspectRatio,
            'shot_code'                => $shotCode !== '' ? $shotCode : null,
            'preferred_image_provider' => $providerKey,
            'preferred_image_model'    => $modelId,
            'preferred_image_folder'   => $labFolder,
        ], static fn ($value): bool => $value !== null && $value !== '');

        $channelGroupId = isset($payload['channel_group_id']) && is_numeric($payload['channel_group_id'])
            ? (int) $payload['channel_group_id']
            : null;

        $taskRun = $this->runner->dispatchJob(new AgentRunInputDto(
            agentCodeOrId: $agent->code,
            prompt: $prompt,
            attachments: [],
            context: new AgentExecutionContext(
                userId: $userId,
                channelGroupId: $channelGroupId,
                variables: $variables,
            ),
            operation: 'visual_style.dna_lab',
        ));

        $meta = is_array($taskRun->meta_json) ? $taskRun->meta_json : [];
        $meta['visual_style_id'] = $style->id;
        $meta['visual_style_name'] = $style->name;
        $meta['subject'] = $subject;
        $meta['aspect_ratio'] = $aspectRatio;
        $meta['instructions'] = $instructions !== '' ? $instructions : null;
        $meta['shot_code'] = $shotCode !== '' ? $shotCode : null;
        $meta['use_reference'] = $effectiveRefMediaId !== null;
        $meta['reference_media_id'] = $effectiveRefMediaId;
        $meta['preferred_image_provider'] = $providerKey;
        $meta['preferred_image_model'] = $modelId;
        $meta['preferred_image_model_label'] = $selectedModel?->label;
        $meta['preferred_image_folder'] = $labFolder;

        $labTitle = app(TaskRunAdapterRegistry::class)->formatTitle(
            VisualStyleDnaLabTaskCenterAdapter::MODULE,
            VisualStyleDnaLabTaskCenterAdapter::TASK_TYPE,
            ['name' => $style->name],
        ) ?? ('Thử DNA: ' . Str::limit($style->name, 80, ''));

        $taskRun->forceFill([
            'module'    => VisualStyleDnaLabTaskCenterAdapter::MODULE,
            'task_type' => VisualStyleDnaLabTaskCenterAdapter::TASK_TYPE,
            'title'     => $labTitle,
            'meta_json' => $meta,
        ])->save();

        return [
            'task_run_id'     => $taskRun->id,
            'execution_id'    => $meta['execution_id'] ?? null,
            'status'          => $taskRun->status,
            'visual_style_id' => $style->id,
            'agent_code'      => $agent->code,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc trạng thái & ảnh kết quả Phòng thử DNA.
     * =====================================================================
     * INPUT: string $taskRunId (UUID).
     * OUTPUT: ?array dữ liệu trạng thái cho Frontend polling hoặc null nếu 404.
     * =====================================================================
     */
    public function status(string $taskRunId): ?array
    {
        $run = SystemTaskRun::query()
            ->whereKey($taskRunId)
            ->whereIn('module', [VisualStyleDnaLabTaskCenterAdapter::MODULE, 'aiagentstudio'])
            ->whereIn('task_type', [VisualStyleDnaLabTaskCenterAdapter::TASK_TYPE, StudioAgentTaskCenterAdapter::TASK_TYPE])
            ->first();

        if ($run === null) {
            return null;
        }

        $meta = is_array($run->meta_json) ? $run->meta_json : [];
        if (empty($meta['visual_style_id'])) {
            return null;
        }

        $execution = AiAgentExecution::query()
            ->where('task_run_id', $run->id)
            ->first();

        if ($execution === null && ! empty($meta['execution_id'])) {
            $execution = AiAgentExecution::query()
                ->find((string) $meta['execution_id']);
        }

        $extracted = $this->extractExecutionResult($execution, $meta);

        return [
            'task_run_id'     => $run->id,
            'execution_id'    => $execution?->id ?? ($meta['execution_id'] ?? null),
            'visual_style_id' => (int) $meta['visual_style_id'],
            'status'          => $run->status,
            'subject'         => $meta['subject'] ?? null,
            'aspect_ratio'    => $extracted['aspect_ratio'] ?? ($meta['aspect_ratio'] ?? null),
            'use_reference'   => (bool) ($meta['use_reference'] ?? false),
            'instructions'    => $meta['instructions'] ?? null,
            'shot_code'       => $meta['shot_code'] ?? null,
            'generated'       => $extracted['generated'],
            'warning'         => $run->status === SystemTaskRun::STATUS_COMPLETED
                ? $extracted['warning']
                : null,
            'error_code'      => $run->error_code ?? $execution?->error_code,
            'error_message'   => $run->error_message ?? $execution?->error_message,
        ];
    }

    /**
     * CHỨC NĂNG: Dựng prompt hướng dẫn rõ ràng cho Agent `visual_style.art_director`.
     */
    protected function buildLabPrompt(
        VisualStyle $style,
        string $subject,
        string $aspectRatio,
        string $instructions,
        string $shotCode,
        ?int $effectiveReferenceMediaId,
        string $folder,
    ): string {
        $lines = [
            "Nhiệm vụ: Chạy Phòng thử DNA cho hồ sơ Visual Style #{$style->id} ({$style->name}).",
            "1. Gọi `studio.query_data` với `entity` = \"visual_style\", `id` = {$style->id}, `fields` = [\"id\", \"name\", \"schema_version\", \"reference_media_id\", \"negative_prompt\", \"dna\"], `includes` = [\"shots\"] để đọc đầy đủ 5 phân vùng DNA, `style_constraints`, `subject_rules`, `negative_prompt` và danh sách `shots`.",
            "2. Biên soạn một `prompt` tiếng Anh tự nhiên diễn giải chuẩn xác DNA của hồ sơ này cho chủ thể: \"{$subject}\".",
        ];

        if ($shotCode !== '') {
            $lines[] = "   - Ưu tiên áp dụng góc chụp `shot_code` = \"{$shotCode}\" nếu có trong danh sách `shots` của hồ sơ.";
        }

        if ($instructions !== '') {
            $lines[] = "   - Chỉ dẫn bổ sung từ người thử nghiệm: \"{$instructions}\".";
        }

        $lines[] = "3. Bắt buộc gọi tool `media.generate_image` với các tham số sau:";
        $lines[] = "   - `prompt`: prompt tiếng Anh bạn vừa biên soạn từ DNA.";
        $lines[] = "   - `aspect_ratio`: \"{$aspectRatio}\".";
        $lines[] = "   - `visual_style_id`: {$style->id}.";
        $lines[] = "   - `folder`: \"{$folder}\".";

        if ($effectiveReferenceMediaId !== null) {
            $lines[] = "   - `reference_media_id`: {$effectiveReferenceMediaId} (giữ tham chiếu thị giác từ ảnh mẫu của hồ sơ).";
        } else {
            $lines[] = '   - KHÔNG truyền `reference_media_id`: chỉ tái hiện phong cách thuần túy qua văn bản DNA 5 phân vùng và subject rules.';
        }

        $lines[] = '   - Truyền `negative_prompt` nếu hồ sơ có thiết lập hoặc cần loại trừ các yếu tố cấm trong `subject_rules.forbidden`.';
        $lines[] = '4. Sau khi `media.generate_image` trả về thành công, trả lời ngắn gọn bằng tiếng Việt kèm `media_asset_id`, `url` và tóm tắt cách bạn đã áp dụng DNA.';

        return implode("\n", $lines);
    }

    /**
     * CHỨC NĂNG: Bảo đảm Skill `visual_style.landscape_photography` đã đồng bộ trong DB.
     */
    protected function ensureLandscapeSkill(): void
    {
        if (AiAgentSkill::query()->where('code', LandscapePhotographySkill::CODE)->exists()) {
            return;
        }

        $skill = $this->skillRegistry->get(LandscapePhotographySkill::CODE);
        if ($skill !== null) {
            $this->skillSync->syncOne($skill, overwriteCustomized: false);
        }
    }

    /**
     * CHỨC NĂNG: Bảo đảm System Agent `visual_style.art_director` đã đồng bộ & đang active.
     */
    protected function ensureArtDirectorAgent(): AiAgent
    {
        $existing = AiAgent::query()->where('code', VisualStyleArtDirectorPreset::CODE)->first();
        if ($existing === null) {
            $preset = $this->presetRegistry->get(VisualStyleArtDirectorPreset::CODE);
            if ($preset !== null) {
                $this->presetSync->syncOne($preset, overwriteCustomized: false);
            }
        }

        return $this->runner->resolveAgent(VisualStyleArtDirectorPreset::CODE);
    }

    /**
     * CHỨC NĂNG: Bóc tách kết quả ảnh MediaAsset và prompt đã viết từ AiAgentExecution.
     *
     * @param  array<string, mixed>  $meta
     * @return array{
     *   generated: ?array<string, mixed>,
     *   aspect_ratio: ?string,
     *   warning: ?string
     * }
     */
    protected function extractExecutionResult(?AiAgentExecution $execution, array $meta): array
    {
        $rawTraces = is_array($execution?->tool_trace_json) ? $execution->tool_trace_json : [];
        $lastGenerateTrace = null;

        foreach ($rawTraces as $trace) {
            if (is_array($trace) && ($trace['tool_key'] ?? '') === 'media.generate_image') {
                $lastGenerateTrace = $trace;
            }
        }

        if ($lastGenerateTrace === null) {
            return [
                'generated'    => null,
                'aspect_ratio' => $meta['aspect_ratio'] ?? null,
                'warning'      => 'Agent chưa gọi công cụ media.generate_image. Hãy kiểm tra model văn bản của Agent đã bật khả năng "Gọi công cụ (tool_calling)" hay chưa.',
            ];
        }

        $generateStatus = (string) ($lastGenerateTrace['status'] ?? '');
        if ($generateStatus !== 'ok') {
            $traceErr = trim((string) ($lastGenerateTrace['error'] ?? ''));

            return [
                'generated'    => null,
                'aspect_ratio' => $lastGenerateTrace['arguments']['aspect_ratio'] ?? ($meta['aspect_ratio'] ?? null),
                'warning'      => $traceErr !== ''
                    ? "Công cụ media.generate_image báo lỗi: {$traceErr}"
                    : "Công cụ media.generate_image không thực thi thành công (trạng thái: {$generateStatus}).",
            ];
        }

        $args = is_array($lastGenerateTrace['arguments'] ?? null) ? $lastGenerateTrace['arguments'] : [];
        $previewRaw = (string) ($lastGenerateTrace['result_preview'] ?? '');
        $decodedPreview = json_decode($previewRaw, true);
        if (! is_array($decodedPreview)) {
            $decodedPreview = [];
        }

        $mediaAssetId = isset($decodedPreview['media_asset_id']) && is_numeric($decodedPreview['media_asset_id'])
            ? (int) $decodedPreview['media_asset_id']
            : null;

        if ($mediaAssetId === null && preg_match('/"media_asset_id"\s*:\s*(\d+)/', $previewRaw, $matches) === 1) {
            $mediaAssetId = (int) $matches[1];
        }

        $compiledPrompt = trim((string) ($args['prompt'] ?? ($decodedPreview['final_prompt'] ?? '')));
        $negativePrompt = trim((string) ($args['negative_prompt'] ?? ''));
        $aspectRatio = trim((string) ($args['aspect_ratio'] ?? ($decodedPreview['aspect_ratio'] ?? ($meta['aspect_ratio'] ?? ''))));
        $provider = $decodedPreview['provider'] ?? ($args['provider_key'] ?? ($meta['preferred_image_provider'] ?? null));
        $model = $decodedPreview['model'] ?? ($args['model_id'] ?? ($meta['preferred_image_model'] ?? null));

        $asset = $mediaAssetId !== null
            ? MediaAsset::query()->with('aiProvenances')->find($mediaAssetId)
            : null;

        if ($asset !== null) {
            $dto = MediaItemDto::fromModel($asset);
            $provenance = $asset->aiProvenances->sortByDesc('id')->first();
            $revisedPrompt = null;

            if ($provenance?->ai_run_id) {
                $aiRun = AiRun::query()->find($provenance->ai_run_id);
                $snapshot = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];
                $runInput = is_array($aiRun?->input_json) ? $aiRun->input_json : [];
                $runOutput = is_array($aiRun?->output_json) ? $aiRun->output_json : [];

                $provider = $snapshot['provider_key'] ?? $provider;
                $model = $snapshot['remote_model_id'] ?? $model;

                if (is_string($runInput['prompt'] ?? null) && trim($runInput['prompt']) !== '') {
                    $compiledPrompt = trim($runInput['prompt']);
                }
                if (is_string($runInput['negative_prompt'] ?? null) && trim($runInput['negative_prompt']) !== '') {
                    $negativePrompt = trim($runInput['negative_prompt']);
                }
                if (is_string($runOutput['revised_prompt'] ?? null) && trim($runOutput['revised_prompt']) !== '') {
                    $revisedPrompt = trim($runOutput['revised_prompt']);
                }
            }

            return [
                'generated' => [
                    'media_asset_id'     => $dto->id,
                    'title'              => $dto->title,
                    'folder'             => $dto->folder,
                    'visibility'         => $dto->visibility,
                    'url'                => $dto->url,
                    'thumb_url'          => $dto->conversions['thumb'] ?? $dto->url,
                    'conversions'        => $dto->conversions,
                    'width'              => $dto->width,
                    'height'             => $dto->height,
                    'mime'               => $dto->mime,
                    'aspect_ratio'       => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
                    'compiled_prompt'    => $compiledPrompt !== '' ? $compiledPrompt : null,
                    'negative_prompt'    => $negativePrompt !== '' ? $negativePrompt : null,
                    'revised_prompt'     => $revisedPrompt,
                    'shot_code'          => $args['shot_code'] ?? ($meta['shot_code'] ?? null),
                    'reference_media_id' => isset($args['reference_media_id']) ? (int) $args['reference_media_id'] : null,
                    'provider'           => $provider,
                    'model'              => $model,
                ],
                'aspect_ratio' => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
                'warning'      => null,
            ];
        }

        if ($mediaAssetId !== null || ! empty($decodedPreview['url'])) {
            return [
                'generated' => [
                    'media_asset_id'     => $mediaAssetId,
                    'title'              => $decodedPreview['title'] ?? null,
                    'folder'             => $decodedPreview['folder'] ?? ($meta['preferred_image_folder'] ?? null),
                    'visibility'         => $decodedPreview['visibility'] ?? null,
                    'url'                => $decodedPreview['url'] ?? null,
                    'thumb_url'          => $decodedPreview['conversions']['thumb'] ?? ($decodedPreview['url'] ?? null),
                    'conversions'        => is_array($decodedPreview['conversions'] ?? null) ? $decodedPreview['conversions'] : [],
                    'width'              => $decodedPreview['width'] ?? null,
                    'height'             => $decodedPreview['height'] ?? null,
                    'mime'               => $decodedPreview['mime'] ?? null,
                    'aspect_ratio'       => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
                    'compiled_prompt'    => $compiledPrompt !== '' ? $compiledPrompt : null,
                    'negative_prompt'    => $negativePrompt !== '' ? $negativePrompt : null,
                    'shot_code'          => $args['shot_code'] ?? ($meta['shot_code'] ?? null),
                    'reference_media_id' => isset($args['reference_media_id']) ? (int) $args['reference_media_id'] : null,
                    'provider'           => $provider,
                    'model'              => $model,
                ],
                'aspect_ratio' => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
                'warning'      => null,
            ];
        }

        return [
            'generated'    => null,
            'aspect_ratio' => $aspectRatio !== '' ? $aspectRatio : ($meta['aspect_ratio'] ?? null),
            'warning'      => 'Không trích xuất được media_asset_id từ kết quả sinh ảnh của Agent.',
        ];
    }
}
