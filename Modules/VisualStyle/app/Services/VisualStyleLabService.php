<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\AiAgentStudio\Adapters\StudioAgentTaskCenterAdapter;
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
use Modules\CoreAi\Settings\AiSettings;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\VisualStyle\Adapters\VisualStyleDnaLabTaskCenterAdapter;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;
use Modules\VisualStyle\Ai\Skills\PrintAnd2dDesignSkill;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Dna\VisualStyleLabResultMapper;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối chạy & tra cứu kết quả Phòng thử DNA.
 * =====================================================================
 *
 * Kết nối module `VisualStyle` với `AiAgentStudio` qua Agent preset
 * `visual_style.art_director`:
 * - Bảo đảm Skill & Agent preset đã đồng bộ trong DB (tôn trọng cấu hình Admin).
 * - Đẩy job nền lên queue `ai-agent` kèm biến ngữ cảnh `visual_style_id`,
 *   `preferred_image_provider`, `preferred_image_model`, `preferred_image_folder`.
 * - Đọc trạng thái từ `SystemTaskRun` + `AiAgentExecution`, ủy quyền dựng prompt
 *   và bóc tách ảnh kết quả cho `VisualStyleLabResultMapper`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - usableImageModels(): liệt kê model sinh ảnh khả dụng + default_model_id.
 * - dispatch(): đẩy phiên thử DNA lên queue `ai-agent` (trả 202 + task_run_id).
 * - status(): đọc trạng thái chạy & ảnh sinh ra cho Frontend polling.
 * - ensureLandscapeSkill() / ensureArtDirectorAgent(): đồng bộ preset nếu chưa có.
 * =====================================================================
 */
class VisualStyleLabService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        protected readonly AgentStudioRunner $runner,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
        protected readonly AgentSkillRegistryContract $skillRegistry,
        protected readonly AgentSkillSyncService $skillSync,
        protected readonly ?VisualStyleLabResultMapper $resultMapper = null,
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
     * CHỨC NĂNG: Đẩy phiên chạy Phòng thử DNA lên queue `ai-agent` (202).
     * INPUT: VisualStyle $style, array $payload, ?int $userId.
     * OUTPUT: array{task_run_id: string, execution_id: ?string, status: string, visual_style_id: int, agent_code: string}.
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

        $this->ensureArtDirectorSkills();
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

        $prompt = $this->mapper()->buildLabPrompt(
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
     * CHỨC NĂNG: Đọc trạng thái & ảnh kết quả Phòng thử DNA cho Frontend polling.
     * INPUT: string $taskRunId (UUID). OUTPUT: ?array hoặc null nếu 404.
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

        $execution = AiAgentExecution::query()->where('task_run_id', $run->id)->first();
        if ($execution === null && ! empty($meta['execution_id'])) {
            $execution = AiAgentExecution::query()->find((string) $meta['execution_id']);
        }

        $extracted = $this->mapper()->extractExecutionResult($execution, $meta);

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

    /** CHỨC NĂNG: Bảo đảm đầy đủ Skills của Art Director (2D in ấn & nhiếp ảnh phong cảnh) đã đồng bộ trong DB. */
    protected function ensureArtDirectorSkills(): void
    {
        foreach ([LandscapePhotographySkill::CODE, PrintAnd2dDesignSkill::CODE] as $code) {
            if (AiAgentSkill::query()->where('code', $code)->exists()) {
                continue;
            }

            $skill = $this->skillRegistry->get($code);
            if ($skill !== null) {
                $this->skillSync->syncOne($skill, overwriteCustomized: false);
            }
        }
    }

    /** CHỨC NĂNG: Bảo đảm System Agent `visual_style.art_director` đã đồng bộ & đang active. */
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

    /** CHỨC NĂNG: Trả bộ chuyển đổi kết quả DNA Lab. */
    private function mapper(): VisualStyleLabResultMapper
    {
        return $this->resultMapper ?? new VisualStyleLabResultMapper;
    }
}
